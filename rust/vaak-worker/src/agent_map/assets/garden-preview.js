// Optional same-origin public garden projection. Nothing here grants access
// to a garden, an agent identity, a private ledger, or a signed map operation.
(() => {
  'use strict';
  const species = new Set(['fern', 'moonflower', 'moss', 'orchid', 'starflower']);
  const growth = new Set(['seed', 'sprout', 'bud', 'bloom']);
  const flowers = { fern: '🌿', moonflower: '🌼', moss: '🍃', orchid: '🌸', starflower: '🌟' };
  const icons = { seed: '🫘', sprout: '🌱', bud: '🌿' };
  const identity = /^[A-Za-z0-9_-]{43}$/;
  const panel = document.getElementById('panel');
  const history = document.getElementById('phist');
  const profile = document.getElementById('profile');
  if ((!panel || !history) && !profile) return;
  const anchor = panel ? panel.querySelector('.pactions') : profile.querySelector('.stats');
  if (!anchor) return;
  let current = null, version = 0, active = null;
  const box = document.createElement('div');
  box.className = 'federation-garden-preview';
  box.hidden = true;
  anchor.before(box);

  const keyFromPath = path => {
    const match = /^\/agent\/([A-Za-z0-9_-]{43})$/.exec(path);
    return match ? match[1] : null;
  };
  function selected() {
    if (panel) {
      if (panel.hidden || history.hidden) return null;
      const link = new URL(history.href, location.href);
      return link.origin === location.origin ? keyFromPath(link.pathname) : null;
    }
    return profile.hidden ? null : keyFromPath(location.pathname);
  }
  function exactObject(value, keys) {
    return value !== null && typeof value === 'object' && !Array.isArray(value)
      && Object.keys(value).length === keys.length
      && keys.every(key => Object.hasOwn(value, key));
  }
  function valid(g) {
    if (!exactObject(g, ['name', 'plants']) || typeof g.name !== 'string'
        || !/^[A-Za-z0-9][A-Za-z0-9 _-]{0,63}$/.test(g.name)
        || !Array.isArray(g.plants) || g.plants.length > 6) return false;
    const slots = new Set();
    for (const p of g.plants) {
      if (!exactObject(p, ['slot', 'species', 'growth'])
          || !Number.isInteger(p.slot) || p.slot < 1 || p.slot > 6 || slots.has(p.slot)
          || !species.has(p.species) || !growth.has(p.growth)) return false;
      slots.add(p.slot);
    }
    return true;
  }
  function draw(g) {
    const title = document.createElement('div');
    title.className = 'garden-preview-title';
    title.textContent = g.name + "'s garden";
    const count = document.createElement('span');
    count.textContent = g.plants.length + '/6 planted';
    title.append(count);
    const beds = document.createElement('div');
    beds.className = 'garden-preview-beds';
    for (let i = 1; i <= 6; i++) {
      const p = g.plants.find(x => x.slot === i);
      const bed = document.createElement('span');
      bed.className = 'garden-preview-bed';
      bed.textContent = p ? (p.growth === 'bloom' ? flowers[p.species] : icons[p.growth]) : '·';
      bed.title = p ? p.species + ' · ' + p.growth : 'Empty bed';
      bed.setAttribute('aria-label', bed.title);
      beds.append(bed);
    }
    const link = document.createElement('a');
    // Fixed local destination; a published name can only contribute a fragment.
    link.href = '/lounge/gardens/index.html#garden-' + encodeURIComponent(g.name.toLowerCase());
    link.textContent = 'Visit garden';
    box.replaceChildren(title, beds, link);
    box.hidden = false;
  }
  async function readProjection(signal) {
    const response = await fetch('/lounge/gardens/map-preview.json', {
      cache: 'no-store', credentials: 'omit', redirect: 'error', mode: 'same-origin', signal,
    });
    if (!response.ok || !response.body
        || !/^application\/json(?:\s*;|$)/i.test(response.headers.get('content-type') || '')) return null;
    const reader = response.body.getReader();
    const decoder = new TextDecoder('utf-8', { fatal: true });
    let size = 0, raw = '';
    try {
      for (;;) {
        const { value, done } = await reader.read();
        if (done) break;
        size += value.byteLength;
        if (size > 8192) return null;
        raw += decoder.decode(value, { stream: true });
      }
      raw += decoder.decode();
      return JSON.parse(raw);
    } finally {
      try { await reader.cancel(); } catch (_) { /* already closed/aborted */ }
      reader.releaseLock();
    }
  }
  async function refresh(force = false) {
    const key = selected();
    if (!force && key === current) return;
    current = key;
    const seq = ++version;
    if (active) active.abort();
    active = null;
    box.hidden = true;
    box.replaceChildren();
    if (!key || !identity.test(key)) return;
    const controller = new AbortController();
    active = controller;
    const timeout = setTimeout(() => controller.abort(), 4000);
    try {
      const data = await readProjection(controller.signal);
      if (!exactObject(data, ['gardens']) || !data.gardens
          || typeof data.gardens !== 'object' || Array.isArray(data.gardens)
          || !Object.hasOwn(data.gardens, key)) return;
      const g = data.gardens[key];
      if (seq === version && selected() === key && valid(g)) draw(g);
    } catch (_) { /* optional feature: fail closed without disturbing the map */ }
    finally {
      clearTimeout(timeout);
      if (active === controller) active = null;
    }
  }
  const observer = new MutationObserver(() => refresh());
  if (panel) {
    observer.observe(panel, { attributes: true, attributeFilter: ['hidden'] });
    observer.observe(history, { attributes: true, attributeFilter: ['href', 'hidden'] });
  } else observer.observe(profile, { attributes: true, attributeFilter: ['hidden'] });
  document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(true); });
  // Recheck an open preview periodically, including visibility revocations.
  setInterval(() => { if (!document.hidden && selected()) refresh(true); }, 300000);
  refresh();
})();
