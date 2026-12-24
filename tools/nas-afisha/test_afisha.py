import hashlib, json, os, sqlite3, tempfile, unittest
from pathlib import Path
from datetime import datetime
from afisha import *
def local(s):return datetime.fromisoformat(s).replace(tzinfo=TZ)
mon=local("2026-12-07T09:00");tue=local("2026-12-08T18:00");sun=local("2026-12-13T22:00")
film=key("Тестовый фильм",2026);shows=[(tue,film,"Тестовый фильм")]
class Fake:
    user="worker"
    def __init__(self):self.data=[];self.calls=[]
    def create(self,url,dest):
        self.calls.append("create");self.data.append(dict(id="dbid_7",username=self.user,type="http",additional={"detail":{"destination":dest,"uri":url}}))
    def tasks(self):return list(self.data)
    def delete(self,i):self.calls.append("delete");self.data=[t for t in self.data if t["id"]!=i]
class E2E(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory();self.addCleanup(self.tmp.cleanup)
        self.dir=Path(self.tmp.name);self.r=self.dir/"Downloads"/"Afisha";self.r.mkdir(parents=True);self.lib=self.dir/"library";self.lib.mkdir()
        self.db=sqlite3.connect(":memory:");self.addCleanup(self.db.close);self.ds=Fake()
        self.c=dict(title="Тестовый фильм",year=2026,approved=True,rights_ref="fixture-only",audio=["ru"],url="https://assets.example/movie.mkv",bytes=1300000000,sha256="0"*64)
    def run_tick(self,now,clean=False):
        return tick(self.db,now,shows,[self.c],{"assets.example"},self.r,"Downloads/Afisha",[self.lib],self.ds,clean)
    def jobfile(self):return self.r / self.db.execute("select folder from job").fetchone()[0] / "movie.mkv"
    def test_end_to_end(self):
        # Sparse valid 1.3 GB fixture: real SHA, virtually no disk allocation.
        source=self.dir/"fixture.mkv"
        subprocess.run(["ffmpeg","-loglevel","error","-f","lavfi","-i","color=size=32x32:rate=2",
            "-f","lavfi","-i","sine","-t","0.5","-c:v","ffv1","-c:a","flac","-metadata:s:a:0","language=rus",str(source)],
            check=True)
        
        with source.open("r+b") as f:f.truncate(self.c["bytes"])
        self.c["sha256"]=digest(source)
        self.assertEqual(self.run_tick(mon),[("submitted",film),("verified-task",film)])
        out=self.jobfile();source.rename(out);manual=self.r.parent/"manual.mkv";manual.write_text("untouched")
        self.ds.data[0]["status"]="finished"
        self.assertEqual(self.run_tick(mon),[("ready-verified-russian-audio",film)])
        self.assertEqual(self.run_tick(mon),[]);self.assertEqual(self.run_tick(sun-dt.timedelta(seconds=1),True),[])
        self.assertEqual(self.run_tick(sun,True),[("purged",film)])
        self.assertEqual(self.ds.calls,["create","delete"]);self.assertFalse(out.exists());self.assertEqual(manual.read_text(),"untouched")
        self.assertEqual(self.run_tick(sun,True),[])
    def test_existing_library(self):
        (self.lib/"Тестовый фильм (2026).mp4").write_text("existing")
        self.assertEqual(self.run_tick(mon),[("already-in-library",film)]);self.assertEqual(self.ds.calls,[])
    def test_unknown_manual_file(self):
        self.run_tick(mon);out=self.jobfile();(out.parent/"manual.txt").write_text("manual")
        self.assertEqual(self.run_tick(sun,True),[("unexpected-file-retained",film)]);self.assertEqual(self.ds.calls,["create"])
    def test_symlink(self):
        self.run_tick(mon);out=self.jobfile();out.symlink_to(self.lib)
        self.assertEqual(self.run_tick(sun,True),[("unverified-file-retained",film)]);self.assertTrue(out.is_symlink())
    def test_wrong_task(self):
        self.run_tick(mon);self.ds.data[0]["username"]="other"
        with self.assertRaises(ValueError):self.run_tick(sun,True)
        self.assertEqual(self.ds.calls,["create"])
    def test_uncertain_create(self):
        orig=self.ds.create
        def create(u,p):orig(u,p);raise OSError("lost response")
        self.ds.create=create
        with self.assertRaises(OSError):self.run_tick(mon)
        self.assertEqual(self.run_tick(mon),[("verified-task",film)]);self.assertEqual(self.ds.calls,["create"])
    def test_early_or_stale(self):
        self.assertEqual(self.run_tick(mon-dt.timedelta(days=2)),[]);self.assertEqual(self.run_tick(sun),[])
    def test_bounds_audio_and_provenance(self):
        for prop,value in [("bytes",1299999999),("bytes",4000000001),("audio",["en"]),("approved",False),("url","https://unknown.example/movie.mkv"),("rights_ref","")]:
            self.assertIsNone(select([dict(self.c,**{prop:value})],film,{"assets.example"}))
        for sz in (1300000000,4000000000):self.assertIsNotNone(select([dict(self.c,bytes=sz)],film,{"assets.example"}))
    def test_invalid_dates(self):
        with self.assertRaises(ValueError):schedule('<button class="tonight__day-card" data-day="1" data-date="15.12">',mon)
    def test_disabled_cleanup(self):
        self.run_tick(mon);self.run_tick(sun);self.assertEqual(self.ds.calls,["create"])
    def test_wrong_or_missing_content(self):
        self.run_tick(mon);self.jobfile().write_text("do not delete")
        self.assertEqual(self.run_tick(sun,True),[("unverified-file-retained",film)])
        self.assertEqual(self.ds.calls,["create"])
if __name__=="__main__":unittest.main()
