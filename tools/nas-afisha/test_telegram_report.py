import contextlib,datetime as dt,io,json,os,sqlite3,sys,tempfile,unittest
from pathlib import Path
from unittest.mock import patch

import afisha
from telegram_report import Reporter
from test_reviewed_torrent import Time,page,FILM

WHEN=Time.now(afisha.TZ);SIZE=1_300_000_000;CHAT=-1001234567890;TOPIC=314;MSG=42
TOKEN='987654321:fixture-not-a-real-telegram-token'
CONF=dict(enabled=True,chat_id=CHAT,topic_id=TOPIC,public_source_hosts=['distribution.example'])
A=dict(title='Тест',year=2026,bytes=SIZE,sha256='0'*64,approved=True,rights_ref='owner fixture license',audio=['ru'],
       url='https://distribution.example/download/movie.mkv',telegram_public_source='https://distribution.example/film/a')
B=dict(A,title='Заголовок & <текст>',url='https://distribution.example/download/two.mkv',
       telegram_public_source='https://distribution.example/film/b')
SHOWS=[(WHEN+dt.timedelta(hours=2),afisha.key(c['title'],c['year']),c['title']) for c in [A,B]]

class LocalDSM:
    user='fixture'
    def __init__(self):self.data=[]
    def tasks(self):return self.data
    def create(self,u,dest):
        self.data.append(dict(id='dbid_'+str(len(self.data)+1),username=self.user,type='http',status='downloading',
                              additional={'detail':{'uri':u,'destination':dest}}))

class TelegramReportTests(unittest.TestCase):
    def setUp(self):
        tmp=tempfile.TemporaryDirectory();self.addCleanup(tmp.cleanup);self.tmp=Path(tmp.name)
        self.root=self.tmp/'Download'/'Afisha';self.root.mkdir(parents=True);self.config=self.tmp/'config.json'
        self.db=sqlite3.connect(':memory:');self.addCleanup(self.db.close);self.ds=LocalDSM();self.calls=[]
    def api(self,url,body):
        method=url.rsplit('/',1)[1]
        self.assertEqual(url,'https://api.telegram.org/bot'+TOKEN+'/'+method)
        self.assertEqual(body['chat_id'],CHAT);self.assertIn('link_preview_options',body)
        self.calls.append((method,body))
        return json.dumps(dict(ok=True,result=dict(chat=dict(id=CHAT),message_thread_id=TOPIC,message_id=MSG))).encode()
    def tick(self,reporter,films=(A,B),shows=SHOWS):
        return afisha.tick(self.db,WHEN,shows,films,{'distribution.example'},self.root,'Download/Afisha',
                           [self.root.parent],self.ds,reporter=reporter)
    def test_single_weekly_post_two_titles_and_edit_on_verified_finish(self):
        tg=Reporter(CONF,TOKEN,self.api)
        out=self.tick(tg)
        self.assertEqual(out[-1],('telegram-sent','2026-12-07'))
        self.assertEqual(len(self.calls),1);method,body=self.calls[0]
        self.assertEqual(method,'sendMessage');self.assertEqual(body['message_thread_id'],TOPIC)
        self.assertIn('<a href="https://distribution.example/film/a">Тест (2026)</a> · 1,3 ГБ · Скачивается',body['text'])
        self.assertIn('>Заголовок &amp; &lt;текст&gt; (2026)</a>',body['text'])
        self.assertNotIn('/download/',body['text'])
        self.assertEqual(self.tick(tg),[]);self.assertEqual(len(self.calls),1)
        job=self.db.execute('select * from job where film=?',(FILM,)).fetchone()
        with (self.root/job['folder']/job['name']).open('wb') as f:f.truncate(SIZE)
        self.ds.data[1]['status']='finished'
        with patch.object(afisha,'digest',return_value=A['sha256']),patch.object(afisha,'russian_audio',return_value=True):
            self.assertEqual(self.tick(tg)[-1],('telegram-edited','2026-12-07'))
            self.assertEqual(self.tick(tg),[])
        self.assertEqual(len(self.calls),2);method,body=self.calls[-1]
        self.assertEqual(method,'editMessageText');self.assertEqual(body['message_id'],MSG)
        self.assertNotIn('message_thread_id',body)
        self.assertIn('>Тест (2026)</a> · 1,3 ГБ · Готов к просмотру',body['text'])
        self.assertIn('>Заголовок &amp; &lt;текст&gt; (2026)</a> · 1,3 ГБ · Скачивается',body['text'])
    def test_unknown_or_wrong_topic_send_never_reposts(self):
        def missing(url,body):
            self.calls.append((url,body));raise TimeoutError
        tg=Reporter(CONF,TOKEN,missing)
        self.assertEqual(self.tick(tg)[-1][0],'telegram-initial-send-unconfirmed')
        self.assertEqual(self.tick(tg)[-1][0],'telegram-initial-send-unconfirmed')
        self.assertEqual(len(self.calls),1)
        different=Reporter(dict(CONF,topic_id=TOPIC+1),TOKEN,missing)
        self.assertEqual(self.tick(different)[-1][0],'telegram-destination-changed')
    def test_source_must_be_plain_public_page(self):
        tg=Reporter(CONF,TOKEN,self.api)
        for u in (None,A['url'],A['telegram_public_source']+'?passkey=x',
                  'https://other.example/film/x','https://user@distribution.example/film/a'):
            self.assertIsNone(tg.public(dict(A,telegram_public_source=u)))
        out=self.tick(tg,[dict(A,telegram_public_source=A['url'])],SHOWS)
        self.assertIn(('telegram-missing-public-source',FILM),out)
        self.assertEqual(self.calls,[])
        self.assertEqual(self.ds.tasks(),[])
        self.assertEqual(self.db.execute('SELECT count(*) FROM job').fetchone()[0],0)
        self.assertEqual(list(self.root.iterdir()),[])
        out=self.tick(tg,[dict(A,telegram_public_source=A['url']),B],SHOWS)
        self.assertIn(('telegram-missing-public-source',FILM),out)
        self.assertEqual(self.ds.tasks()[0]['additional']['detail']['uri'],B['url'])
        self.assertEqual(len(self.ds.tasks()),1)
        self.assertEqual(len(self.calls),1)
        self.assertNotIn('>Тест',self.calls[0][1]['text'])
    def test_reporter_disabled_allows_only_local_download_without_public_page(self):
        self.assertIn(('submitted',FILM),self.tick(None,[dict(A,telegram_public_source=None)],SHOWS))
        self.assertEqual(len(self.ds.tasks()),1)
        self.assertEqual(self.calls,[])
    def test_exact_rutracker_public_topic_link_has_narrow_allowlist(self):
        url='https://rutracker.org/forum/viewtopic.php?t=12345'
        tg=Reporter(dict(CONF,public_source_hosts=['distribution.example','rutracker.org']),TOKEN,self.api)
        self.assertIsNone(Reporter(CONF,TOKEN,self.api).public(dict(A,telegram_public_source=url)))
        self.assertEqual(tg.public(dict(A,telegram_public_source=url)),url)
        for candidate in (url+'&passkey=1',url+'&t=2',url+'#fragment',url+'&redirect=https://distribution.example/a',
                          url.replace('12345','0'),url.replace('12345','-1'),url.replace('12345','%31'),
                          url.replace('rutracker.org','login@rutracker.org'),url.replace('.org','.org:443'),
                          url.replace('.org','.org.evil.example'),url.replace('viewtopic','dl'),url.replace('https','http'),
                          'https://rutracker.org/forum/dl.php','https://distribution.example/film/a?t=12345'):
            self.assertIsNone(tg.public(dict(A,telegram_public_source=candidate)),candidate)
        self.tick(tg,[dict(A,telegram_public_source=url)],SHOWS)
        self.assertIn('<a href="'+url+'">Тест',self.calls[0][1]['text'])
    def test_cli_telegram_feature_gated_and_uses_real_send_route(self):
        st=self.tmp/'state';st.mkdir();cat=self.tmp/'records';cat.write_text(json.dumps([A]))
        p=self.config
        conf=dict(enable_downloads=True,telegram_reporting=CONF,owned_root=str(self.root),
                  station_destination='Download/Afisha',library_roots=[str(self.root.parent)],state_dir=str(st),
                  catalog=str(cat),allowed_hosts=['distribution.example'],station='https://nas.example',user='fixture')
        def get(url,body=None):
            if body is None:
                self.assertEqual(url,afisha.PAGE);return page().encode()
            if url.startswith('https://api.telegram.org/'):
                return self.api(url,body)
            self.assertTrue(url.startswith('https://nas.example/webapi/'))
            m=body['method'];data=None
            if m=='query':data={'SYNO.API.Auth':{'path':'auth.cgi','maxVersion':6},'SYNO.DownloadStation.Task':{'path':'task.cgi','maxVersion':3}}
            elif m=='login':data={'sid':'fixture'}
            elif m=='list':data={'total':len(self.ds.data),'tasks':self.ds.data}
            elif m=='create':self.ds.create(body['uri'],body['destination'])
            elif m!='logout':self.fail(m)
            return json.dumps({'success':True,'data':data}).encode()
        p.write_text(json.dumps(conf))
        with patch.object(afisha.dt,'datetime',Time),patch.object(afisha,'fetch',get),patch.dict(os.environ,AFISHA_DS_PASSWORD='fixture',AFISHA_TELEGRAM_BOT_TOKEN=TOKEN),patch.object(sys,'argv',['afisha','--apply','--config',str(p)]):
            with contextlib.redirect_stdout(io.StringIO()) as output:afisha.main();afisha.main()
        self.assertIn('telegram-sent',output.getvalue());self.assertEqual(len(self.calls),1)
    def test_not_replayed_when_enabling_mid_week(self):
        self.tick(None)
        self.assertEqual(self.tick(Reporter(CONF,TOKEN,self.api)),[])
        self.assertEqual(self.calls,[])
