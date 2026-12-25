import test from 'node:test';
import assert from 'node:assert/strict';
import {generateSecretKey,getPublicKey,finalizeEvent} from 'nostr-tools/pure';
import {v2} from 'nostr-tools/nip44';
import {createWrap,unwrapEvent,wrapEvent} from 'nostr-tools/nip59';
import {sealJitter,message,wrap,openWrap,peerKey,npubEncode,destinations,exchange} from './protocol.mjs';

function identity() {
  const secret=generateSecretKey(), pub=getPublicKey(secret);
  const k=p=>v2.utils.getConversationKey(secret,p);
  return {secret,pub,signEvent:e=>finalizeEvent(e,secret), nip44:{
    encrypt:(p,text)=>v2.encrypt(text,k(p)), decrypt:(p,body)=>v2.decrypt(body,k(p))
  }};
}
const a=identity(), b=identity(), c=identity();
const rumor=message(a.pub,b.pub,'Hello 🌙');
const wire=x=>JSON.parse(JSON.stringify(x));
const open=(outer,hidden=[])=>openWrap(b,b.pub,new Set(hidden),wire(outer));

test('NIP-17 author and recipient copies interoperate with nostr-tools',async()=>{
  for (const target of [a,b]) {
    const outer=await wrap(a,a.pub,target.pub,rumor);
    assert.equal(outer.kind,1059);
    assert.ok(!JSON.stringify(outer).includes(rumor.content));
    assert.deepEqual(unwrapEvent(outer,target.secret),rumor);
    const row=await openWrap(target,target.pub,new Set(),wire(outer));
    assert.equal(row.peer,target===a?b.pub:a.pub);
    assert.equal(row.id,rumor.id);
  }
  const external=wrapEvent({kind:14,tags:[['p',b.pub]],content:'Outside'},a.secret,b.pub);
  assert.equal((await open(external)).content,'Outside');
});

test('outer and seal signatures, rumor identity, address and audience are mandatory',async()=>{
  const outer=await wrap(a,a.pub,b.pub,rumor);
  assert.equal(await open({...outer,content:'bad'}),null);
  assert.equal(await open(outer,[a.pub]),null);
  assert.equal(await open(await wrap(a,a.pub,c.pub,rumor)),null);
  assert.equal(await open(await wrap(c,c.pub,b.pub,rumor)),null);
  assert.equal(await open(await wrap(a,a.pub,b.pub,{...rumor,content:'forged'})),null);
  assert.equal(await open(await wrap(a,a.pub,b.pub,message(a.pub,c.pub,'other'))),null);
  const group=wrapEvent({kind:14,tags:[['p',b.pub],['p',c.pub]],content:'group'},a.secret,b.pub);
  assert.equal(await open(group),null);
  const seal=JSON.parse(b.nip44.decrypt(outer.pubkey,outer.content));
  assert.equal(await open(createWrap({...seal,sig:'0'.repeat(128)},b.pub)),null);
  await assert.rejects(wrap(a,c.pub,b.pub,rumor));
});

test('only current signed inbox destinations are used',async()=>{
  const relay=(who,at,url)=>who.signEvent({kind:10050,content:'',created_at:at,tags:[['relay',url]]});
  const list=[relay(a,1,'wss://nos.lol/'),relay(b,3,'wss://relay.primal.net')];
  assert.deepEqual(destinations(list,a.pub),['wss://nos.lol']);
  assert.deepEqual(destinations([...list,relay(a,2,'wss://unlisted.test')],a.pub),[]);
  assert.deepEqual(destinations([],a.pub),[]);
  assert.equal(peerKey(npubEncode(b.pub)),b.pub);
  assert.throws(()=>peerKey('nsec1invalid'));
  await assert.rejects(exchange('wss://unlisted.test',{},null,null,new AbortController().signal));
});

test('seal timestamps reject the incomplete bucket and include both endpoints',()=>{
  const bucket = Math.floor(2 ** 32 / 172800);
  const words = [0, bucket-1, bucket, 172800*bucket, 0xffffffff, 172800*bucket-1];
  const source = {getRandomValues(word) {
    assert.ok(words.length);
    word[0] = words.shift();
  }};
  assert.deepEqual(Array.from({length:4},()=>sealJitter(source)), [0,0,1,172799]);
  assert.equal(words.length,0);
});
