// Claude: no relay event, peer, plaintext or signing capability goes to PHP.
// Receipts are local to one VAAK login + linked key. Only a freshly verified
// message can trigger a retry. The saved record alone cannot authorize one.
import {sha256} from '@noble/hashes/sha2.js';
import {bytesToHex} from '@noble/hashes/utils.js';

const hash=value=>bytesToHex(sha256(new TextEncoder().encode(value)));
const day=86400000;
export function deviceAlerts(viewer,owner,storage,locks,clock=Date.now) {
  if (!/^[1-9]\d*$/.test(viewer) || !/^[a-f0-9]{64}$/.test(owner) || !locks?.request) throw Error('Unavailable');
  const scope='vaak.nd.'+hash(viewer+'/'+owner);
  const key=id=>hash(scope+'/'+id);
  const read=()=>{
    const data=JSON.parse(storage.getItem(scope) || '{"peers":{},"seen":{}}');
    if (!data?.peers || !data?.seen) throw Error('Invalid settings');
    return data;
  };
  const save=data=>{
    for (const [id,r] of Object.entries(data.seen)) if (r.until<=clock()) delete data.seen[id];
    // Never evict a live receipt to make room for a replay.
    if (Object.keys(data.peers).length) storage.setItem(scope,JSON.stringify(data));
    else storage.removeItem(scope);
  };
  const enabled=peer=>Boolean(read().peers[key(peer)]);
  const active=()=>Object.keys(read().peers).length>0;
  async function set(peer,on,existing=[]) {
    return locks.request(scope,()=>{
      const data=read();
      if (on) {
        data.peers[key(peer)]=clock();
        for (const m of existing) if (m.peer===peer) data.seen[key(m.id)]={until:clock()+2*day,done:true};
      } else delete data.peers[key(peer)];
      save(data);
    });
  }
  async function deliver(messages,visible,authorize,show) {
    return locks.request(scope,async()=>{
      const data=read(), now=clock(), batch=new Map();
      for (const m of messages) {
        const start=data.peers[key(m.peer)], sent=m.created_at*1000;
        if (!start || (m.expires && m.expires*1000<=now) || m.pubkey!==m.peer || m.peer===owner || sent<start || sent<now-day || sent>now+300000) continue;
        const id=key(m.id);
        if (!data.seen[id] && Object.keys(data.seen).length>=4096) continue;
        const row=data.seen[id] ??= {until:now+2*day,attempts:0,next:0};
        if (visible(m.peer)) row.done=true;
        if (!row.done && row.next<=now && row.attempts<5) batch.set(id,m);
      }
      save(data);
      if (!batch.size || !(await authorize())) return;
      // A failed or interrupted display can be retried on a later verified load.
      for (const [id,m] of batch) {
        if (visible(m.peer) || (m.expires && m.expires*1000<=clock())) {
          data.seen[id].done=true;
          batch.delete(id);
        }
      }
      if (!batch.size) return save(data);
      for (const id of batch.keys()) {
        const row=data.seen[id];
        row.next=now + 30000 * (++row.attempts)**2;
      }
      save(data);
      await show('New private message',{
        tag:'vaak-private',renotify:false,body:'',data:{url:'/vaak/?view=dms'}
      });
      for (const id of batch.keys()) data.seen[id].done=true;
      save(data);
    });
  }
  return {enabled,active,set,deliver};
}
