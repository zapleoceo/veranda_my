#!/usr/bin/env python3
"""NAS film preparation: poll the published schedule. No writes without explicit enablement."""
from __future__ import annotations
import argparse, contextlib, datetime as dt, fcntl, hashlib, json, os, re, secrets, sqlite3, subprocess, sys, unicodedata
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import urlencode, urlsplit, unquote
from urllib.request import Request, build_opener, HTTPRedirectHandler
from zoneinfo import ZoneInfo
from reviewed_torrent import MAG, endpoint, resolve as resolve_torrent
import telegram_report
TZ = ZoneInfo("Asia/Ho_Chi_Minh")
PAGE = "https://veranda.my/ru/"
FILM = re.compile(r'^\s*(\d{2}:\d{2})\s*[—–-]\s*«([^«»]{1,180})»\s*\(((?:19|20)\d{2})\)')
def norm(s):
    return " ".join(unicodedata.normalize("NFKC", s).casefold().replace("ё","е").split())
def key(title, year): return norm(title) + "|" + str(year)
def monday(now):
    d=now.astimezone(TZ).date()
    return d-dt.timedelta(days=d.weekday())
def cutoff(now):
    return dt.datetime.combine(monday(now)+dt.timedelta(days=6),dt.time(22),TZ)
class Cards(HTMLParser):
    def __init__(self):
        super().__init__(); self.cards=[]
    def handle_starttag(self,tag,attrs):
        a=dict(attrs)
        if tag=="button" and "tonight__day-card" in (a.get("class") or "").split():
            self.cards.append(a)
def schedule(html,now):
    p=Cards(); p.feed(html); p.close()
    start=monday(now); seen=set(); shows=[]; uncertain=0
    for a in p.cards:
        w=int(a["data-day"])
        if not (0<=w<=6) or w in seen: raise ValueError("duplicate/invalid schedule day")
        seen.add(w); d=start+dt.timedelta(days=(w-1)%7)
        if a.get("data-date")!=d.strftime("%d.%m"): raise ValueError("schedule dates do not match this week")
        if a.get("data-cta")!="Афиша фильмов" or not a.get("data-post","").startswith("https://t.me/"): continue
        for line in a.get("data-note","").splitlines():
            m=FILM.match(line)
            if not m: uncertain+=1;continue
            hour,title,year=m.groups()
            when=dt.datetime.combine(d,dt.time.fromisoformat(hour),TZ)
            shows.append((when,key(title,year),title))
    if seen != set(range(7)): raise ValueError("incomplete weekly schedule")
    return shows,uncertain
class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self,*args): return None
def fetch(url, body=None):
    req=Request(url, data=urlencode(body).encode() if body is not None else None,
                headers={"User-Agent":"Veranda-Afisha/1"})
    with build_opener(NoRedirect()).open(req,timeout=15) as r:
        data=r.read(2_000_001)
    if len(data)>2_000_000: raise ValueError("oversized response")
    return data
class Station:
    """DSM HTTPS API; no DSM secrets in URLs. Do not follow redirects."""
    def __init__(self,base,user,password):
        u=urlsplit(base)
        if u.scheme!="https" or not u.hostname or u.username or u.password or u.query or u.fragment or u.path not in ("","/"):
            raise ValueError("invalid station origin")
        self.base=base.rstrip("/"); self.user=user
        info=self.req("query.cgi",{"api":"SYNO.API.Info","method":"query","version":1,
                                   "query":"SYNO.API.Auth,SYNO.DownloadStation.Task"})
        auth,task=info["SYNO.API.Auth"],info["SYNO.DownloadStation.Task"]
        self.auth=auth["path"];self.task=task["path"];self.version=min(3,int(task["maxVersion"]))
        if self.version<3: raise ValueError("Download Station Task v3 required")
        self.authver=min(6,int(auth["maxVersion"]))
        data=self.req(self.auth,{"api":"SYNO.API.Auth","version":self.authver,"method":"login",
                    "account":user,"passwd":password,"session":"DownloadStation","format":"sid"})
        self.sid=data["sid"]
    def req(self,path,args):
        if not re.fullmatch(r'[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)*\.cgi',path) or ".." in path:
            raise ValueError("unexpected DSM endpoint")
        j=json.loads(fetch(self.base+"/webapi/"+path,args))
        if not j["success"]: raise RuntimeError("DSM error "+str(j.get("error",{}).get("code","unknown")))
        return j.get("data")
    def close(self):
        self.req(self.auth,dict(api="SYNO.API.Auth",version=self.authver,method="logout",session="DownloadStation",_sid=self.sid))
    def call(self,method,**args):
        return self.req(self.task,dict(api="SYNO.DownloadStation.Task",version=self.version,method=method,_sid=self.sid,**args))
    def tasks(self):
        j=self.call("list",additional="detail",limit=-1)
        if len(j["tasks"])!=int(j["total"]): raise RuntimeError("incomplete station listing")
        return j["tasks"]
    def create(self,url,destination): self.call("create",uri=url,destination=destination)
    def delete(self,ident):
        result=self.call("delete",id=ident,force_complete="false")
        if not isinstance(result,list) or len(result)!=1 or result[0]["id"]!=ident or result[0]["error"]!=0:
            raise RuntimeError("station did not confirm deletion")
def select(catalog,film,hosts,torrent_enabled=False):
    matches=[]
    for c in catalog:
        if key(c["title"],c["year"])!=film or c.get("approved") is not True:continue
        if "torrent" in c:
            if (torrent_enabled and "url" not in c and type(c.get("bytes")) is int
                and 1_300_000_000<=c["bytes"]<=4_000_000_000 and isinstance(c.get("audio"),list)
                and "ru" in c["audio"] and isinstance(c.get("rights_ref"),str) and c["rights_ref"].strip()
                and isinstance(c.get("sha256"),str) and re.fullmatch(r"[a-f0-9]{64}",c["sha256"])):
                matches.append((c,None))
            continue
        u=urlsplit(c["url"]); filename=unquote(u.path.rsplit("/",1)[-1])
        if (u.scheme!="https" or u.hostname not in hosts or u.username or u.password or u.port not in (None,443)
            or u.query or u.fragment or "," in c["url"] or "\n" in c["url"]
            or not re.fullmatch(r'[\w .()\[\]-]{1,160}\.(?:mp4|mkv)',filename,re.I)
            or filename.startswith(".") or not re.fullmatch(r"[a-f0-9]{64}",c.get("sha256",""))
            or not isinstance(c.get("bytes"),int) or not 1_300_000_000<=c["bytes"]<=4_000_000_000
            or "ru" not in c.get("audio",[]) or not c.get("rights_ref")):continue
        matches.append((c,filename))
    if len(matches)!=1:return None
    c,name=matches[0]
    if name is None:
        try:return resolve_torrent(c,hosts,fetch)
        except (ValueError,OSError):return None
    return c,name
class CatalogSearch:
    """Query an explicitly configured distributor catalog for one public title."""
    def __init__(self, config, get):
        self.url=endpoint(config["search_url"],set(config["allowed_hosts"]))
        self.get=get
    def find(self,film,hosts):
        title,year=film.rsplit("|",1)
        try:
            payload=json.loads(self.get(self.url,{"title":title,"year":year,"language":"ru"}))
            rows=payload.get("releases") if isinstance(payload,dict) else None
            if not isinstance(rows,list) or len(rows)>20:return None
            eligible=[]
            for c in rows:
                if (not isinstance(c,dict) or not isinstance(c.get("title"),str) or
                    type(c.get("year")) is not int or key(c["title"],c["year"])!=film or
                    c.get("approved") is not True or "torrent" not in c or
                    c.get("russian_dub") is not True or c.get("embedded_ads") is not False or
                    type(c.get("bytes")) is not int or not 1_300_000_000<=c["bytes"]<=4_000_000_000):
                    continue
                if type(c.get("resolution")) is not int or c["resolution"] not in (480,576,720,1080,2160):
                    continue
                if not isinstance(c.get("torrent"),dict):
                    continue
                eligible.append(c)
            if not eligible:return None
            # Prefer verified higher resolution; do not guess between tied releases.
            best=max(c["resolution"] for c in eligible)
            return select([c for c in eligible if c["resolution"]==best],film,hosts,True)
        except (OSError,ValueError,KeyError,TypeError):
            return None

def digest(path):
    with open(path,"rb",opener=lambda p,f:os.open(p,f|os.O_NOFOLLOW)) as f:
        return hashlib.file_digest(f,"sha256").hexdigest() if hasattr(hashlib,"file_digest") else hash_file(f)
def hash_file(f):
    h=hashlib.sha256()
    for chunk in iter(lambda:f.read(1024*1024),b''):h.update(chunk)
    return h.hexdigest()
def russian_audio(path):
    # Fail closed. Only an on-disk file is accepted; demuxers may not open network protocols.
    try:
        r=subprocess.run(["ffprobe","-v","error","-protocol_whitelist","file","-select_streams","a",
            "-show_entries","stream_tags=language","-of","json","-i",str(path)],
            capture_output=True,timeout=20,check=True)
        return any(str(x.get("tags",{}).get("language","")).lower() in {"ru","rus"}
                   for x in json.loads(r.stdout).get("streams",[]))
    except (OSError,ValueError,subprocess.SubprocessError):
        return False
def checked_root(path):
    p=Path(path)
    if not p.is_absolute() or p!=p.resolve(strict=True) or not p.is_dir():raise ValueError("root not a real directory")
    return p
def owned_path(root,rel):
    if not re.fullmatch(r'[a-f0-9]{32}',rel):raise ValueError("unrecognised job directory")
    p=root/rel
    if os.path.lexists(p) and (p.is_symlink() or not p.is_dir() or p.resolve()!=p):raise ValueError("job directory changed")
    return p
def media_present(roots,c):
    # No fuzzy positive or filename-only guess; validate by approved release digest or canonical title/year.
    film_name=norm(c["title"]);year=str(c["year"])
    for root in roots:
        for base,dirs,files in os.walk(root,followlinks=False,onerror=lambda e: (_ for _ in ()).throw(e)):
            dirs[:]=[d for d in dirs if not (Path(base)/d).is_symlink()]
            for f in files:
                p=Path(base)/f
                if p.is_symlink() or p.suffix.lower() not in (".mp4",".mkv",".avi",".mov",".m4v"):continue
                stem=norm(p.stem.replace("."," ").replace("_"," "))
                if re.fullmatch(re.escape(film_name)+r'\s*[([]?'+year+r'[)\]]?',stem): return True
                if p.stat().st_size==c["bytes"] and digest(p)==c["sha256"]:return True
    return False
def init(db):
    db.row_factory=sqlite3.Row
    db.execute("""CREATE TABLE IF NOT EXISTS job (week TEXT, film TEXT, folder TEXT UNIQUE, name TEXT,
    source TEXT, sha TEXT, bytes INTEGER, task TEXT, stage TEXT, PRIMARY KEY(week,film))""");db.commit()
def single_task(tasks,job,user,share):
    matches=[t for t in tasks if t.get("additional",{}).get("detail",{}).get("destination","").strip("/")==share+"/"+job["folder"]]
    if len(matches)>1:raise ValueError("ambiguous job; no action")
    if not matches:return None
    t=matches[0];d=t["additional"]["detail"]
    if (t.get("username")!=user or t.get("type")!=("bt" if MAG.fullmatch(job["source"]) else "http") or d.get("uri")!=job["source"]
        or (job["task"] and t.get("id")!=job["task"]) or not re.fullmatch(r'dbid_[0-9]+',str(t.get("id","")))):
        raise ValueError("station ownership mismatch; no action")
    return t
def tick(db,now,shows,catalog,hosts,root,share,library,station,cleanup=False,torrent_enabled=False,reporter=None,catalog_search=None):
    init(db);out=[];week=monday(now).isoformat()
    if reporter:telegram_report.init(db)
    if now<cutoff(now):
        for film in sorted({k for when,k,_ in shows if now<when<cutoff(now) and monday(when)==monday(now)}):
            if db.execute("SELECT 1 FROM job WHERE film=? AND stage NOT IN ('purged')",(film,)).fetchone():continue
            got=select(catalog,film,hosts,torrent_enabled)
            if (got is None and catalog_search and torrent_enabled and
                not any(key(c["title"],c["year"])==film for c in catalog)):
                got=catalog_search.find(film,hosts)
            if not got:out.append(("no-approved-source",film));continue
            c,name=got
            if media_present(library,c):out.append(("already-in-library",film));continue
            public=reporter.public(c) if reporter else None
            if reporter and not public:
                out.append(("telegram-missing-public-source",film));continue
            if MAG.fullmatch(c["url"]):
                # Never take over, remove, or duplicate an existing swarm.
                bt=[t for t in station.tasks() if t.get("type")=="bt"]
                uris=[t.get("additional",{}).get("detail",{}).get("uri") for t in bt]
                if any(not isinstance(u,str) or not MAG.fullmatch(u) for u in uris):
                    out.append(("unknown-existing-swarm-retained",film));continue
                if any(u.lower()==c["url"].lower() for u in uris):
                    out.append(("already-in-station",film));continue
            rel=secrets.token_hex(16);p=owned_path(root,rel);p.mkdir(mode=0o700)
            # Persist intent before submitting. If reply is lost, only reconcile; never blindly resubmit.
            db.execute("INSERT INTO job VALUES (?,?,?,?,?,?,?,NULL,'pending')",(week,film,rel,name,c["url"],c["sha256"],c["bytes"]))
            if public:
                display_title=" ".join(c["title"].split())+" ("+str(c["year"])+")"
                db.execute("INSERT INTO report_entry(folder,title,public_url) VALUES (?,?,?)",(rel,display_title,public))
            db.commit()
            station.create(c["url"],share+"/"+rel);out.append(("submitted",film))
    tasks=station.tasks()
    for j in db.execute("SELECT * FROM job WHERE stage!='purged'").fetchall():
        folder=owned_path(root,j["folder"]);t=single_task(tasks,j,station.user,share)
        if t and j["stage"]=="pending":
            db.execute("UPDATE job SET stage='tracked',task=? WHERE folder=?",(t["id"],j["folder"]));db.commit();out.append(("verified-task",j["film"]))
        if reporter and j["week"]==week and now<cutoff(now):
            statuses={"downloading":"Скачивается","finished":"Проверяется","seeding":"Проверяется",
                       "error":"Ошибка загрузки","paused":"Приостановлен"}
            status=statuses.get(t.get("status"),"В очереди") if t else "Нет данных о загрузке"
            db.execute("UPDATE report_entry SET live_status=? WHERE folder=? AND live_status!=?",(status,j["folder"],status))
            db.commit()
        path=folder/j["name"]
        if t and j["stage"]=="tracked" and (t.get("status")=="finished" or (MAG.fullmatch(j["source"]) and t.get("status")=="seeding")) and now<cutoff(now):
            if (not path.is_symlink() and path.is_file() and path.stat().st_nlink==1
                and path.stat().st_size==j["bytes"] and digest(path)==j["sha"] and russian_audio(path)):
                db.execute("UPDATE job SET stage='ready' WHERE folder=?",(j["folder"],));db.commit()
                out.append(("ready-verified-russian-audio",j["film"]))
            else:out.append(("not-ready-check-file-and-audio",j["film"]))
        if not cleanup or now<cutoff(now) or week!=j["week"]:continue
        # Never purge unattested intent. An unknown or missing task is not permission to remove files.
        if j["stage"]=="pending":continue
        path=folder/j["name"]
        if folder.exists() and any(x!=path for x in folder.iterdir()):out.append(("unexpected-file-retained",j["film"]));continue
        if os.path.lexists(path) and (path.is_symlink() or not path.is_file() or path.stat().st_nlink!=1 or
              path.stat().st_size!=j["bytes"] or digest(path)!=j["sha"]):
            out.append(("unverified-file-retained",j["film"]));continue
        if j["stage"] in ("tracked","ready") and not t:out.append(("missing-task-retained",j["film"]));continue
        if t:
            station.delete(t["id"])
            if single_task(station.tasks(),j,station.user,share): raise RuntimeError("station still lists task")
        db.execute("UPDATE job SET stage='task-deleted' WHERE folder=?",(j["folder"],));db.commit()
        if os.path.lexists(path):
            if (path.is_symlink() or not path.is_file() or path.stat().st_nlink!=1 or path.stat().st_size!=j["bytes"]
                or digest(path)!=j["sha"]):raise ValueError("file changed during removal; retained")
            path.unlink()
        if folder.exists():folder.rmdir()
        db.execute("UPDATE job SET stage='purged' WHERE folder=?",(j["folder"],));db.commit();out.append(("purged",j["film"]))
    if reporter and now<cutoff(now):
        try:result=reporter.publish(db,week)
        except Exception:result="telegram-report-failed"
        if result:out.append((result,week))
    return out
def main():
    ap=argparse.ArgumentParser(); ap.add_argument("--config");ap.add_argument("--html");ap.add_argument("--apply",action="store_true");args=ap.parse_args()
    now=dt.datetime.now(TZ)
    if args.apply and args.html:ap.error("test HTML not accepted with --apply")
    if not args.apply:
        html=Path(args.html).read_text() if args.html else fetch(PAGE).decode("utf-8")
        all_,unparsed=schedule(html,now);print(json.dumps({"published":len(all_),"future":[s[2] for s in all_ if now<s[0]<cutoff(now)],"unparsed":unparsed,"mode":"read-only"},ensure_ascii=False));return
    if not args.config:ap.error("--config required")
    conf=json.loads(Path(args.config).read_text())
    if conf.get("enable_downloads") is not True:raise ValueError("enable_downloads disabled")
    root=checked_root(conf["owned_root"])
    if root.name!="Afisha" or root.parent.name.casefold() not in ("download","downloads"):raise ValueError("owned root must be Download/Afisha or Downloads/Afisha")
    share=conf["station_destination"]
    if share!="/".join(root.parts[-2:]):raise ValueError("share must match mount")
    roots=[checked_root(x) for x in conf["library_roots"]]
    if not roots:raise ValueError("no library configured")
    st=checked_root(conf["state_dir"])
    if root==st or root in st.parents:raise ValueError("state must be outside owned root")
    catalog=json.loads(Path(conf["catalog"]).read_text())
    source=conf.get("catalog_search",{})
    searcher=(CatalogSearch(source,fetch) if source.get("enabled") is True
              and conf.get("enable_reviewed_torrents") is True else None)
    tg=conf.get("telegram_reporting",{})
    reporter=(telegram_report.Reporter(tg,os.environ["AFISHA_TELEGRAM_BOT_TOKEN"],fetch)
              if tg.get("enabled") is True and now<cutoff(now) else None)
    # Sunday cleanup does not need Telegram/the website; only the active owner's ledger.
    shows=[] if now>=cutoff(now) else schedule(fetch(PAGE).decode(),now)[0]
    with (st/"afisha.lock").open("a") as lock:
        try:fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
        except BlockingIOError:return
        station=Station(conf["station"],conf["user"],os.environ["AFISHA_DS_PASSWORD"])
        try:
            with contextlib.closing(sqlite3.connect(st/"afisha.sqlite")) as db:
                print(json.dumps(tick(db,now,shows,catalog,set(conf["allowed_hosts"]),root,share,roots,station,
                    conf.get("enable_cleanup") is True,conf.get("enable_reviewed_torrents") is True,reporter,searcher),ensure_ascii=False))
        finally:station.close()
if __name__=="__main__":
    try:main()
    except Exception as e:
        # Avoid printing URLs or credentials that may appear in lower-level exceptions.
        print("Afisha check stopped:",type(e).__name__,file=sys.stderr);sys.exit(1)
