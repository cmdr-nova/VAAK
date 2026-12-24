#!/usr/bin/env python3
"""Private Obsidian projection. Never accesses Bluesky or accepts post text."""
import json
import os
import re
import stat
from datetime import datetime, timezone, timedelta

DID = re.compile(r"did:plc:[a-z2-7]{24}\Z")
POST = re.compile(r"at://(did:plc:[a-z2-7]{24})/app\.bsky\.feed\.post/([A-Za-z0-9._~-]{1,128})\Z")
CID = re.compile(r"b[a-z2-7]{20,120}\Z")
TID = re.compile(r"[234567abcdefghij][234567abcdefghijklmnopqrstuvwxyz]{12}\Z")
COLLECTION = {"like": "Liked post", "boost": "Reposted post", "follow": "Followed account"}

def read_ledger(path, uid):
    with os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW), "rb") as f:
        s = os.fstat(f.fileno())
        if not stat.S_ISREG(s.st_mode) or s.st_uid != uid or s.st_mode & 0o077 or s.st_size > 8388608:
            raise ValueError("unsafe ledger")
        raw = f.read(8388609)
        if len(raw) > 8388608:
            raise ValueError("oversized ledger")
        return json.loads(raw)

def render_confirmed(ledger, expected_did, now):
    if not DID.fullmatch(expected_did) or not isinstance(ledger, dict) or ledger.get("owner_did") != expected_did or ledger.get("version") != 1:
        raise ValueError("wrong ledger")
    attempts = ledger.get("attempts")
    if not isinstance(attempts, list) or len(attempts) > 10000:
        raise ValueError("invalid attempts")
    lines = []
    seen = set()
    for a in reversed(attempts):
        if not isinstance(a, dict) or a.get("state") != "confirmed":
            continue
        kind, author, target, key = (a.get(k) for k in ("kind", "author_did", "target", "rkey"))
        if not all(isinstance(x, str) for x in (kind, author, target, key)) or kind not in COLLECTION or not DID.fullmatch(author) or not TID.fullmatch(key) or key in seen:
            continue
        receipt = a.get("receipt_cid")
        if not isinstance(receipt, str) or not CID.fullmatch(receipt):
            continue
        try:
            t = datetime.fromisoformat(a["created_at"].replace("Z", "+00:00"))
            if t.tzinfo is None or type(a.get("at")) is not int or int(t.timestamp()) != a["at"] or not now - timedelta(days=30) <= t <= now:
                continue
        except (TypeError, ValueError, KeyError, AttributeError, OverflowError):
            continue
        origin = a.get('origin','owner-reviewed engagement')
        if origin not in ('owner-reviewed engagement','autonomous') or (origin == 'autonomous' and kind == 'follow'):
            continue
        if kind == "follow":
            if target != author:
                continue
            link = "https://bsky.app/profile/" + author
        else:
            match = POST.fullmatch(target)
            subject_cid = a.get("cid")
            if not match or match[1] != author or not isinstance(subject_cid, str) or not CID.fullmatch(subject_cid):
                continue
            link = "https://bsky.app/profile/" + match[1] + "/post/" + match[2]
        seen.add(key)
        lines.append("- " + t.astimezone(timezone.utc).strftime("%Y-%m-%d %H:%M UTC") + " · [" + COLLECTION[kind] + "](" + link + ") · " + ("autonomous" if origin == "autonomous" else "owner-reviewed") + "; PDS record confirmed by engagement worker")
        if len(lines) >= 60:
            break
    return lines

def _test():
    now = datetime.now(timezone.utc).replace(microsecond=0)
    own = "did:plc:" + "a" * 24
    actor = "did:plc:" + "b" * 24
    a = {"kind": "like", "state": "confirmed", "author_did": actor,
         "target": f"at://{actor}/app.bsky.feed.post/record", "rkey": "3" * 13,
         "cid": "b" + "a" * 58, "receipt_cid": "b" + "c" * 58,
         "at": int(now.timestamp()), "created_at": now.isoformat(), "text": "DO NOT RENDER"}
    ledger = {"owner_did": own, "version": 1, "attempts": [a, a, dict(a, state="uncertain"), dict(a, target="https://example.org")]}
    lines = render_confirmed(ledger, own, now)
    assert len(lines) == 1 and "Liked post" in lines[0] and "DO NOT RENDER" not in lines[0]
    try:
        render_confirmed(ledger, actor, now)
    except ValueError:
        pass
    else:
        raise AssertionError("owner mismatch")
    ledger["attempts"] = [dict(a, origin="autonomous")]
    assert "autonomous;" in render_confirmed(ledger, own, now)[0]
    ledger["attempts"] = [dict(a, origin="untrusted label")]
    assert render_confirmed(ledger, own, now) == []
    print("engagement journal smoke passed")

if __name__ == "__main__":
    _test()
