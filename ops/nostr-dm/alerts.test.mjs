import test from 'node:test';
import assert from 'node:assert/strict';
import {deviceAlerts} from './alerts.mjs';

const owner='ab'.repeat(32), peer='cd'.repeat(32);
const start=1760000000000;
const row={id:'de'.repeat(32),peer,pubkey:peer,created_at:start/1000+1,content:'private fixture'};
function fixture() {
  let now=start, queue=Promise.resolve();
  const saved=new Map(), sent=[];
  const locks={request:(_,fn)=>{const result=queue.then(fn);queue=result.catch(()=>{});return result;}};
  const storage={getItem:k=>saved.get(k),setItem:(k,v)=>saved.set(k,v),removeItem:k=>saved.delete(k)};
  const open=(id='7',pk=owner)=>deviceAlerts(id,pk,storage,locks,()=>now);
  const notify=(inbox,batch=[row],visible=false,allow=true,show=(...args)=>sent.push(args))=>
    inbox.deliver(batch,()=>visible,()=>allow,show);
  return {open,notify,sent,saved,tick:ms=>{now+=ms;}};
}
test('only opted-in inbound peers, generic alert, opaque storage scoped to owner and linked key',async()=>{
  const {open,notify,sent,saved}=fixture(), inbox=open();
  await notify(inbox);
  await inbox.set(peer,true);
  await notify(open('8'));
  await notify(open('7','ef'.repeat(32)));
  await notify(inbox,[{...row,pubkey:owner},{...row,created_at:start/1000-1}]);
  assert.equal(sent.length,0);
  await notify(inbox);
  assert.equal(sent.length,1);
  assert.equal(sent[0][0],'New private message');
  for (const value of [owner,peer,row.id,row.content]) assert.ok(!JSON.stringify([sent,...saved]).includes(value));
  await inbox.set(peer,false);
  assert.equal(saved.size,0);
});
test('simultaneous tabs, replay and repeated envelopes deliver once',async()=>{
  const {open,notify,sent}=fixture();
  await open().set(peer,true);
  await Promise.all([notify(open(),[row,row]),notify(open())]);
  await notify(open());
  assert.equal(sent.length,1);
});
test('pending alert survives interruption, requires re-verification and respects backoff',async()=>{
  const {open,notify,sent,tick}=fixture();
  await open().set(peer,true);
  await assert.rejects(notify(open(),[row],false,true,()=>{throw Error('stopped');}));
  await notify(open());
  tick(31000);
  await notify(open(),[]);
  await notify(open(),[row],false,false);
  assert.equal(sent.length,0);
  await notify(open());
  assert.equal(sent.length,1);
});
test('thread already visible, baseline, opt-out and age limit suppress alerts',async()=>{
  const {open,notify,sent,tick}=fixture();
  await open().set(peer,true,[row]);
  await notify(open());
  const other={...row,id:'aa'.repeat(32)};
  await notify(open(),[other],true);
  await notify(open(),[other]);
  await open().set(peer,false);
  await notify(open());
  await open().set(peer,true);
  tick(86402000);
  await notify(open());
  assert.equal(sent.length,0);
});
test('bounded retries after provider failure',async()=>{
  const {open,notify,tick}=fixture();
  await open().set(peer,true);
  let tries=0;
  for(let i=0;i<8;i++){
    await notify(open(),[row],false,true,()=>{tries++; throw Error('interrupted');}).catch(()=>{});
    tick(1000000);
  }
  assert.equal(tries,5);
});
test('expiration while rechecking policy cancels the alert',async()=>{
  const {open,tick}=fixture(), inbox=open();
  await inbox.set(peer,true);
  await inbox.deliver([{...row,expires:start/1000+2}],()=>false,()=>{
    tick(3000);
    return true;
  },()=>assert.fail('expired message'));
});
