/* VAAK app script 20. Moved out of api/ap-admin.php (was an inline <script>) so
   browsers cache and precompile it; the shell loads these files in their old order.
   Request values are in VAAK_BOOT.s20, filled by an inline script right before it. */
// Swap a placeholder or broken timeline avatar once a background fetch lands.
// Capture-phase errors see the original URL before onerror replaces it.
(function () {
  const fallback = VAAK_BOOT.s20[0];
  const pending = new Map();
  // Claude: keep the URL for later cards, not a permanent "resolved" flag.
  // All success and retry history is bounded and dies with this document.
  const history = new Map();
  function stateFor(actor) {
    const now = Date.now();
    let state = history.get(actor);
    if (!state || state.until <= now || state.scope !== window.VAAK_CSRF) {
      state = { scope: window.VAAK_CSRF, until: now + 90000, url: '', attempts: 0, tried: new Set() };
    }
    history.delete(actor);
    history.set(actor, state);
    if (history.size > 256) history.delete(history.keys().next().value);
    return state;
  }
  function swap(img, url) {
    img.onerror = function () {
      this.onerror = null;
      this.src = fallback;
      note(this, true);
    };
    img.src = url;
  }
  let timer = 0;
  let flushing = false;
  function isFallback(src) {
    if (!src) return true;
    if (src === fallback) return true;
    return src.indexOf('/img/avatar/default.') !== -1 || src.indexOf('/img/avatar/local-default.') !== -1;
  }
  function actorOf(img) {
    return (img && img.dataset && img.dataset.profileHoverActor) || '';
  }
  function queue(actor, broken) {
    const prev = pending.get(actor);
    pending.set(actor, { broken: !!(prev && prev.broken) || !!broken });
    if (pending.size > 256) pending.delete(pending.keys().next().value);
    if (!timer) timer = setTimeout(flush, 250);
  }
  function note(img, broken) {
    const actor = actorOf(img);
    if (!actor || !/^https:\/\//i.test(actor)) return;
    const src = img.getAttribute('src') || '';
    if (!broken && !isFallback(src)) return;
    const state = stateFor(actor);
    if (!broken && state.url) {
      swap(img, state.url);
      return;
    }
    if (broken) state.url = '';
    queue(actor, broken);
  }
  function scan(root) {
    if (!root || !root.querySelectorAll) return;
    root.querySelectorAll('img.tweet-av[data-profile-hover-actor]').forEach(function (img) {
      if (isFallback(img.getAttribute('src') || '')) note(img, false);
    });
  }
  function apply(actor, url, images) {
    if (!images) return false;
    const state = stateFor(actor);
    if (state.tried.has(url) || state.tried.size >= 4) return false;
    state.tried.add(url);
    let swapped = false;
    images.forEach(function (img) {
      if ((img.getAttribute('src') || '') === url) return;
      swap(img, url);
      swapped = true;
    });
    return swapped;
  }
  function retryLater(actor, broken) {
    const state = stateFor(actor);
    const n = state.attempts;
    const max = broken ? 3 : 2;
    if (n >= max) return;
    const delay = n === 0 ? 1500 : (n === 1 ? 6000 : 12000);
    state.attempts++;
    setTimeout(function () {
      if (history.get(actor) !== state || state.url || state.scope !== window.VAAK_CSRF) return;
      queue(actor, broken);
    }, delay);
  }
  async function flush() {
    timer = 0;
    if (flushing || !pending.size || !window.VAAK_CSRF) return;
    flushing = true;
    const actors = [];
    const broken = [];
    pending.forEach(function (meta, actor) {
      if (actors.length + broken.length >= 40) return;
      pending.delete(actor);
      if (meta.broken) broken.push(actor);
      else actors.push(actor);
    });
    if (!actors.length && !broken.length) { flushing = false; return; }
    try {
      const fd = new FormData();
      fd.set('action', 'avatar_resolve');
      const scope = window.VAAK_CSRF;
      fd.set('csrf', scope);
      actors.forEach(function (actor) { fd.append('actors[]', actor); });
      broken.forEach(function (actor) { fd.append('broken[]', actor); fd.append('actors[]', actor); });
      const res = await fetch('/vaak/?view=home', {
        method: 'POST', body: fd, credentials: 'same-origin',
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
      });
      const data = res.ok ? await res.json() : null;
      const urls = data && data.avatars ? data.avatars : {};
      // One DOM walk per response even when all 40 actors need repairs.
      const cards = new Map();
      document.querySelectorAll('img.tweet-av[data-profile-hover-actor]').forEach(img => {
        const actor = actorOf(img);
        if (!urls[actor]) return;
        if (!cards.has(actor)) cards.set(actor, []);
        cards.get(actor).push(img);
      });
      actors.concat(broken).forEach(function (actor) {
        if (scope !== window.VAAK_CSRF) return;
        const url = urls[actor];
        const wasBroken = broken.indexOf(actor) !== -1;
        if (typeof url === 'string' && /^https:\/\//i.test(url) && apply(actor, url, cards.get(actor))) {
          pending.delete(actor);
          stateFor(actor).url = url;
          return;
        }
        retryLater(actor, wasBroken);
      });
    } catch (_) {
      actors.concat(broken).forEach(function (actor) { retryLater(actor, broken.indexOf(actor) !== -1); });
    }
    flushing = false;
    if (pending.size && !timer) timer = setTimeout(flush, 250);
  }
  document.addEventListener('error', function (ev) {
    const img = ev.target;
    if (!(img instanceof HTMLImageElement) || !img.classList || !img.classList.contains('tweet-av')) return;
    const src = img.currentSrc || img.src || '';
    if (isFallback(src)) return;
    note(img, true);
  }, true);
  scan(document);
  if (typeof MutationObserver !== 'undefined' && document.body) {
    const mo = new MutationObserver(function (records) {
      records.forEach(function (rec) {
        rec.addedNodes.forEach(function (node) {
          if (!node || node.nodeType !== 1) return;
          if (node.matches && node.matches('img.tweet-av[data-profile-hover-actor]')) {
            if (isFallback(node.getAttribute('src') || '')) note(node, false);
          } else {
            scan(node);
          }
        });
      });
    });
    mo.observe(document.body, { childList: true, subtree: true });
  }
})();
