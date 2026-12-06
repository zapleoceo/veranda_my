import contextlib,datetime as dt,hashlib,io,json,os,sqlite3,sys,tempfile,unittest
from pathlib import Path
from unittest.mock import patch
import afisha
from reviewed_torrent import metainfo_hash,endpoint

def enc(value):
    if isinstance(value,dict):return b'd'+b''.join(enc(k)+enc(v) for k,v in sorted(value.items()))+b'e'
    if isinstance(value,bytes):return str(len(value)).encode()+b':'+value
    return b'i'+str(value).encode()+b'e'
SZ=1_300_000_000;PIECE=4*1024*1024;NAME='fixture.mkv'
INFO={b'length':SZ,b'name':NAME.encode(),b'piece length':PIECE,b'pieces':b'x'*(20*((SZ+PIECE-1)//PIECE))}
META=enc({b'info':INFO});HASH=hashlib.sha1(enc(INFO)).hexdigest();MAG='magnet:?xt=urn:btih:'+HASH
API='https://distribution.example/releases/123';TOR='https://distribution.example/public/example.torrent'
FILM=afisha.key('Тест',2026)
RECORD=dict(title='Тест',year=2026,bytes=SZ,sha256='0'*64,approved=True,rights_ref='owner fixture license',audio=['ru'],
            torrent=dict(single_file_public_reviewed=True,btih=HASH,filename=NAME,lookup_url=API))
def page():
    return ''.join('<button class="tonight__day-card" data-day="%s" data-date="%02d.12" %s></button>'%
        (i,7+(i-1)%7,'data-cta="Афиша фильмов" data-post="https://t.me/example" data-note="18:00 — «Тест» (2026)"' if i==2 else '') for i in range(7))
class Time(dt.datetime):
    @classmethod
    def now(cls,tz):return cls(2026,12,7,9,tzinfo=tz)
class TestTorrent(unittest.TestCase):
    def test_cli_torrent_to_dsm_and_replay(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp=Path(tmp);root=tmp/'Download'/'Afisha';root.mkdir(parents=True);state=tmp/'state';state.mkdir()
            cat=tmp/'records';cat.write_text(json.dumps([RECORD])); station="https://nas.example"
            conf=dict(enable_downloads=True,enable_reviewed_torrents=True,owned_root=str(root),station_destination="Download/Afisha",
                      library_roots=[str(root.parent)],state_dir=str(state),catalog=str(cat),allowed_hosts=["distribution.example"],station=station,user="fixture")
            path=tmp/'config';path.write_text(json.dumps(conf)); tasks=[];creates=[];gets=[]
            def get(url,body=None):
                if body is None:
                    gets.append(url)
                    return {afisha.PAGE:page().encode(),API:json.dumps({"torrent_url":TOR}).encode(),TOR:META}[url]
                self.assertTrue(url.startswith(station+'/webapi/'));m=body['method']
                if m=='query':data={'SYNO.API.Auth':{'path':'auth.cgi','maxVersion':6},'SYNO.DownloadStation.Task':{'path':'task.cgi','maxVersion':3}}
                elif m=='login':data={'sid':'fixture'}
                elif m=='list':data={'total':len(tasks),'tasks':tasks}
                elif m=='create':
                    self.assertEqual(body['uri'],MAG);self.assertRegex(body['destination'],r'^Download/Afisha/[0-9a-f]{32}$')
                    creates.append(body['uri']);tasks.append(dict(type='bt',id='dbid_9',username='fixture',additional={'detail':{'uri':MAG,'destination':body['destination']}}));data=None
                elif m=='logout':data=None
                else:self.fail('unexpected method '+m)
                return json.dumps({'success':True,'data':data}).encode()
            with patch.object(afisha.dt,'datetime',Time),patch.object(afisha,'fetch',get),patch.dict(os.environ,AFISHA_DS_PASSWORD='fixture'),patch.object(sys,'argv',['afisha','--apply','--config',str(path)]):
                with contextlib.redirect_stdout(io.StringIO()) as first:afisha.main()
                self.assertIn('verified-task',first.getvalue())
                with contextlib.redirect_stdout(io.StringIO()):afisha.main()
            self.assertEqual(creates,[MAG]);self.assertEqual(gets,[afisha.PAGE,API,TOR,afisha.PAGE])
            with sqlite3.connect(state/'afisha.sqlite') as db:
                self.assertEqual(db.execute('select name,task,stage from job').fetchone(),(NAME,'dbid_9','tracked'))
    def test_reviewed_magnet(self):
        with patch.object(afisha,'fetch',return_value=json.dumps({'magnet':MAG}).encode()) as get:
            self.assertIsNone(afisha.select([RECORD],FILM,{'distribution.example'}))
            self.assertIsNone(afisha.select([RECORD,RECORD],FILM,{'distribution.example'},True));get.assert_not_called()
            self.assertEqual(afisha.select([RECORD],FILM,{'distribution.example'},True)[0]['url'],MAG)
    def test_bad_remote_never_selected(self):
        for response in ({'magnet':MAG+'&tr=https://tracker.example'},{'magnet':MAG[:-8]+'deadbeef'},{'torrent_url':'http://127.0.0.1/a'},
                         {'torrent_url':'https://deceptive.invalid/x'},{'torrent_url':TOR,'approved':True}):
            with patch.object(afisha,'fetch',return_value=json.dumps(response).encode()) as f:
                self.assertIsNone(afisha.select([RECORD],FILM,{'distribution.example'},True));f.assert_called_once_with(API)
    def test_metainfo_scope(self):
        for edit in ({b'name':b'../a.mkv'},{b'files':[]},{b'length':SZ+1},{b'private':1},{b'pieces':b''},{b'name.utf-8':b'../x'}):
            info=dict(INFO,**{})|edit
            if b'files' in info:info[b'files']=b'unexpected'
            with self.assertRaises(ValueError):metainfo_hash(enc({b'info':info}),NAME,SZ)
        with self.assertRaises(ValueError):metainfo_hash(META+b'junk',NAME,SZ)
    def test_endpoint_no_redirects_or_query(self):
        for url in ('https://distribution.example/a/../b','https://user@distribution.example/x','https://distribution.example/%2e%2e/a','https://distribution.example/x?token=x'):
            with self.assertRaises(ValueError):endpoint(url,{'distribution.example'})
    def test_existing_swarm_not_adopted(self):
        class Station:
            user='fixture'
            def tasks(self):
                return [dict(type='bt',additional={'detail':{'uri':MAG}})]
            def create(self,*args):raise AssertionError('must not duplicate')
        now=Time.now(afisha.TZ)
        with tempfile.TemporaryDirectory() as d,contextlib.closing(sqlite3.connect(':memory:')) as db,patch.object(afisha,'fetch',return_value=json.dumps({'magnet':MAG}).encode()):
            out=afisha.tick(db,now,[(now+dt.timedelta(hours=1),FILM,'Тест')],[RECORD],{'distribution.example'},Path(d),'Download/Afisha',[Path(d)],Station(),False,True)
            self.assertEqual(out,[('already-in-station',FILM)]);self.assertEqual(list(Path(d).iterdir()),[])
