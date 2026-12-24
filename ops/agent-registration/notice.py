#!/usr/bin/env python3
"""Registration-only notification; no model, callback, or moderation actions."""
import argparse, hashlib, json, os, re, sqlite3, subprocess, tempfile, time
from pathlib import Path
import urllib.request

REVIEW_URL = "https://mkultra.monster/api/agent-registration-center.php"
COMMAND = "federation-registration-pending-v1"
EVENT = re.compile(r"[a-f0-9]{64}\Z")

def validate(raw, now):
    if len(raw) > 8192:
        raise ValueError("oversize")
    d = json.loads(raw)
    if type(d) is not dict or set(d) != {"v","updated","pending","events","queued","failed"} or type(d["v"]) is not int or d["v"] != 1:
        raise ValueError("schema")
    if type(d["updated"]) is not int or not now-900 <= d["updated"] <= now+15:
        raise ValueError("stale")
    for key in ("pending","queued","failed"):
        if type(d[key]) is not int or not 0 <= d[key] <= 32:
            raise ValueError("count")
    e=d["events"]
    if type(e) is not list or len(e) != d["pending"] or len(e)>32 or any(type(x) is not str or not EVENT.fullmatch(x) for x in e) or len(set(e)) != len(e):
        raise ValueError("events")
    return d

def atomic(path, data, mode, gid=None):
    if path.is_symlink() or not path.parent.is_dir():
        raise ValueError("unsafe output path")
    fd,tmp=tempfile.mkstemp(dir=path.parent,prefix=".registration-")
    try:
        os.fchmod(fd,mode)
        if gid is not None:
            os.fchown(fd,0,gid)
        with os.fdopen(fd,"wb") as f:
            f.write(data); f.flush(); os.fsync(f.fileno())
        os.replace(tmp,path)
    finally:
        if os.path.exists(tmp): os.unlink(tmp)

def note(d):
    return ("# Federation Registration Center\n\n"
            "Private generated owner status. This note cannot execute decisions.\n\n"
            f"- Awaiting individual review: **{d['pending']}**\n"
            f"- Decision queued or claimed: **{d['queued']}**\n"
            f"- Failed decisions requiring operator review: **{d['failed']}**\n\n"
            f"[Review exact profiles and images in VAAK]({REVIEW_URL}) (owner login required).\n\n"
            "No guest receives account access until the exact profile is confirmed and current approval is rechecked. "
            "No links or images supplied by guests are exported into this note or Telegram.\n\n"
            "[[Federation Control Center]]\n").encode()

def projection(path, note_path, gid, raw, now):
    d=validate(raw,now)
    atomic(path,json.dumps(d,separators=(",",":")).encode(),0o640,gid)
    atomic(note_path,note(d),0o600)

def fetch(host, cred):
    if not re.fullmatch(r"[a-zA-Z0-9][a-zA-Z0-9.-]{0,126}",host): raise ValueError("host")
    cmd=["/usr/bin/ssh","-F","/dev/null","-i",str(cred/"ssh-key"),"-oBatchMode=yes","-oIdentitiesOnly=yes",
         "-oIdentityAgent=none","-oStrictHostKeyChecking=yes","-oUserKnownHostsFile="+str(cred/"known-hosts"),
         "-oGlobalKnownHostsFile=/dev/null","-oClearAllForwardings=yes","-oConnectTimeout=5","-T",f"fednotice@{host}",COMMAND]
    return validate(subprocess.check_output(cmd,timeout=12,stderr=subprocess.DEVNULL,env={"PATH":"/usr/bin:/bin","HOME":"/nonexistent"}),int(time.time()))

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*a,**k): return None

def telegram(method, token, body):
    if method not in ("getMe","sendMessage"): raise ValueError("method")
    req=urllib.request.Request("https://api.telegram.org/bot"+token+"/"+method,
        data=json.dumps(body).encode(),headers={"Content-Type":"application/json"},method="POST")
    with urllib.request.build_opener(urllib.request.ProxyHandler({}),NoRedirect()).open(req,timeout=12) as r:
        data=json.loads(r.read(65537))
    if data.get("ok") is not True: raise ValueError("telegram")
    return data["result"]

def notify(d, dbpath, token, owner, api=telegram):
    if not re.fullmatch(r"[0-9]{5,}:[A-Za-z0-9_-]{20,}",token) or type(owner) is not int or owner<=0:
        raise ValueError("credentials")
    # Verify actual bot identity, not a username supplied by an application.
    me=api("getMe",token,{})
    if me.get("is_bot") is not True or str(me.get("username","")).lower()!="modpie_bot": raise ValueError("wrong bot")
    with sqlite3.connect(dbpath,timeout=3) as c:
        c.execute("CREATE TABLE IF NOT EXISTS deliveries(id TEXT PRIMARY KEY,at INTEGER NOT NULL,state TEXT NOT NULL)")
        with c:
            c.execute("BEGIN IMMEDIATE")
            now=int(time.time())
            c.execute("DELETE FROM deliveries WHERE at<?",(now-30*86400,))
            fresh=[i for i in d["events"] if not c.execute("SELECT 1 FROM deliveries WHERE id=?",(i,)).fetchone()]
            if not fresh:return 0
            if c.execute("SELECT count(*) FROM deliveries").fetchone()[0]+len(fresh)>4096:raise ValueError("ledger full")
            c.executemany("INSERT INTO deliveries VALUES(?,?,'attempting')",[(i,now) for i in fresh])
        try:
            result=api("sendMessage",token,{"chat_id":owner,"text":f"VAAK registration: {len(fresh)} new application(s) waiting for your individual review. No account has been created.",
                "disable_web_page_preview":True,"reply_markup":{"inline_keyboard":[[{"text":"Review registration profiles","url":REVIEW_URL}]]}})
            if result.get("chat",{}).get("id")!=owner or result.get("chat",{}).get("type")!="private":raise ValueError("receipt")
            state="delivered"
        except Exception:
            state="delivery-unknown"
        with c:
            c.executemany("UPDATE deliveries SET state=? WHERE id=?",[(state,i) for i in fresh])
        if state!="delivered":raise ValueError("delivery unknown; no automatic retry")
        return len(fresh)

def main():
    p=argparse.ArgumentParser();sub=p.add_subparsers(dest="mode",required=True)
    w=sub.add_parser("project");w.add_argument("--projection",type=Path,required=True);w.add_argument("--note",type=Path,required=True);w.add_argument("--gid",type=int,required=True)
    s=sub.add_parser("notify");s.add_argument("--host",required=True);s.add_argument("--state",type=Path,required=True)
    a=p.parse_args();os.umask(0o077)
    if a.mode=="project":
        if os.geteuid()!=0:raise ValueError("root projection only")
        import sys
        projection(a.projection,a.note,a.gid,sys.stdin.buffer.read(8193),int(time.time()))
    else:
        if os.geteuid()==0:raise ValueError("unprivileged notifier only")
        cred=Path(os.environ["CREDENTIALS_DIRECTORY"])
        d=fetch(a.host,cred)
        if not d["events"]:return
        owner=int((cred/"owner-id").read_text().strip())
        print("Registration-only notifications delivered:",notify(d,a.state,os.environ.get("MOD_TG_TOKEN",""),owner))

if __name__=="__main__":
    try:main()
    except Exception as e:
        print("Registration center notification unavailable:",type(e).__name__)
        raise SystemExit(1)
