"""Offline tests. Only disposable keys and a temporary signer directory."""
import json
import secrets
import tempfile
import time
import unittest
from pathlib import Path
from unittest.mock import patch

import vaak_bunker as vb


def key():
    return vb.vn.pubkey_of(secrets.token_bytes(32)).hex()


class Inbox(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.state = vb.State(Path(tmp.name))
        self.state.init()
        self.b = vb.Bunker(self.state, secrets.token_bytes(32), [], vb.DEFAULT_KINDS, 20, 500)
        self.client, self.tab, self.peer = key(), key(), key()
        self.owner = self.b.user_pubkey
        self.state.save({"clients": {self.client: {}}})

    def call(self, method, *params, client=None):
        return self.b.handle(client or self.tab, {"id": "test", "method": method, "params": list(params)})

    def authorize(self):
        self.state.save({"clients": {self.client: {"dms": "first"}}})
        result = self.call("vaak_dm_session", self.tab, self.owner, client=self.client)
        self.assertEqual(result["result"], self.owner)

    def test_opt_in_and_identity(self):
        self.assertIn("error", self.call("vaak_dm_session", self.tab, self.owner, client=self.client))
        self.authorize()
        for tab, user in [(self.client, self.owner), (key(), self.peer), (self.owner, self.owner)]:
            self.assertIn("error", self.call("vaak_dm_session", tab, user, client=self.client))
        for method in ["sign_event", "nip44_decrypt", "vaak_dm_session"]:
            self.assertIn("error", self.call(method, key(), self.owner))
        self.assertIn("error", self.call("vaak_dm_open", "{}", client=self.client))

    def test_expiry_and_revocation(self):
        self.authorize()
        params = ("vaak_dm_auth", "wss://nos.lol", "challenge", str(int(time.time())))
        with patch.object(vb.time, "monotonic", return_value=time.monotonic() + 601):
            self.assertIn("error", self.call(*params))
        self.authorize()
        for grant in [False, "second"]:
            self.state.save({"clients": {self.client: {"dms": grant}}})
            self.assertIn("error", self.call(*params))

    def test_relay_scope_and_timestamp(self):
        self.authorize()
        stamp = int(time.time()) - 3
        for url, at in [("wss://example.invalid", stamp), ("wss://nos.lol", stamp - 100)]:
            self.assertIn("error", self.call("vaak_dm_auth", url, "challenge", str(at)))
        signed = json.loads(self.call("vaak_dm_auth", "wss://nos.lol", "challenge", str(stamp))["result"])
        vb.dm_verify(signed, 22242)
        self.assertEqual(signed["created_at"], stamp)

    def test_only_own_single_recipient_messages(self):
        self.authorize()
        m = dict(kind=14, created_at=int(time.time()), content="example", pubkey=self.owner, tags=[["p", self.peer]])
        m["id"] = vb.vn.event_id(m)
        self.assertIn("error", self.call("vaak_dm_seal", key(), json.dumps(m)))
        for target in [self.peer, self.owner]:
            seal = json.loads(self.call("vaak_dm_seal", target, json.dumps(m))["result"])
            vb.dm_verify(seal, 13)
            self.assertIn("error", self.call("vaak_dm_open", json.dumps(seal)))
        for change in [dict(pubkey=key()), dict(tags=m["tags"] + [["p", key()]]), dict(kind=1)]:
            wrong = dict(m, **change)
            wrong["id"] = vb.vn.event_id(wrong)
            self.assertIn("error", self.call("vaak_dm_seal", self.peer, json.dumps(wrong)))


if __name__ == "__main__":
    unittest.main()
