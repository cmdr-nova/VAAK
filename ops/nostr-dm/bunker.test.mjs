import test from 'node:test';
import assert from 'node:assert/strict';
import {generateSecretKey,getPublicKey,finalizeEvent,verifyEvent} from 'nostr-tools/pure';
import {v2} from 'nostr-tools/nip44';
import {connectBunker,BunkerError} from './bunker.mjs';
import {sign} from './protocol.mjs';

test('saved pairing scopes the session to this tab and authenticates bunker replies',async t=>{
  const user=generateSecretKey(), owner=getPublicKey(user), server=generateSecretKey();
  const relay='wss://nos.lol', signer=getPublicKey(server);
  const ctrl=new AbortController();
  const saved={window:globalThis.window,fetch,WebSocket:globalThis.WebSocket};
  t.after(()=>{ctrl.abort();Object.assign(globalThis,saved);});
  let browser, connected=0;
  globalThis.window={VAAK_CSRF:'fixture'};
  globalThis.fetch=async(url,{body})=>{
    browser=body.get('browser');
    assert.deepEqual(Object.fromEntries(body),{action:'nostr_bunker_dm',ajax:'1',csrf:'fixture',user:owner,browser});
    return {ok:true,json:()=>({ok:true,key:owner,signer,relays:['wss://example.invalid',relay,relay]})};
  };
  globalThis.WebSocket=class {
    constructor(url){
      assert.equal(url,relay); connected++;
      queueMicrotask(()=>{this.readyState=1;this.onopen();});
    }
    send(raw){
      const [type,ev]=JSON.parse(raw);
      if(type==='REQ') return;
      assert.equal(ev.pubkey,browser);
      assert.ok(verifyEvent(ev));
      const key=v2.utils.getConversationKey(server,browser);
      const {method,params,id}=JSON.parse(v2.decrypt(ev.content,key));
      assert.equal(method,'vaak_dm_auth');
      const [url,challenge,stamp]=params;
      const auth=finalizeEvent({kind:22242,created_at:Number(stamp),content:'',
        tags:[['relay',url],['challenge',challenge]]},user);
      for(const sk of [generateSecretKey(),server]){
        const reply=sk===server?{id,result:JSON.stringify(auth)}:{id,error:'forged'};
        const response=finalizeEvent({kind:24133,created_at:Number(stamp),tags:[['p',browser]],
          content:v2.encrypt(JSON.stringify(reply),key)},sk);
        this.onmessage({data:JSON.stringify(['EVENT','signer',response])});
      }
    }
    close(){connected--;}
  };
  const session=await connectBunker(owner,ctrl.signal);
  assert.equal(connected,1);
  const event=await sign(session,owner,{kind:22242,created_at:Math.floor(Date.now()/1000)-2,
    content:'',tags:[['relay',relay],['challenge','test']]});
  assert.equal(event.pubkey,owner);
  assert.throws(()=>session.signEvent({kind:1}));
  ctrl.abort();
  assert.equal(connected,0);
  assert.throws(()=>session.openDm({}),BunkerError);
});
