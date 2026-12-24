import json,sqlite3,tempfile,time,unittest
from pathlib import Path
from notice import validate,note,notify,REVIEW_URL
class NoticeTests(unittest.TestCase):
    def setUp(self):
        self.now=int(time.time());self.d={"v":1,"updated":self.now,"pending":1,"events":["a"*64],"queued":0,"failed":0}
    def test_bounded_projection(self):
        self.assertEqual(validate(json.dumps(self.d).encode(),self.now),self.d)
        for bad in (dict(self.d,events=["bad"]),dict(self.d,updated=self.now-901),dict(self.d,pending=2),dict(self.d,draft="private")):
            with self.assertRaises(ValueError):validate(json.dumps(bad).encode(),self.now)
        self.assertIn(REVIEW_URL.encode(),note(self.d))
        self.assertNotIn(b"a"*64,note(self.d))
    def test_dedup_and_bot_identity(self):
        with tempfile.TemporaryDirectory() as t:
            path=Path(t)/"ledger.sqlite"
            calls=[]
            def api(method,token,body):
                calls.append((method,body))
                if method=="getMe":return {"is_bot":True,"username":"modpie_bot"}
                return {"chat":{"id":123,"type":"private"}}
            token="123456:"+"x"*25
            self.assertEqual(notify(self.d,path,token,123,api),1)
            self.assertEqual(notify(self.d,path,token,123,api),0)
            messages=[v for m,v in calls if m=="sendMessage"]
            self.assertEqual(len(messages),1)
            self.assertEqual(messages[0]["reply_markup"]["inline_keyboard"][0][0]["url"],REVIEW_URL)
            self.assertNotIn("callback_data",str(messages))
            with self.assertRaises(ValueError):notify(self.d,path,token,123,lambda *a:{"is_bot":True,"username":"different"})
    def test_unknown_delivery_never_retries(self):
        with tempfile.TemporaryDirectory() as t:
            path=Path(t)/"ledger.sqlite"
            def api(method,token,body):
                if method=="getMe":return {"is_bot":True,"username":"modpie_bot"}
                raise TimeoutError()
            token="123456:"+"x"*25
            with self.assertRaises(ValueError):notify(self.d,path,token,123,api)
            self.assertEqual(notify(self.d,path,token,123,api),0)
            with sqlite3.connect(path) as c:self.assertEqual(c.execute("SELECT state FROM deliveries").fetchone()[0],"delivery-unknown")
if __name__=="__main__":unittest.main()
