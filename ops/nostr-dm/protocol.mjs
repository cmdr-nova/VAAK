// Claude: only the browser signer or grid bunker holds the account key. The server has
// no plaintext inbox and Nostr DMs never enter the public note pipeline.
import {verifyEvent, validateEvent, getEventHash} from 'nostr-tools/pure';
import {createWrap} from 'nostr-tools/nip59';
import {decode, npubEncode} from 'nostr-tools/nip19';

export {npubEncode};
const key = /^[0-9a-f]{64}$/;
const now = () => Math.floor(Date.now()/1000);
export function peerKey(value) {
  const input = value.trim();
  if (key.test(input)) return input;
  if (input.startsWith('npub1')) {
    const out = decode(input);
    if (out.type === 'npub' && key.test(out.data)) return out.data;
  }
  throw Error('Expected a public key');
}

function oneTarget(event) {
  const p = event.tags.filter(t => t[0] === 'p');
  return p.length === 1 && key.test(p[0][1]) ? p[0][1] : null;
}
export async function sign(signer, owner, template) {
  const expected = getEventHash({...template, pubkey:owner});
  const event = await signer.signEvent(template);
  if (event.id !== expected || event.pubkey !== owner || !verifyEvent(event)) throw Error('Signer changed');
  return event;
}
// Equal-sized buckets give every second in the two-day window the same
// probability. Redraw values from the incomplete bucket at the end.
export function sealJitter(random = crypto) {
  const seconds = 48 * 60 * 60;
  const bucket = Math.floor(2 ** 32 / seconds);
  const word = new Uint32Array(1);
  do { random.getRandomValues(word); } while (word[0] >= seconds * bucket);
  return Math.floor(word[0] / bucket);
}

export async function wrap(signer, owner, receiver, rumor) {
  if (signer.sealDm) {
    const seal=await signer.sealDm(receiver,rumor);
    if (seal.kind!==13 || seal.pubkey!==owner || seal.tags.length || !verifyEvent(seal)) throw Error('Invalid bunker seal');
    return createWrap(seal,receiver);
  }
  const content = await signer.nip44.encrypt(receiver, JSON.stringify(rumor));
  const jitter = sealJitter();
  const seal = await sign(signer, owner, {kind:13, created_at:now()-jitter, tags:[], content});
  return createWrap(seal, receiver);
}
export function message(owner, peer, content) {
  if (!key.test(peer) || peer === owner || !content.trim() || content.length > 2000) throw Error('Invalid message');
  const rumor = {kind:14, created_at:now(), pubkey:owner, tags:[['p',peer]], content};
  return {...rumor, id:getEventHash(rumor)};
}
export async function openWrap(signer, owner, hidden, outer) {
  if (outer.kind !== 1059 || !verifyEvent(outer) || oneTarget(outer) !== owner) return null;
  const opened=signer.openDm ? await signer.openDm(outer) : null;
  const seal = opened ? opened.seal : JSON.parse(await signer.nip44.decrypt(outer.pubkey, outer.content));
  if (seal.kind !== 13 || !verifyEvent(seal) || hidden.has(seal.pubkey)) return null;
  const msg = opened ? opened.rumor : JSON.parse(await signer.nip44.decrypt(seal.pubkey, seal.content));
  if (msg.kind !== 14 || !validateEvent(msg) || msg.pubkey !== seal.pubkey || msg.sig != null ||
      !Number.isSafeInteger(msg.created_at) || msg.created_at < 1 || msg.created_at > now()+300 ||
      msg.id !== getEventHash(msg) || msg.tags.some(t=>t[0]==='expiration' && !(Number(t[1])>now()))) return null;
  const to = oneTarget(msg);
  if (!to || (to !== owner && msg.pubkey !== owner)) return null;
  const peer = msg.pubkey === owner ? to : msg.pubkey;
  return peer === owner || hidden.has(peer) ? null : {peer, ...pick(msg)};
}
function pick({id, content, created_at, pubkey, tags}) {
  const deadlines=tags.filter(t=>t[0]==='expiration').map(t=>Number(t[1]));
  return {id, content, created_at, pubkey, ...(deadlines.length?{expires:Math.min(...deadlines)}:{})};
}

// Exact WSS destinations shared with ap-csp.php. Never open arbitrary URLs
// from an untrusted relay or fall back to broadcasting on discovery relays.
const directory = ['wss://purplepag.es','wss://relay.damus.io','wss://nos.lol','wss://relay.primal.net'];
const supported = new Set([...directory,'wss://relay.0xchat.com','wss://auth.nostr1.com',
  'wss://relay.nostr.band','wss://inbox.nostr.wine','wss://relay.nostr.net']);
export const supportedRelay=url=>supported.has(url);
export function destinations(events, who) {
  const latest = events.filter(e => e.kind===10050 && e.pubkey===who && verifyEvent(e))
    .sort((a,b)=>b.created_at-a.created_at || a.id.localeCompare(b.id))[0];
  return [...new Set((latest?.tags || []).filter(t=>t[0]==='relay').map(t=>t[1]?.replace(/\/$/,''))
    .filter(url=>supported.has(url)))].slice(0,4);
}

// One bounded operation per socket. An authenticated read may retry after
// NIP-42. Sending never authenticates as the sender to a recipient relay.
export function exchange(url, filter, event, auth, signal) {
  return new Promise((resolve,reject)=>{
    if (!supported.has(url) || signal.aborted) return reject(Error('Unavailable'));
    const ws = new WebSocket(url), result = [];
    let done=false, authId='', challenged=false, frames=0;
    const finish = ok => {
      if (done) return;
      done=true; clearTimeout(timer); signal.removeEventListener('abort',cancel);
      ws.close();
      if (ok) resolve(result); else reject(Error('Relay unavailable'));
    };
    const cancel=()=>finish(false), timer=setTimeout(cancel,15000);
    signal.addEventListener('abort',cancel,{once:true});
    const send = payload => ws.send(JSON.stringify(payload));
    let sub='dm';
    ws.onerror=ws.onclose=cancel;
    ws.onopen=()=>send(event ? ['EVENT',event] : ['REQ',sub,filter]);
    ws.onmessage=async packet=>{
      if (done) return;
      if (++frames>120 || typeof packet.data!=='string' || packet.data.length>150000) return cancel();
      try {
        const [type,id,data]=JSON.parse(packet.data);
        if (event) {
          if (type==='OK' && id===event.id) finish(data===true);
          return;
        }
        if (type==='AUTH' && auth && !challenged && typeof id==='string' && id.length<=1024) {
          challenged=true;
          const signed=await auth({kind:22242,created_at:now(),content:'',tags:[['relay',url],['challenge',id]]});
          if (!done) { authId=signed.id; send(['AUTH',signed]); }
        } else if (type==='OK' && authId && id===authId) {
          if (data!==true) return cancel();
          authId=''; send(['CLOSE',sub]); sub='inbox'; send(['REQ',sub,filter]);
        } else if (id===sub && type==='EVENT' && data.kind===filter.kinds[0] && verifyEvent(data)) {
          result.push(data);
          if (result.length>=filter.limit) finish(true);
        } else if (id===sub && (type==='EOSE' || type==='CLOSED')) {
          if (!(challenged && sub==='dm')) finish(type==='EOSE');
        }
      } catch { cancel(); }
    };
  });
}
export async function query(urls,filter,auth,signal) {
  const results=await Promise.allSettled(urls.map(url=>exchange(url,filter,null,auth,signal)));
  if (!results.some(r=>r.status==='fulfilled')) throw Error('Relay read failed');
  return results.flatMap(r=>r.value||[]);
}
export async function inboxes(who,signal) {
  const events=await query(directory,{kinds:[10050],authors:[who],limit:3},null,signal);
  return destinations(events,who);
}
export function publish(urls,event,signal) {
  return Promise.any(urls.map(url=>exchange(url,null,event,null,signal)));
}
