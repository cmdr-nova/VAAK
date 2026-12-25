import {sha256} from '@noble/hashes/sha2.js';
import {bytesToHex} from '@noble/hashes/utils.js';
import {npubEncode,peerKey,openWrap,inboxes,query,publish,sign,message,wrap} from './protocol.mjs';

export function showInbox(button, lifetime) {
  const dialog = document.createElement('dialog');
  dialog.className='nostr-dm';
  dialog.setAttribute('aria-label','Nostr direct messages');
  // Static markup only. Relay text, names and errors never become HTML.
  dialog.innerHTML=`
    <header><strong>Nostr messages</strong><button type="button" class="btn btn-ghost" data-close>Close</button></header>
    <p class="meta">One-to-one encrypted messages · NIP-17. Loading contacts relays directly from your browser and may prompt your signer. Closing clears this view.</p>
    <div class="nd-actions"><button class="btn btn-primary" data-load>Load inbox</button>
    <button class="btn" data-new hidden>New message</button></div>
    <p role="status" aria-live="polite"></p>
    <div class="nd-body" hidden>
      <nav aria-label="Nostr conversations"></nav>
      <section><label>Recipient <input type="text" autocomplete="off" spellcheck="false" placeholder="npub or hex public key" data-key></label>
      <div class="nd-thread" role="log" aria-label="Nostr messages"></div>
      <textarea rows="3" maxlength="2000" autocomplete="off" placeholder="Private message" aria-label="Private message"></textarea>
      <button type="button" class="btn btn-primary" data-send>Send encrypted</button></section>
    </div>`;
  button.closest('#dm-workspace').append(dialog);
  const get=q=>dialog.querySelector(q);
  const load=get('[data-load]'), send=get('[data-send]'), recipient=get('[data-key]'), draft=get('textarea');
  const history=get('.nd-thread'), threads=get('nav'), compose=get('[data-new]');
  const status=text=>{get('[role=status]').textContent=text;};
  const controller=new AbortController(), signal=controller.signal;
  const owner=button.dataset.key;
  const records=new Map();
  let hidden=new Set(), selected='', ownRelays=[], busy=false;
  function dispose() {
    controller.abort(); records.clear(); draft.value=''; dialog.remove();
    lifetime?.removeEventListener('abort',dispose);
    window.removeEventListener('pagehide',dispose);
  }
  lifetime?.addEventListener('abort',dispose,{once:true});
  window.addEventListener('pagehide',dispose,{once:true});
  get('[data-close]').onclick=()=>dialog.close();
  dialog.onclose=dispose;
  dialog.showModal();

  async function access() {
    const signer=window.nostr;
    if (!signer?.nip44?.decrypt || !signer.nip44.encrypt || !signer.signEvent || !signer.getPublicKey)
      return status('Use a browser signer with NIP-07 and NIP-44 enabled for your linked Nostr account.');
    if (await signer.getPublicKey()!==owner) return status('Switch your signer to your linked Nostr account.');
    const response=await fetch('?ajax=dm_nostr',{credentials:'same-origin',cache:'no-store',signal});
    const policy=await response.json();
    if (!response.ok || !policy.ok || policy.key!==owner || !Array.isArray(policy.hidden)) {
      records.clear(); history.replaceChildren(); threads.replaceChildren(); get('.nd-body').hidden=true;
      return status('The linked account or moderation settings are unavailable. Reopen Messages.');
    }
    const fingerprints=new Set(policy.hidden);
    hidden={has:key=>fingerprints.has(bytesToHex(sha256(new TextEncoder().encode(key))))};
    for (const [id,m] of records) if (hidden.has(m.peer)) records.delete(id);
    if (hidden.has(selected)) { selected=''; recipient.value=''; draft.value=''; }
    paint();
    return signer;
  }

  function paint() {
    const rows=[...records.values()].sort((a,b)=>a.created_at-b.created_at || a.id.localeCompare(b.id));
    threads.replaceChildren(); history.replaceChildren();
    for (const peer of new Set(rows.map(m=>m.peer).reverse())) {
      const b=document.createElement('button'), npub=npubEncode(peer);
      b.type='button'; b.title=npub; b.textContent=npub.slice(0,13)+'…'+npub.slice(-6);
      if (peer===selected) b.setAttribute('aria-current','true');
      b.onclick=()=>choose(peer); threads.append(b);
    }
    for (const row of rows.filter(row=>row.peer===selected)) {
      const item=document.createElement('article'), stamp=document.createElement('small');
      const mine=row.pubkey===owner;
      item.classList.toggle('nd-mine',mine);
      stamp.textContent=(mine?'You · ':'')+new Date(row.created_at*1000).toLocaleString();
      item.append(stamp,document.createTextNode(row.content)); history.append(item);
    }
    recipient.readOnly=!!selected;
    if (selected) recipient.value=npubEncode(selected);
    history.scrollTop=history.scrollHeight;
  }
  function choose(peer) {
    if (busy || (peer && selected===peer)) return;
    if (draft.value && !confirm('Discard this unsent message?')) return;
    selected=peer; draft.value=''; recipient.value=''; paint();
    (peer?draft:recipient).focus();
  }
  async function run(fn) {
    if (busy || signal.aborted) return;
    busy=true; send.disabled=load.disabled=compose.disabled=draft.disabled=recipient.disabled=true;
    try { await fn(); }
    catch { if (!signal.aborted) status('Could not confirm the request. Check your signer and relay connection before retrying.'); }
    finally {
      busy=false; send.disabled=load.disabled=compose.disabled=draft.disabled=recipient.disabled=false;
    }
  }
  compose.onclick=()=>choose('');
  load.onclick=()=>run(async()=>{
    status('Checking signer and inbox relays…');
    const signer=await access();
    if (!signer) return;
    ownRelays=await inboxes(owner,signal);
    if (!ownRelays.length) return status('No supported inbox relay found. Set your DM relays in a NIP-17 client first.');
    const events=await query(ownRelays,{kinds:[1059],'#p':[owner],limit:40},
      template=>sign(signer,owner,template),signal);
    const unique=new Map(events.map(e=>[e.id,e]));
    let failed=0;
    for (const outer of [...unique.values()].sort((a,b)=>b.created_at-a.created_at).slice(0,40)) {
      if (signal.aborted) return;
      try {
        const m=await openWrap(signer,owner,hidden,outer);
        if (m && !signal.aborted) records.set(m.id,m);
      } catch { failed++; }
    }
    paint(); get('.nd-body').hidden=false; compose.hidden=false; load.textContent='Refresh';
    status((records.size?'Select a conversation or start a new one.':'No recent one-to-one messages found.')+
      (failed?' Some messages could not be decrypted.':''));
  });
  send.onclick=()=>run(async()=>{
    const text=draft.value;
    if (!text.trim()) return status('Write a message first.');
    let peer;
    try { peer=peerKey(recipient.value); } catch { return status('Enter an npub or hex public key.'); }
    status('Checking recipient…');
    const signer=await access();
    if (!signer) return;
    if (peer===owner || hidden.has(peer)) return status('This recipient is unavailable.');
    const dest=await inboxes(peer,signal);
    if (!dest.length) return status('No supported inbox relay was advertised by this recipient.');
    const rumor=message(owner,peer,text);
    const theirs=await wrap(signer,owner,peer,rumor);
    if (signal.aborted) return;
    const mine=await wrap(signer,owner,owner,rumor);
    if (signal.aborted || !(await access()) || hidden.has(peer)) return status('Recipient unavailable.');
    await publish(dest,theirs,signal);
    if (signal.aborted) return;
    draft.value=''; selected=peer; records.set(rumor.id,{...rumor,peer}); paint();
    try { await publish(ownRelays,mine,signal); status('Accepted by a recipient relay.'); }
    catch { status('Recipient relay accepted it. Your own relay copy failed.'); }
  });
}
