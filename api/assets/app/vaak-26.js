// Composer @mention suggestions: window.vaakMentionSuggest.
//
// Typing "@ali" in the composer asks /vaak/?ajax=mention_suggest (server:
// api/ap-mention-suggest.php) and lists matching VAAK, fediverse and Bluesky
// accounts under the caret. Picking one writes the handle that network
// expects (@user, @user@host or @handle.bsky.social) and adds a "Mentioning"
// chip under the text box, so you can see who the post will reach. A chip
// goes away when its handle is no longer in the text.
//
// Works on every #compose-content (inline, reply/quote pop-out, edit) through
// delegated listeners, because those forms are built and moved at runtime.
(function () {
  'use strict';
  if (window.vaakMentionSuggest) return;

  const SELECTOR = 'textarea#compose-content, textarea[data-mention-suggest]';
  const ENDPOINT = '/vaak/?ajax=mention_suggest&q=';
  const DEBOUNCE_MS = 180;
  const NET = {
    local: { label: 'VAAK', icon: 'ph-house' },
    fedi: { label: 'Fediverse', icon: 'ph-globe-hemisphere-west' },
    bsky: { label: 'Bluesky', icon: 'ph-butterfly' }
  };
  // "@" at the start or after whitespace/an opening bracket, then the handle
  // typed so far, right before the caret. Emails (a@b) never match.
  const TOKEN_RE = /(^|[\s(\[{"'“‘])@([A-Za-z0-9_.\-]+(?:@[A-Za-z0-9.\-]*)?)$/;

  const cache = new Map();
  const picks = new WeakMap(); // textarea -> Map(lowercase insert -> row)
  let box = null;
  let active = null; // { ta, start, end, rows, index }
  let timer = 0;
  let inflight = null;
  let seq = 0;

  function ensureBox() {
    if (box) return box;
    box = document.createElement('div');
    box.className = 'mention-suggest';
    box.id = 'mention-suggest';
    box.setAttribute('role', 'listbox');
    box.setAttribute('aria-label', 'Mention suggestions');
    box.hidden = true;
    // Keep focus (and the phone keyboard) in the text box while tapping.
    box.addEventListener('mousedown', (e) => e.preventDefault());
    box.addEventListener('click', (e) => {
      const opt = e.target instanceof Element ? e.target.closest('.mention-suggest__opt') : null;
      if (!opt || !active) return;
      choose(Number(opt.dataset.index));
    });
    document.body.appendChild(box);
    return box;
  }

  function close() {
    if (box) {
      box.hidden = true;
      box.innerHTML = '';
    }
    if (active && active.ta) {
      active.ta.removeAttribute('aria-activedescendant');
      active.ta.setAttribute('aria-expanded', 'false');
    }
    active = null;
  }

  function tokenAt(ta) {
    if (ta.selectionStart !== ta.selectionEnd) return null;
    const pos = ta.selectionStart;
    const before = ta.value.slice(Math.max(0, pos - 120), pos);
    const m = TOKEN_RE.exec(before);
    if (!m) return null;
    const q = m[2];
    if (!q || q.length > 100) return null;
    return { q, start: pos - q.length - 1, end: pos };
  }

  // Pixel position of the caret inside a textarea, via a mirror div.
  function caretRect(ta, index) {
    const cs = getComputedStyle(ta);
    const div = document.createElement('div');
    const props = ['boxSizing', 'width', 'borderTopWidth', 'borderRightWidth', 'borderBottomWidth',
      'borderLeftWidth', 'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft', 'fontStyle',
      'fontVariant', 'fontWeight', 'fontStretch', 'fontSize', 'lineHeight', 'fontFamily', 'textAlign',
      'textTransform', 'textIndent', 'letterSpacing', 'wordSpacing', 'tabSize'];
    props.forEach((p) => { div.style[p] = cs[p]; });
    div.style.position = 'absolute';
    div.style.visibility = 'hidden';
    div.style.top = '0';
    div.style.left = '-9999px';
    div.style.whiteSpace = 'pre-wrap';
    div.style.overflowWrap = 'break-word';
    div.style.overflow = 'hidden';
    div.textContent = ta.value.slice(0, index);
    const mark = document.createElement('span');
    mark.textContent = '\u200b';
    div.appendChild(mark);
    document.body.appendChild(div);
    const r = ta.getBoundingClientRect();
    const lh = parseFloat(cs.lineHeight) || parseFloat(cs.fontSize) * 1.3 || 18;
    const top = r.top + mark.offsetTop - ta.scrollTop;
    const left = r.left + mark.offsetLeft - ta.scrollLeft;
    document.body.removeChild(div);
    return { top, left, bottom: top + lh, taRect: r };
  }

  function place(ta, index) {
    const b = ensureBox();
    const c = caretRect(ta, index);
    const vv = window.visualViewport;
    const viewH = vv ? vv.height + vv.offsetTop : window.innerHeight;
    const viewW = document.documentElement.clientWidth || window.innerWidth;
    const width = Math.min(22 * 16, viewW - 16);
    b.style.width = width + 'px';
    const caretTop = Math.max(c.taRect.top, Math.min(c.top, c.taRect.bottom));
    const caretBottom = Math.max(c.taRect.top, Math.min(c.bottom, c.taRect.bottom));
    let left = Math.min(Math.max(8, c.left - 12), viewW - width - 8);
    b.style.left = Math.round(left) + 'px';
    const h = b.offsetHeight || 240;
    const below = viewH - caretBottom - 8;
    const above = caretTop - 8;
    if (below >= Math.min(h, 200) || below >= above) {
      b.style.top = Math.round(caretBottom + 4) + 'px';
      b.style.bottom = 'auto';
      b.style.maxHeight = Math.max(120, Math.floor(below - 4)) + 'px';
    } else {
      b.style.top = 'auto';
      b.style.bottom = Math.round(window.innerHeight - caretTop + 4) + 'px';
      b.style.maxHeight = Math.max(120, Math.floor(above - 4)) + 'px';
    }
  }

  function el(tag, cls, text) {
    const n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  }

  // Avatar, or the name's first letter when there is none or it fails.
  function avatar(row, cls) {
    const letter = () => {
      const s = el('span', cls + ' mention-av-letter', ((row.name || row.handle || '?').replace(/^@/, '').trim()[0] || '?').toUpperCase());
      s.setAttribute('aria-hidden', 'true');
      return s;
    };
    if (typeof row.avatar !== 'string' || row.avatar.indexOf('https://') !== 0) return letter();
    const img = el('img', cls);
    img.alt = '';
    img.loading = 'lazy';
    img.decoding = 'async';
    img.referrerPolicy = 'no-referrer';
    img.src = row.avatar;
    img.addEventListener('error', () => { img.replaceWith(letter()); }, { once: true });
    return img;
  }

  function hasTwin(row) {
    return row.network === 'local' && typeof row.bsky_handle === 'string' && row.bsky_handle.charAt(0) === '@';
  }

  function netBadge(row) {
    const n = NET[row.network] || NET.fedi;
    const s = el('span', 'mention-net mention-net--' + (NET[row.network] ? row.network : 'fedi'));
    const i = el('i', 'ph ' + n.icon);
    i.setAttribute('aria-hidden', 'true');
    s.appendChild(i);
    s.appendChild(document.createTextNode(' ' + n.label));
    return s;
  }

  function render() {
    const b = ensureBox();
    b.innerHTML = '';
    if (!active || !active.rows.length) {
      close();
      return;
    }
    active.rows.forEach((row, i) => {
      const opt = el('div', 'mention-suggest__opt');
      opt.id = 'mention-suggest-opt-' + i;
      opt.setAttribute('role', 'option');
      opt.dataset.index = String(i);
      opt.setAttribute('aria-selected', i === active.index ? 'true' : 'false');
      opt.appendChild(avatar(row, 'mention-suggest__av'));
      const text = el('div', 'mention-suggest__text');
      const line1 = el('div', 'mention-suggest__name', row.name || row.handle);
      const line2 = el('div', 'mention-suggest__handle', row.handle);
      text.appendChild(line1);
      text.appendChild(line2);
      opt.appendChild(text);
      const meta = el('div', 'mention-suggest__meta');
      meta.appendChild(netBadge(row));
      // A VAAK account with its own Bluesky account: one row, both badges.
      if (hasTwin(row)) {
        meta.appendChild(netBadge({ network: 'bsky' }));
        opt.title = row.handle + ' (also ' + row.bsky_handle + ' on Bluesky)';
      }
      if (row.following) meta.appendChild(el('span', 'mention-suggest__follow', 'Following'));
      opt.appendChild(meta);
      b.appendChild(opt);
    });
    b.hidden = false;
    active.ta.setAttribute('aria-expanded', 'true');
    active.ta.setAttribute('aria-controls', 'mention-suggest');
    highlight();
    place(active.ta, active.start);
  }

  function highlight() {
    if (!box || !active) return;
    box.querySelectorAll('.mention-suggest__opt').forEach((o, i) => {
      const on = i === active.index;
      o.setAttribute('aria-selected', on ? 'true' : 'false');
      o.classList.toggle('is-active', on);
      if (on) {
        active.ta.setAttribute('aria-activedescendant', o.id);
        try { o.scrollIntoView({ block: 'nearest' }); } catch (_) {}
      }
    });
  }

  function choose(i) {
    if (!active) return;
    const row = active.rows[i];
    const ta = active.ta;
    if (!row || typeof row.insert !== 'string') return;
    // The text may have moved since the request; use the token at the caret.
    const tok = tokenAt(ta) || { start: active.start, end: active.end };
    const before = ta.value.slice(0, tok.start);
    let after = ta.value.slice(tok.end);
    const ins = row.insert + (after.startsWith(' ') ? '' : ' ');
    ta.value = before + ins + after;
    const pos = before.length + ins.length + (after.startsWith(' ') ? 1 : 0);
    close();
    ta.focus();
    try { ta.setSelectionRange(pos, pos); } catch (_) {}
    remember(ta, row);
    ta.dispatchEvent(new Event('input', { bubbles: true }));
  }

  // ---- "Mentioning" chips ------------------------------------------------

  function hasHandle(text, handle) {
    const esc = handle.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    return new RegExp('(^|[^A-Za-z0-9_@])' + esc + '(?![A-Za-z0-9_.@-]*[A-Za-z0-9_@-])', 'i').test(text);
  }

  function chipsFor(ta) {
    let wrap = ta.parentElement && ta.parentElement.querySelector(':scope > .mention-chips');
    if (!wrap) {
      wrap = el('div', 'mention-chips');
      wrap.setAttribute('aria-live', 'polite');
      ta.insertAdjacentElement('afterend', wrap);
    }
    return wrap;
  }

  function remember(ta, row) {
    let m = picks.get(ta);
    if (!m) { m = new Map(); picks.set(ta, m); }
    m.set(row.insert.toLowerCase(), row);
    syncChips(ta);
  }

  function syncChips(ta) {
    const m = picks.get(ta);
    if (!m) return;
    m.forEach((row, key) => { if (!hasHandle(ta.value, row.insert)) m.delete(key); });
    const existing = ta.parentElement && ta.parentElement.querySelector(':scope > .mention-chips');
    if (!m.size) {
      if (existing) existing.remove();
      return;
    }
    const wrap = existing || chipsFor(ta);
    wrap.innerHTML = '';
    wrap.appendChild(el('span', 'mention-chips__label', 'Mentioning'));
    m.forEach((row) => {
      const chip = el('span', 'mention-chip mention-chip--' + (NET[row.network] ? row.network : 'fedi'));
      chip.title = row.handle + ' (' + (NET[row.network] || NET.fedi).label + ')';
      chip.appendChild(avatar(row, 'mention-chip__av'));
      chip.appendChild(el('span', 'mention-chip__name', row.name || row.handle));
      const i = el('i', 'ph ' + (NET[row.network] || NET.fedi).icon + ' mention-chip__net');
      i.setAttribute('aria-label', (NET[row.network] || NET.fedi).label);
      chip.appendChild(i);
      if (hasTwin(row)) {
        const b = el('i', 'ph ' + NET.bsky.icon + ' mention-chip__net mention-chip__net--bsky');
        b.setAttribute('aria-label', NET.bsky.label);
        chip.appendChild(b);
        chip.title = row.handle + ' (VAAK, and ' + row.bsky_handle + ' on Bluesky)';
      }
      wrap.appendChild(chip);
    });
  }

  // The composer clears its text after posting without an input event, so
  // re-check the chips now and then while any are showing.
  setInterval(() => {
    document.querySelectorAll('.mention-chips').forEach((wrap) => {
      const ta = wrap.previousElementSibling;
      if (ta && ta.matches && ta.matches(SELECTOR)) syncChips(ta);
      else wrap.remove();
    });
  }, 1000);

  // ---- fetching ------------------------------------------------------------

  function lookup(ta, tok) {
    const key = tok.q.toLowerCase();
    const mine = ++seq;
    const show = (rows) => {
      if (mine !== seq || document.activeElement !== ta) return;
      const now = tokenAt(ta);
      if (!now || now.q.toLowerCase() !== key) return;
      active = { ta, start: now.start, end: now.end, rows: Array.isArray(rows) ? rows : [], index: 0 };
      render();
    };
    if (cache.has(key)) {
      show(cache.get(key));
      return;
    }
    if (inflight) { try { inflight.abort(); } catch (_) {} }
    const ctl = typeof AbortController === 'function' ? new AbortController() : null;
    inflight = ctl;
    fetch(ENDPOINT + encodeURIComponent(key), {
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      signal: ctl ? ctl.signal : undefined
    })
      .then((r) => (r.ok ? r.json() : null))
      .then((j) => {
        const rows = j && j.ok && Array.isArray(j.accounts) ? j.accounts : [];
        if (cache.size > 200) cache.clear();
        cache.set(key, rows);
        show(rows);
      })
      .catch(() => {});
  }

  function onInput(ta) {
    clearTimeout(timer);
    syncChips(ta);
    const tok = tokenAt(ta);
    if (!tok) {
      close();
      return;
    }
    if (active && active.ta === ta) {
      active.start = tok.start;
      active.end = tok.end;
    }
    timer = setTimeout(() => lookup(ta, tok), cache.has(tok.q.toLowerCase()) ? 0 : DEBOUNCE_MS);
  }

  document.addEventListener('input', (e) => {
    const ta = e.target;
    if (ta instanceof HTMLTextAreaElement && ta.matches(SELECTOR)) onInput(ta);
  });

  // Capture phase: Enter/Tab pick a suggestion before the composer's own
  // shortcuts (Ctrl+Enter to post, etc.) see the key.
  document.addEventListener('keydown', (e) => {
    if (!active || e.target !== active.ta || !box || box.hidden) return;
    const n = active.rows.length;
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      e.stopPropagation();
      active.index = (active.index + (e.key === 'ArrowDown' ? 1 : n - 1)) % n;
      highlight();
    } else if ((e.key === 'Enter' && !e.shiftKey && !e.ctrlKey && !e.metaKey && !e.isComposing) || e.key === 'Tab') {
      e.preventDefault();
      e.stopPropagation();
      choose(active.index);
    } else if (e.key === 'Escape') {
      e.preventDefault();
      e.stopPropagation();
      close();
    }
  }, true);

  document.addEventListener('click', (e) => {
    if (!active) return;
    const t = e.target;
    if (t instanceof Node && (box.contains(t) || t === active.ta)) return;
    close();
  });
  document.addEventListener('focusout', (e) => {
    if (active && e.target === active.ta) setTimeout(() => {
      if (active && document.activeElement !== active.ta) close();
    }, 150);
  });
  // Caret moved with arrows/clicks inside the text box.
  document.addEventListener('selectionchange', () => {
    if (!active) return;
    const tok = tokenAt(active.ta);
    if (!tok) close();
  });
  window.addEventListener('resize', () => { if (active) place(active.ta, active.start); });
  if (window.visualViewport) {
    window.visualViewport.addEventListener('resize', () => { if (active) place(active.ta, active.start); });
  }
  document.addEventListener('scroll', () => { if (active) place(active.ta, active.start); }, true);

  window.vaakMentionSuggest = { close, tokenAt, hasHandle, syncChips };
})();
