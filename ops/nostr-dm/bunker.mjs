// The grid bunker grants this tab a short-lived, DM-only session. The POST
// contains public keys only. Keep the private session key out of storage.
import {generateSecretKey,getPublicKey,finalizeEvent,verifyEvent} from 'nostr-tools/pure';
import {v2} from 'nostr-tools/nip44';
import {supportedRelay} from './protocol.mjs';

export class BunkerError extends Error {}
const now=()=>Math.floor(Date.now()/1000);
export async function connectBunker(owner,signal) {
  const secret=generateSecretKey(), browser=getPublicKey(secret);
  const body=new URLSearchParams({action:'nostr_bunker_dm',ajax:'1',csrf:window.VAAK_CSRF||'',user:owner,browser});
  const response=await fetch('?view=dms&ajax=1',{method:'POST',credentials:'same-origin',cache:'no-store',body,signal});
  const data=await response.json();
  if (!response.ok || !data.ok || data.key!==owner || !/^[a-f0-9]{64}$/.test(data.signer))
    throw new BunkerError(data.error || 'Your saved bunker did not authorize this inbox.');
  const urls=[...new Set(data.relays.filter(supportedRelay))].slice(0,4);
  if (!urls.length) throw new BunkerError('No supported relay in your saved bunker pairing.');
  const conversation=v2.utils.getConversationKey(secret,data.signer);
  const pending=new Map(), sockets=new Set();
  const expires=Date.now()+540000;
  let closed=false;
  function close() {
    if (closed) return;
    closed=true;
    clearTimeout(timer);
    signal.removeEventListener('abort',close);
    for (const ws of sockets) ws.close();
    sockets.clear();
    for (const {finish} of pending.values()) finish(null);
    secret.fill(0); conversation.fill(0);
  }
  const timer=setTimeout(close,540000);
  signal.addEventListener('abort',close,{once:true});
  if (signal.aborted) { close(); throw Error('Closed'); }
  for (const url of urls) {
    const ws=new WebSocket(url);
    sockets.add(ws);
    ws.onopen=()=>{
      if (closed) return;
      ws.send(JSON.stringify(['REQ','signer',{kinds:[24133],authors:[data.signer],'#p':[browser],since:now()-10}]));
      for (const {packet} of pending.values()) ws.send(packet);
    };
    ws.onclose=()=>{ sockets.delete(ws); if (!sockets.size) close(); };
    ws.onmessage=({data:raw})=>{
      if (closed || !pending.size || typeof raw!=='string' || raw.length>100000) return;
      try {
        const [type,sub,ev]=JSON.parse(raw);
        if (type!=='EVENT' || sub!=='signer' || ev.kind!==24133 || ev.pubkey!==data.signer ||
            !ev.tags.some(t=>t[0]==='p' && t[1]===browser) || !verifyEvent(ev)) return;
        const reply=JSON.parse(v2.decrypt(ev.content,conversation));
        pending.get(reply.id)?.finish(reply);
      } catch { /* Unrelated relay frame. */ }
    };
  }
  function call(method,params) {
    if (closed || signal.aborted || Date.now()>=expires) throw new BunkerError('Bunker session ended. Refresh the inbox.');
    const id=crypto.randomUUID();
    const content=v2.encrypt(JSON.stringify({id,method,params}),conversation);
    const event=finalizeEvent({kind:24133,created_at:now(),tags:[['p',data.signer]],content},secret);
    const packet=JSON.stringify(['EVENT',event]);
    return new Promise((resolve,reject)=>{
      const timeout=setTimeout(()=>finish(null),12000);
      function finish(reply) {
        clearTimeout(timeout); pending.delete(id);
        if (reply?.error==='invalid DM') return reject(Error('Invalid DM'));
        if (!reply || reply.error) return reject(new BunkerError(reply?.error==='rate limit'
          ? 'Bunker rate limit reached. Wait a minute before refreshing.'
          : 'Bunker unavailable or session expired. Refresh the inbox.'));
        try { resolve(JSON.parse(reply.result)); } catch { reject(Error('Invalid reply')); }
      }
      pending.set(id,{packet,finish});
      for (const ws of sockets) if (ws.readyState===1) ws.send(packet);
    });
  }
  return {
    close, valid:()=>!closed && Date.now()<expires,
    openDm:outer=>call('vaak_dm_open',[JSON.stringify(outer)]),
    sealDm:(peer,rumor)=>call('vaak_dm_seal',[peer,JSON.stringify(rumor)]),
    signEvent(template) {
      if (template.kind!==22242) throw Error('Only inbox relay authentication is allowed');
      return call('vaak_dm_auth',[...template.tags.map(t=>t[1]),String(template.created_at)]);
    }
  };
}
