"""Weekly Telegram status for jobs admitted after explicitly enabling reporting."""
import hashlib
import json
import re
from html import escape
from urllib.error import HTTPError
from urllib.parse import urlsplit
from reviewed_torrent import endpoint

def init(db):
    db.execute("""CREATE TABLE IF NOT EXISTS report_entry (
        folder TEXT PRIMARY KEY, title TEXT NOT NULL, public_url TEXT NOT NULL,
        live_status TEXT NOT NULL DEFAULT 'В очереди')""")
    db.execute("""CREATE TABLE IF NOT EXISTS report_delivery (
        week TEXT PRIMARY KEY, chat INTEGER NOT NULL, topic INTEGER NOT NULL,
        bot INTEGER NOT NULL, message INTEGER, digest TEXT NOT NULL)""")
    db.commit()

class Reporter:
    def __init__(self, config, token, get):
        self.chat=config["chat_id"];self.topic=config["topic_id"];hosts=config["public_source_hosts"]
        if (type(self.chat) is not int or not re.fullmatch(r"-100[0-9]{5,15}",str(self.chat))
            or type(self.topic) is not int or not 1<=self.topic<=2**31-1
            or not isinstance(hosts,list) or not hosts or not all(
                isinstance(h,str) and re.fullmatch(r"[a-z0-9.-]+\.[a-z0-9]+",h) for h in hosts)
            or not re.fullmatch(r"[1-9][0-9]{3,15}:[A-Za-z0-9_-]{20,128}",token)):
            raise ValueError("invalid Telegram status configuration")
        self.hosts=set(hosts);self.bot=int(token.split(":")[0]);self._token=token;self._get=get
    def public(self,record):
        # This is intentionally NOT url, lookup_url, torrent_url or a derived link.
        # Explicitly reviewed public SOURCE PAGE, no auth, fragment or direct file.
        candidate=record.get("telegram_public_source")
        if (not isinstance(candidate,str) or len(candidate)>400 or
            not candidate.isascii() or re.search(r"[\x00-\x20\x7f]",candidate)):
            return None
        try:
            source=urlsplit(candidate)
            if source.hostname=="rutracker.org":
                # Only the canonical public topic, not a download/login route.
                if (source.hostname in self.hosts and source.scheme=="https" and
                    source.netloc==source.hostname and source.path=="/forum/viewtopic.php" and
                    re.fullmatch(r"t=[1-9][0-9]*",source.query) and "#" not in candidate and
                    source.geturl()==candidate):
                    return candidate
                return None
            url=endpoint(candidate,self.hosts)
        except ValueError:return None
        if re.search(r"\.(torrent|mp4|mkv|avi|mov|m4v)(/|$)",url,re.I):return None
        return url
    def call(self,method,text,ident=None):
        body=dict(chat_id=self.chat,text=text,parse_mode="HTML",link_preview_options='{"is_disabled":true}')
        if ident is None:body["message_thread_id"]=self.topic
        else:body["message_id"]=ident
        try:
            value=json.loads(self._get("https://api.telegram.org/bot"+self._token+"/"+method,body))
        except HTTPError as exc:
            if ident is not None and exc.code==400:
                with exc:
                    err=json.loads(exc.read(4097))
                if (err.get("error_code")==400 and err.get("description","").lower().startswith(
                    "bad request: message is not modified:")):
                    return ident
            raise RuntimeError("Telegram rejected request") from None
        if not isinstance(value,dict) or value.get("ok") is not True:raise ValueError("Telegram API failure")
        m=value["result"]
        if (m.get("chat",{}).get("id")!=self.chat or m.get("message_thread_id")!=self.topic or
            type(m.get("message_id")) is not int or m["message_id"]<=0 or
            (ident is not None and m["message_id"]!=ident)):
            raise ValueError("Telegram did not confirm message in the configured forum topic")
        return m["message_id"]
    def publish(self,db,week):
        # Caller holds the same exclusive lock as the NAS worker. No independent sender.
        rows=db.execute("""SELECT e.title, e.public_url, e.live_status, j.bytes, j.stage
            FROM report_entry e JOIN job j ON e.folder=j.folder
            WHERE j.week=? AND j.stage IN ('tracked','ready') ORDER BY j.film""",(week,)).fetchall()
        if not rows:return None
        for r in rows:
            # Re-check current allowlist; a later config change may revoke a host.
            if self.public({"telegram_public_source":r["public_url"]}) is None:return "telegram-source-no-longer-approved"
        message=render(week,rows); h=hashlib.sha256(message.encode()).hexdigest()
        saved=db.execute("SELECT * FROM report_delivery WHERE week=?",(week,)).fetchone()
        if saved is not None:
            if (saved["chat"],saved["topic"],saved["bot"])!=(self.chat,self.topic,self.bot):
                return "telegram-destination-changed"
            if saved["message"] is None:return "telegram-initial-send-unconfirmed"
            if saved["digest"]==h:return None
            try:self.call("editMessageText",message,saved["message"])
            except Exception:return "telegram-edit-unconfirmed"
            db.execute("UPDATE report_delivery SET digest=? WHERE week=?",(h,week));db.commit()
            return "telegram-edited"
        # Persist attempted send BEFORE posting. Unknown outcome must never
        # create a second message; an operator can reconcile the real receipt.
        db.execute("INSERT INTO report_delivery VALUES(?,?,?,?,NULL,?)",(week,self.chat,self.topic,self.bot,h));db.commit()
        try:ident=self.call("sendMessage",message)
        except Exception:return "telegram-initial-send-unconfirmed"
        db.execute("UPDATE report_delivery SET message=? WHERE week=?",(ident,week));db.commit()
        return "telegram-sent"

def render(week,rows):
    title=f"Кино на NAS · неделя с {week[8:10]}.{week[5:7]}"
    lines=[title];shown=[title]
    for r in rows:
        status="Готов к просмотру" if r["stage"]=="ready" else r["live_status"]
        suffix=" · "+f'{r["bytes"]/1_000_000_000:.2f}'.rstrip("0").rstrip(".").replace(".",",")+" ГБ · "+status
        shown.append(r["title"]+suffix)
        lines.append('<a href="'+escape(r["public_url"],quote=True)+'">'+escape(r["title"])+'</a>'+escape(suffix))
    if len("\n".join(shown).encode("utf-16-le"))//2>4000:raise ValueError("Telegram weekly status exceeds limit")
    return "\n".join(lines)
