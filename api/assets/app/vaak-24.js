/* VAAK app script 24. Background saves.
   Ordinary form POSTs in the shell (follow a hashtag, add a muted word, save a
   setting, …) used to navigate and show the page-level "Saving…" pill until
   the whole page came back. Now they run in the background: the page stays
   put, the job is kept in localStorage so it survives a reload or leaving the
   page, and a failed try is retried (5 tries, about a minute). After the last
   try the change lands in Notifications with a Try again button.
   Server side: api/ap-bg-saves.php (job claims so a retry never runs an
   action twice, and the failure notices). */
(function () {
  'use strict';
  const BOOT = (window.VAAK_BOOT && window.VAAK_BOOT.s03) || [];
  const ACCOUNT = String(BOOT[0] || BOOT[2] || '');
  if (!ACCOUNT || BOOT[4] === true) return; // guests have nothing to save
  const STORE_KEY = 'vaak.bgsave.v1:' + ACCOUNT;
  const MAX_TRIES = 5;
  // Wait before try 2, 3, 4 and 5.
  const RETRY_DELAYS = [2000, 5000, 15000, 30000];
  // A tab holds a job while it sends it; a closed tab's hold runs out.
  const LEASE_MS = 30000;
  const TAB = Math.random().toString(36).slice(2, 10);
  // Keep in step with vaak_bg_excluded_actions() in api/ap-bg-saves.php.
  const EXCLUDED = new Set([
    'switch_account', 'switch_account_add', 'switch_account_remove',
    'change_password', 'set_app_password', 'delete_account',
    '2fa_begin_setup', '2fa_confirm_setup', '2fa_disable',
    'create_api_key', 'bsky_connect', 'bsky_create_account', 'bsky_disconnect',
    'move_out', 'move_prepare_target', 'ie_import', 'ie_follow_continue',
    'save_nostr', 'save_nostr_bunker', 'nostr_bunker_dm', 'downrank_term_preview',
    'sl_link_start', 'phyrian_bridge_start', 'phyrian_sl_start',
    'blog_save', 'blog_delete', 'draft_publish',
    'bg_failure_add', 'bg_failure_dismiss', 'bg_failure_list',
  ]);
  // Views whose cards are posts or timelines: never hide a row there.
  const FEED_VIEWS = new Set(['home', 'local', 'feed', 'bluesky', 'mentions', 'outbox', 'favourites',
    'bookmarks', 'following', 'followers', 'search', 'status', 'bsky_feeds', 'remote_profile', 'profile', 'dms']);

  function csrf() {
    return window.VAAK_CSRF || (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  }
  function toast(msg, isErr) {
    if (typeof window.apAdminToast === 'function') window.apAdminToast(msg, !!isErr);
  }
  function currentView() {
    try { return new URL(window.location.href).searchParams.get('view') || 'home'; } catch (e) { return 'home'; }
  }
  function newId() {
    const a = new Uint8Array(12);
    (window.crypto || window.msCrypto).getRandomValues(a);
    return Array.from(a, (b) => b.toString(16).padStart(2, '0')).join('');
  }

  // ---- storage -----------------------------------------------------------
  function read() {
    try {
      const raw = JSON.parse(localStorage.getItem(STORE_KEY) || '{}');
      return {
        jobs: Array.isArray(raw.jobs) ? raw.jobs : [],
        outbox: Array.isArray(raw.outbox) ? raw.outbox : [],
        onServer: raw.onServer === true,
      };
    } catch (e) {
      return { jobs: [], outbox: [] };
    }
  }
  function write(st) {
    try { localStorage.setItem(STORE_KEY, JSON.stringify(st)); } catch (e) {}
  }
  function updateJob(id, fn) {
    const st = read();
    const job = st.jobs.find((j) => j.id === id);
    if (job) fn(job, st);
    write(st);
    return job || null;
  }
  function dropJob(id) {
    const st = read();
    st.jobs = st.jobs.filter((j) => j.id !== id);
    write(st);
  }

  // ---- which forms go to the background ----------------------------------
  function formAction(form, submitter) {
    const raw = (submitter && submitter.hasAttribute && submitter.hasAttribute('formaction'))
      ? submitter.getAttribute('formaction') : (form.getAttribute('action') || '');
    try { return new URL(raw || window.location.href, window.location.href); } catch (e) { return null; }
  }
  function formFields(form, submitter) {
    let fd;
    try { fd = submitter ? new FormData(form, submitter) : new FormData(form); } catch (e) {
      fd = new FormData(form);
      if (submitter && submitter.name) fd.append(submitter.name, submitter.value || '');
    }
    const pairs = [];
    let hasFile = false;
    fd.forEach((value, key) => {
      if (typeof value !== 'string') {
        if (value && value.size > 0) hasFile = true;
        return;
      }
      if (key === 'csrf' || key === 'bg_job') return;
      pairs.push([key, value]);
    });
    return { pairs, hasFile };
  }
  function fieldValue(pairs, name) {
    for (const p of pairs) if (p[0] === name) return p[1];
    return '';
  }
  function eligible(form, submitter) {
    if (!(form instanceof HTMLFormElement)) return false;
    const method = String((submitter && submitter.getAttribute && submitter.getAttribute('formmethod')) || form.method || 'get').toLowerCase();
    if (method !== 'post') return false;
    if (form.id === 'compose-form' || form.getAttribute('data-ajax-submit') === '1') return false;
    if (form.hasAttribute('data-no-bg')) return false;
    const target = String(form.getAttribute('target') || '');
    if (target && target !== '_self') return false;
    if (form.querySelector('input[type="password"]')) return false;
    const url = formAction(form, submitter);
    if (!url || url.origin !== window.location.origin || !/^\/vaak\/?$/.test(url.pathname)) return false;
    const actionEl = form.querySelector('input[name="action"]');
    const action = String((submitter && submitter.name === 'action' && submitter.value) || (actionEl && actionEl.value) || '');
    if (!action || EXCLUDED.has(action)) return false;
    const files = form.querySelectorAll('input[type="file"]');
    for (const f of files) if (f.files && f.files.length) return false;
    return true;
  }
  window.vaakBgEligible = function (form, submitter) {
    try { return eligible(form, submitter || null); } catch (e) { return false; }
  };

  // muted_word_add -> "Add muted word", save_profile -> "Save profile".
  function humanAction(action) {
    const words = action.split('_').filter(Boolean);
    const verbs = ['add', 'remove', 'delete', 'create', 'save', 'update', 'send', 'reply', 'answer', 'clear', 'cancel', 'edit', 'retry', 'move', 'refresh'];
    if (words.length > 1 && verbs.includes(words[words.length - 1])) words.unshift(words.pop());
    const text = words.join(' ');
    return text.charAt(0).toUpperCase() + text.slice(1);
  }
  function labelFor(form, submitter, pairs) {
    if (form.dataset && form.dataset.bgLabel) return form.dataset.bgLabel;
    const action = fieldValue(pairs, 'action');
    const tag = fieldValue(pairs, 'tag').replace(/^#+/, '').trim();
    if (action === 'follow_tag' && tag) return 'Follow #' + tag;
    if (action === 'unfollow_tag' && tag) return 'Unfollow #' + tag;
    let text = '';
    if (submitter) {
      text = submitter.tagName === 'INPUT' ? String(submitter.value || '')
        : String(submitter.getAttribute('aria-label') || submitter.textContent || submitter.getAttribute('title') || '');
    }
    text = text.replace(/\s+/g, ' ').trim();
    // A one-word button ("Add", "Save", "×") says too little in a notice.
    if (text.length > 60 || !/\S\s+\S/.test(text)) text = humanAction(action);
    return text;
  }

  // ---- optimistic page touches -------------------------------------------
  // Rows that a remove-type action takes away fade out at once (lists in
  // Settings / Library pages only, never post cards) and come back if the
  // change fails while the page is still open.
  const REMOVE_RX = /^(un(?!deprioritize)|remove_|delete_)|_(remove|delete|dismiss|ignore|cancel|reject|unlink|disable|clear)$/;
  const ADD_RX = /(_add|_create|_send|_reply|_answer)$/;
  const hiddenRows = new Map();
  function optimistic(form, action, jobId, pairs) {
    if (action === 'follow_tag' || action === 'unfollow_tag') { tagsOptimistic(form, action, jobId); return; }
    if (MOD_ACTIONS.has(action)) {
      // An open ⋯ panel is portaled to <body>; closing puts it back in its
      // card, so the card's own menu fields count as its author again.
      if (typeof window.vaakClosePostActionMenus === 'function') {
        try { window.vaakClosePostActionMenus(); } catch (e) {}
      } else {
        const menu = form.closest('details.post-action-menu');
        if (menu) menu.removeAttribute('open');
      }
      const target = modTarget(action, pairs);
      if (target) modHide(target, jobId, form);
      if (FEED_VIEWS.has(currentView())) return;
    }
    if (FEED_VIEWS.has(currentView())) return;
    if (REMOVE_RX.test(action)) {
      const row = form.closest('article.tweet, li, tr');
      if (row && !row.querySelector('[data-status-id], .tweet-body, .post-body') && !row.closest('#timeline-items')) {
        row.hidden = true;
        hiddenRows.set(jobId, row);
      }
    } else if (ADD_RX.test(action)) {
      form.querySelectorAll('input[type="text"], input[type="url"], input:not([type]), textarea').forEach((el) => {
        if (el.type !== 'hidden') el.value = '';
      });
    }
  }
  function tagsOptimistic(form, action, jobId) {
    const tagInput = form.querySelector('input[name="tag"]');
    const tag = String(tagInput ? tagInput.value : '').replace(/^#+/, '').trim();
    if (!tag) return;
    if (form.hasAttribute('data-search-tag-follow')) {
      const chip = form.closest('.search-tag');
      if (chip) chip.classList.add('is-following');
      const state = document.createElement('a');
      state.className = 'search-tag-state';
      state.href = '?view=tags';
      state.title = 'You follow this tag. Manage followed tags';
      state.textContent = 'following';
      form.replaceWith(state);
      return;
    }
    if (currentView() !== 'tags') return;
    if (action === 'unfollow_tag') {
      const row = form.closest('article.tweet');
      if (row) { row.hidden = true; hiddenRows.set(jobId, row); }
      return;
    }
    // follow_tag from the Tags page: add the row now, clear the box.
    if (tagInput.type !== 'hidden') tagInput.value = '';
    const heading = Array.from(document.querySelectorAll('section.main h3')).find((h) => /Followed hashtags/.test(h.textContent || ''));
    if (!heading) return;
    const exists = Array.from(document.querySelectorAll('section.main article.tweet .who'))
      .some((w) => (w.textContent || '').trim().toLowerCase() === '#' + tag.toLowerCase());
    if (exists) return;
    const empty = heading.nextElementSibling && heading.nextElementSibling.classList.contains('empty') ? heading.nextElementSibling : null;
    const art = document.createElement('article');
    art.className = 'tweet';
    art.dataset.bgPending = jobId;
    const hd = document.createElement('div');
    hd.className = 'tweet-hd';
    const who = document.createElement('div');
    who.className = 'who';
    who.textContent = '#' + tag;
    hd.appendChild(who);
    const acts = document.createElement('div');
    acts.className = 'tweet-actions';
    const view = document.createElement('a');
    view.href = '?view=search&q=' + encodeURIComponent('#' + tag) + '&type=statuses';
    view.textContent = 'View posts';
    const un = document.createElement('form');
    un.method = 'post';
    un.action = '?view=tags';
    un.style.display = 'inline';
    [['action', 'unfollow_tag'], ['return_view', 'tags'], ['tag', tag], ['csrf', csrf()]].forEach(([n, v]) => {
      const i = document.createElement('input');
      i.type = 'hidden'; i.name = n; i.value = v;
      un.appendChild(i);
    });
    const btn = document.createElement('button');
    btn.className = 'btn btn-ghost';
    btn.type = 'submit';
    btn.style.cssText = 'padding:.35rem .9rem;font-size:.85rem';
    btn.textContent = 'Unfollow';
    un.appendChild(btn);
    acts.appendChild(view);
    acts.appendChild(document.createTextNode(' '));
    acts.appendChild(un);
    art.appendChild(hd);
    art.appendChild(acts);
    if (empty) empty.replaceWith(art); else heading.after(art);
    hiddenRows.set(jobId, { added: art });
  }
  function undoOptimistic(jobId) {
    modUndo(jobId);
    const row = hiddenRows.get(jobId);
    if (!row) return;
    hiddenRows.delete(jobId);
    if (row.added) { if (row.added.isConnected) row.added.remove(); return; }
    if (row.isConnected) row.hidden = false;
  }
  function settleOptimistic(jobId) {
    modSettle(jobId);
    const row = hiddenRows.get(jobId);
    hiddenRows.delete(jobId);
    if (row && !row.added && row.isConnected) row.remove();
    if (row && row.added) delete row.added.dataset.bgPending;
  }

  // ---- blocks and mutes leave open timelines at once ----------------------
  // The server filters every later page load, but cards already on screen
  // would stay until a reload. Hide them when the button is pressed, bring
  // them back if the save fails, and once it is saved also hide the cards
  // that name the account another way (Bluesky DID vs handle, /@user vs
  // /users/user). Other open tabs of the same account follow along.
  const MOD_ACTIONS = new Set(['user_block_add', 'mute_remote', 'block_actor', 'block_add', 'block_domain']);
  const MOD_KEY = 'vaak.modhide.v1:' + ACCOUNT;
  const modHidden = new Map();
  function modTarget(action, pairs) {
    const kind = fieldValue(pairs, 'kind');
    const mute = action === 'mute_remote' || kind === 'mute';
    const raw = String(fieldValue(pairs, action === 'mute_remote' || action === 'block_actor' ? 'actor_id'
      : action === 'block_domain' ? 'domain' : 'target') || '').trim();
    if (!raw) return null;
    if (/^https:\/\//i.test(raw)) return { refs: [raw], host: '', mute };
    if (raw.includes('@')) return null; // a handle: the server resolves it
    if (action === 'mute_remote') return null;
    return { refs: [], host: raw.toLowerCase().replace(/^https?:\/\//, '').split('/')[0].replace(/^\.+|\.+$/g, ''), mute };
  }
  function modDecode(v) {
    try { return decodeURIComponent(v); } catch (e) { return v; }
  }
  /** Every form an actor ref can take on a card, lowercased. */
  function modKeys(ref) {
    let r = String(ref || '').trim().replace(/\/+$/, '');
    if (!r) return [];
    r = modDecode(r).toLowerCase();
    const out = [r];
    let m;
    if (r.startsWith('did:')) out.push('https://bsky.app/profile/' + r);
    else if ((m = /^https:\/\/bsky\.app\/profile\/([^/?#]+)$/.exec(r))) out.push(m[1].replace(/^@/, ''));
    else if ((m = /^https:\/\/bsky\.brid\.gy\/ap\/(did:[^/?#]+)$/.exec(r))) out.push(m[1], 'https://bsky.app/profile/' + m[1]);
    else if ((m = /^https:\/\/([^/]+)\/(?:users\/|@)([^/?#]+)$/.exec(r)) && !/^\d+$/.test(m[2])) {
      out.push('https://' + m[1] + '/users/' + m[2], 'https://' + m[1] + '/@' + m[2]);
    }
    return out;
  }
  function modHost(ref) {
    const m = /^https:\/\/([^/?#:]+)/i.exec(String(ref || '').trim());
    return m ? m[1].toLowerCase() : '';
  }
  /** The accounts a timeline card stands for: author, booster, quoted
   *  author (their avatars, names and the card's own ⋯ menu). Mentions in
   *  the text carry none of these, matching the server filter. */
  function cardRefs(item) {
    const refs = [];
    if (item.dataset && item.dataset.rankActor) refs.push(item.dataset.rankActor);
    item.querySelectorAll('[data-profile-hover-actor], [data-rank-actor]').forEach((el) => {
      refs.push(el.getAttribute('data-profile-hover-actor') || el.getAttribute('data-rank-actor') || '');
    });
    item.querySelectorAll('details.post-action-menu input[name="actor_id"], details.post-action-menu input[name="return_actor"]').forEach((el) => refs.push(el.value));
    return refs;
  }
  function onOwnProfile(keys) {
    const v = currentView();
    if (v !== 'remote_profile' && v !== 'profile') return false;
    let actor = '';
    try { actor = new URL(window.location.href).searchParams.get('actor') || ''; } catch (e) {}
    return modKeys(actor).some((k) => keys.has(k));
  }
  function modHide(target, jobId, origin) {
    const keys = new Set();
    (target.refs || []).forEach((r) => modKeys(r).forEach((k) => keys.add(k)));
    const host = String(target.host || '').toLowerCase();
    if (!keys.size && !host) return null;
    const hit = (item) => cardRefs(item).some((ref) => {
      if (modKeys(ref).some((k) => keys.has(k))) return true;
      if (!host) return false;
      const h = modHost(ref);
      return h !== '' && h !== 'bsky.app' && (h === host || h.endsWith('.' + host));
    });
    const hidden = modHidden.get(jobId) || [];
    // The live column plus columns parked by soft navigation (detached DOM
    // that comes back on Back or a Home tap).
    // A muted account still shows on its own profile (server rule).
    const roots = target.mute && onOwnProfile(keys) ? [] : [document];
    if (typeof window.vaakParkedColumnRoots === 'function') {
      try { roots.push(...window.vaakParkedColumnRoots()); } catch (e) {}
    }
    roots.forEach((root) => root.querySelectorAll('#timeline-items').forEach((list) => {
      Array.from(list.children).forEach((item) => {
        if (!(item instanceof HTMLElement) || item.hidden || !item.matches('article.tweet, [data-timeline-key]')) return;
        // The card whose own menu was used goes too, whatever names it carries.
        if (hit(item) || (origin && root === document && item.contains(origin))) { item.hidden = true; hidden.push(item); }
      });
    }));
    if (hidden.length) modHidden.set(jobId, hidden);
    return hit;
  }
  /** Held posts behind the New posts bar, live and parked. Only after a
   *  save: a failed one cannot put them back. */
  function modPrunePending(hit) {
    if (typeof window.novaDropFromPendingTimeline === 'function') window.novaDropFromPendingTimeline(hit);
    if (typeof window.vaakParkedTimelineSnaps !== 'function') return;
    let snaps = [];
    try { snaps = window.vaakParkedTimelineSnaps(); } catch (e) {}
    snaps.forEach((snap) => {
      if (!snap || !snap.pendingHtml) return;
      const tpl = document.createElement('template');
      tpl.innerHTML = String(snap.pendingHtml);
      let removed = 0;
      Array.from(tpl.content.querySelectorAll('article.tweet')).forEach((card) => {
        if (card.parentElement && card.parentElement.closest('article.tweet')) return; // nested quote
        if (hit(card)) { card.remove(); removed++; }
      });
      if (!removed) return;
      snap.pendingHtml = tpl.innerHTML;
      snap.pendingCount = Math.max(0, (Number(snap.pendingCount) || 0) - removed);
      snap.pendingSourceCount = Math.max(0, (Number(snap.pendingSourceCount) || 0) - removed);
      if (!snap.pendingCount) { snap.pendingHtml = ''; snap.pendingSourceCount = 0; }
    });
  }
  function modUndo(jobId) {
    const items = modHidden.get(jobId);
    modHidden.delete(jobId);
    if (items) items.forEach((el) => { if (el.isConnected) el.hidden = false; });
  }
  function modSettle(jobId) {
    const items = modHidden.get(jobId);
    modHidden.delete(jobId);
    if (items) items.forEach((el) => { if (el.isConnected) el.remove(); });
  }
  /** Saved: the server's alias list catches cards that named the account
   *  another way. Tell the account's other tabs too. */
  function modSaved(job, hide) {
    if (!hide || typeof hide !== 'object') return;
    const hit = modHide(hide, job.id);
    if (hit) modPrunePending(hit);
    try { localStorage.setItem(MOD_KEY, JSON.stringify({ hide, at: Date.now(), tab: TAB })); } catch (e) {}
  }
  window.addEventListener('storage', (ev) => {
    if (ev.key !== MOD_KEY || !ev.newValue) return;
    try {
      const msg = JSON.parse(ev.newValue);
      if (!msg || !msg.hide || Date.now() - (msg.at || 0) > 60000) return;
      const id = 'tab-' + newId();
      const hit = modHide(msg.hide, id);
      modSettle(id);
      if (hit) modPrunePending(hit);
    } catch (e) {}
  });

  // ---- queue -------------------------------------------------------------
  function enqueue(url, pairs, label, refresh) {
    const job = {
      id: newId(),
      refresh: !!refresh,
      url,
      fields: pairs,
      label,
      pageHref: window.location.href,
      createdAt: Date.now(),
      tries: 0,
      nextAt: 0,
      leaseTab: '',
      leaseUntil: 0,
      lastError: '',
    };
    const st = read();
    st.jobs.push(job);
    write(st);
    pump();
    return job;
  }
  function relativeUrl(u) {
    return u.pathname + u.search;
  }
  /** Send a form in the background. Returns the job id, or '' when the form
   *  cannot go to the background (the caller then submits it normally). */
  function submitForm(form, submitter) {
    if (!eligible(form, submitter || null)) return '';
    const url = formAction(form, submitter || null);
    const { pairs } = formFields(form, submitter || null);
    const label = labelFor(form, submitter || null, pairs);
    const action = fieldValue(pairs, 'action');
    // Adds on list pages (muted words, invites, feeds…): the new row only
    // exists in the server's page, so that page is reloaded once it is saved.
    const refresh = ADD_RX.test(action) && action !== 'follow_tag' && !FEED_VIEWS.has(currentView());
    const job = enqueue(relativeUrl(url), pairs, label, refresh);
    optimistic(form, action, job.id, pairs);
    return job.id;
  }
  window.vaakBgSave = { submit: submitForm };

  // Last in line: specialised handlers (likes, follows, DMs, composer…) call
  // preventDefault first and keep their own flows.
  window.addEventListener('submit', function (ev) {
    if (ev.defaultPrevented) return;
    const form = ev.target;
    const submitter = ev.submitter || null;
    if (!eligible(form, submitter)) return;
    ev.preventDefault();
    if (typeof window.vaakHideLoading === 'function') window.vaakHideLoading();
    submitForm(form, submitter);
  });

  let pumping = false;
  let timer = 0;
  async function pump() {
    if (pumping) return;
    pumping = true;
    try {
      for (;;) {
        if (navigator.onLine === false) break;
        const now = Date.now();
        const st = read();
        // In order: an unfollow queued after a follow must not overtake it.
        const job = st.jobs.find((j) => !(j.leaseTab && j.leaseTab !== TAB && j.leaseUntil > now));
        if (!job || job.nextAt > now) break;
        job.leaseTab = TAB;
        job.leaseUntil = now + LEASE_MS;
        write(st);
        await run(job);
      }
    } finally {
      pumping = false;
      schedule();
    }
  }
  function schedule() {
    clearTimeout(timer);
    const st = read();
    if (!st.jobs.length) return;
    const now = Date.now();
    let next = Infinity;
    st.jobs.forEach((j) => {
      const leasedElsewhere = j.leaseTab && j.leaseTab !== TAB && j.leaseUntil > now;
      next = Math.min(next, leasedElsewhere ? j.leaseUntil : j.nextAt);
    });
    timer = setTimeout(pump, Math.max(250, Math.min(LEASE_MS, next - now)));
  }

  async function run(job) {
    const body = new URLSearchParams();
    job.fields.forEach((p) => body.append(p[0], p[1]));
    body.set('csrf', csrf());
    body.set('bg_job', job.id);
    const text = body.toString();
    let res;
    try {
      res = await fetch(job.url, {
        method: 'POST',
        body: text,
        credentials: 'same-origin',
        // Finishes even if the page is left mid-request (small bodies only).
        keepalive: text.length < 60000,
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
          'Accept': 'text/html,application/json;q=0.9',
        },
      });
    } catch (e) {
      return retry(job, 'Could not reach VAAK.');
    }
    const bg = res.headers.get('X-VAAK-Bg') || '';
    if (bg === 'done') return succeed(job, '');
    if (bg === 'running') return retry(job, 'Still running.');
    let finalUrl = '';
    try { finalUrl = new URL(res.url || '', window.location.href).search; } catch (e) {}
    if (res.status === 401 || res.headers.get('X-VAAK-Auth') === 'required' || /[?&]mode=login\b/.test(finalUrl)) {
      return fail(job, 'You were signed out.', false);
    }
    if (res.status >= 500 || res.status === 408 || res.status === 429 || res.status === 409) {
      return retry(job, 'The server answered ' + res.status + '.');
    }
    const type = res.headers.get('Content-Type') || '';
    let notice = '';
    let error = '';
    let hide = null;
    if (type.includes('application/json')) {
      const data = await res.json().catch(() => null);
      if (!data) return retry(job, 'The answer was cut off.');
      if (data.ok === false) error = String(data.error || 'That did not work.');
      else { notice = String(data.notice || ''); hide = data.hide || null; }
    } else {
      let html = '';
      try { html = await res.text(); } catch (e) { return retry(job, 'The answer was cut off.'); }
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const err = doc.querySelector('.flash.err span');
      const ok = doc.querySelector('.flash.ok span');
      if (err) error = (err.textContent || '').trim();
      else if (ok) notice = (ok.textContent || '').trim();
      else if (res.status >= 400) error = 'The server answered ' + res.status + '.';
    }
    if (error) return fail(job, error, false);
    // A redirect to another page (a new Discuss topic): go there if the
    // person is still where they pressed the button.
    if (res.redirected && window.location.href === job.pageHref) {
      try {
        const to = new URL(res.url, window.location.href);
        const from = new URL(job.url, window.location.href);
        if (to.origin === window.location.origin && to.search !== from.search && to.search !== window.location.search) {
          succeed(job, '');
          window.location.assign(to.href);
          return;
        }
      } catch (e) {}
    }
    modSaved(job, hide);
    return succeed(job, notice);
  }

  let lastEditAt = 0;
  document.addEventListener('input', () => { lastEditAt = Date.now(); }, true);
  function succeed(job, notice) {
    dropJob(job.id);
    settleOptimistic(job.id);
    toast(notice || (job.label + ': saved.'), false);
    try {
      window.dispatchEvent(new CustomEvent('vaak:bg-saved', { detail: { action: fieldValue(job.fields || [], 'action') } }));
    } catch (e) {}
    if (job.refresh && window.location.href === job.pageHref && lastEditAt <= job.createdAt
        && !read().jobs.some((j) => j.pageHref === job.pageHref)) {
      // Quiet GET of the same page (no Saving… pill): shows what was added.
      setTimeout(() => {
        if (window.location.href === job.pageHref && lastEditAt <= job.createdAt) window.location.replace(job.pageHref);
      }, 900);
    }
  }
  function retry(job, why) {
    let giveUp = false;
    updateJob(job.id, (j) => {
      j.tries = (j.tries || 0) + 1;
      j.lastError = why;
      j.leaseTab = '';
      j.leaseUntil = 0;
      if (j.tries >= MAX_TRIES) giveUp = true;
      else j.nextAt = Date.now() + RETRY_DELAYS[Math.min(j.tries - 1, RETRY_DELAYS.length - 1)];
    });
    if (giveUp) fail(job, why, true);
  }
  /** retried: true after five tries (goes to Notifications); false for an
   *  answer that a retry cannot fix (shown at once, nothing kept). */
  function fail(job, why, retried) {
    dropJob(job.id);
    undoOptimistic(job.id);
    if (!retried) {
      toast(why || (job.label + ' did not work.'), true);
      return;
    }
    const st = read();
    st.outbox = st.outbox.filter((r) => r.id !== job.id);
    st.outbox.unshift({
      id: job.id,
      url: job.url,
      label: job.label,
      fields: job.fields,
      error: why || '',
      attempts: MAX_TRIES,
      failed_at: new Date().toISOString(),
      local: true,
    });
    st.outbox = st.outbox.slice(0, 20);
    write(st);
    toast('Sorry, ' + job.label + ' failed after ' + MAX_TRIES + ' tries. It is in your Notifications.', true);
    setBadge(true);
    syncOutbox();
    paintFailures();
  }

  // ---- failure notices -----------------------------------------------------
  let serverFailures = null;
  async function post(fields) {
    const body = new URLSearchParams(fields);
    body.set('csrf', csrf());
    const res = await fetch('/vaak/', {
      method: 'POST',
      body,
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    });
    const data = await res.json().catch(() => null);
    if (!res.ok || !data || !data.ok) throw new Error('bg_failure');
    return data;
  }
  let syncing = false;
  async function syncOutbox() {
    if (syncing || navigator.onLine === false) return;
    syncing = true;
    try {
      for (const row of read().outbox) {
        const data = await post({
          action: 'bg_failure_add', id: row.id, url: row.url, label: row.label,
          error: row.error || '', attempts: String(row.attempts || MAX_TRIES), fields: JSON.stringify(row.fields || []),
        });
        // Without Redis the server keeps nothing: the browser copy stays.
        if (data.stored) {
          serverFailures = Array.isArray(data.failures) ? data.failures : serverFailures;
          const st = read();
          st.outbox = st.outbox.filter((r) => r.id !== row.id);
          st.onServer = true;
          write(st);
        }
      }
    } catch (e) {
      // Try again on the next page load or when the network comes back.
    } finally {
      syncing = false;
    }
  }
  function allFailures() {
    const seen = new Set();
    const out = [];
    read().outbox.concat(serverFailures || []).forEach((r) => {
      if (!r || !r.id || seen.has(r.id)) return;
      seen.add(r.id);
      out.push(r);
    });
    return out;
  }
  function noteServer(on) {
    const st = read();
    if (!!st.onServer === on) return;
    st.onServer = on;
    write(st);
  }
  function setBadge(on) {
    const b = document.getElementById('notif-bgfail-badge');
    if (b) b.hidden = !on;
  }
  function badgeShown() {
    const b = document.getElementById('notif-bgfail-badge');
    return !!(b && !b.hidden);
  }
  async function dismiss(id) {
    const st = read();
    st.outbox = st.outbox.filter((r) => r.id !== id);
    write(st);
    if (serverFailures) serverFailures = serverFailures.filter((r) => r.id !== id);
    paintFailures();
    try {
      const data = await post({ action: 'bg_failure_dismiss', id });
      serverFailures = Array.isArray(data.failures) ? data.failures : serverFailures;
      noteServer(!!(serverFailures && serverFailures.length));
    } catch (e) {}
    setBadge(allFailures().length > 0);
    paintFailures();
  }
  // A Nostr send no relay took (api/ap-bg-saves.php kind "nostr"): the
  // worker sends the same signed event again (5 sends at most, 30 s apart).
  async function nostrTryAgain(row) {
    let data = null;
    try {
      const body = new URLSearchParams({ action: 'nostr_retry', event_id: String(row.event_id || ''), csrf: csrf() });
      const res = await fetch('/vaak/', {
        method: 'POST', body, credentials: 'same-origin',
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      });
      data = await res.json().catch(() => null);
    } catch (e) {}
    if (!data || !data.ok) { toast((data && data.error) || 'VAAK could not send it again. Try in a minute.', true); return; }
    toast(data.records_only ? 'Saving it on VAAK again…' : 'Sending it to Nostr again…');
    if (serverFailures) serverFailures = serverFailures.filter((r) => r.id !== row.id);
    paintFailures();
    setBadge(allFailures().length > 0);
    setTimeout(() => { refreshFailures(); }, 15000);
  }
  function tryAgain(row) {
    if (row.kind === 'nostr') { nostrTryAgain(row); return; }
    const pairs = Array.isArray(row.fields) ? row.fields.filter((p) => Array.isArray(p) && p.length === 2) : [];
    if (!pairs.length) return;
    enqueue(row.url, pairs, row.label || 'That change');
    dismiss(row.id);
  }
  function failureCard(row) {
    const art = document.createElement('article');
    art.className = 'tweet bg-fail';
    art.dataset.bgFail = row.id;
    const msg = document.createElement('div');
    msg.className = 'bg-fail-text';
    if (row.kind === 'nostr') {
      const max = row.max_attempts || MAX_TRIES;
      msg.textContent = (row.stage === 'save'
        ? 'Your “' + (row.label || 'Nostr action') + '” reached Nostr, but VAAK couldn’t save it here (try ' + (row.attempts || 1) + ' of ' + max + ').'
        : 'Your “' + (row.label || 'Nostr action') + '” didn’t reach any relay (try ' + (row.attempts || 1) + ' of ' + max + ').')
        + (row.can_retry ? ' Try again?' : ' VAAK won’t try again; do it again from the post if you still want it.');
    } else {
      msg.textContent = 'Sorry, “' + (row.label || 'that change') + '” failed after ' + (row.attempts || MAX_TRIES) + ' tries. Try again?';
    }
    art.appendChild(msg);
    const meta = document.createElement('div');
    meta.className = 'meta';
    let when = '';
    try {
      const d = new Date(row.failed_at);
      if (!isNaN(d)) when = d.toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    } catch (e) {}
    meta.textContent = [row.error || '', when].filter(Boolean).join(' · ');
    if (meta.textContent) art.appendChild(meta);
    const acts = document.createElement('div');
    acts.className = 'tweet-actions';
    const again = document.createElement('button');
    again.type = 'button';
    again.className = 'btn btn-primary';
    again.textContent = 'Try again';
    again.addEventListener('click', () => tryAgain(row));
    const no = document.createElement('button');
    no.type = 'button';
    no.className = 'btn btn-ghost';
    no.textContent = 'Dismiss';
    no.addEventListener('click', () => dismiss(row.id));
    if (row.kind !== 'nostr' || row.can_retry) acts.appendChild(again);
    acts.appendChild(no);
    art.appendChild(acts);
    return art;
  }
  function paintFailures() {
    const items = document.querySelector('#timeline-items[data-view="mentions"]');
    const old = document.querySelector('.bg-fail-list');
    if (!items || !items.isConnected) { if (old) old.remove(); return; }
    const rows = allFailures();
    if (!rows.length) { if (old) old.remove(); return; }
    const box = document.createElement('section');
    box.className = 'bg-fail-list';
    box.setAttribute('aria-label', 'Changes that could not be saved');
    rows.forEach((r) => box.appendChild(failureCard(r)));
    if (old) old.replaceWith(box);
    else items.parentNode.insertBefore(box, items);
  }
  let loadingList = false;
  async function onNotifications() {
    if (!document.querySelector('#timeline-items[data-view="mentions"]')) return;
    // Ask the server only when its badge says there is something to show.
    if (serverFailures === null && (badgeShown() || read().onServer) && !loadingList) {
      loadingList = true;
      try {
        const data = await post({ action: 'bg_failure_list' });
        serverFailures = Array.isArray(data.failures) ? data.failures : [];
        noteServer(serverFailures.length > 0);
      } catch (e) {
        serverFailures = null;
      } finally {
        loadingList = false;
      }
    }
    paintFailures();
    setBadge(allFailures().length > 0);
  }

  // Ask the server for its notices now (a background Nostr send may have
  // failed since the page loaded): badge and Notifications follow.
  async function refreshFailures() {
    try {
      const data = await post({ action: 'bg_failure_list' });
      serverFailures = Array.isArray(data.failures) ? data.failures : [];
      noteServer(serverFailures.length > 0);
    } catch (e) {
      return allFailures();
    }
    paintFailures();
    setBadge(allFailures().length > 0);
    return allFailures();
  }
  window.vaakBgFailuresRefresh = refreshFailures;

  // Soft navigation replaces section.main's children: look again each time.
  function watchMain() {
    const main = document.querySelector('section.main');
    if (!main || main.dataset.bgWatch === '1') return;
    main.dataset.bgWatch = '1';
    new MutationObserver(() => {
      if (document.querySelector('#timeline-items[data-view="mentions"]') && !document.querySelector('.bg-fail-list')) onNotifications();
    }).observe(main, { childList: true });
  }

  // Leaving the page: let the next page pick the job up at once. A request
  // still in flight (keepalive) finishes; the server's claim then answers the
  // resent copy with "running" or "done" instead of running it twice.
  window.addEventListener('pagehide', () => {
    const st = read();
    let changed = false;
    st.jobs.forEach((j) => { if (j.leaseTab === TAB) { j.leaseTab = ''; j.leaseUntil = 0; changed = true; } });
    if (changed) write(st);
  });
  window.addEventListener('online', () => { pump(); syncOutbox(); });
  window.addEventListener('storage', (ev) => { if (ev.key === STORE_KEY) schedule(); });
  if (read().outbox.length) setBadge(true);
  watchMain();
  onNotifications();
  syncOutbox();
  pump();
})();
