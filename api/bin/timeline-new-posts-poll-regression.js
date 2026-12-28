// Lifecycle of the Home / Local / Federated "N new posts" poller.
// Extracts the production boot script from ap-admin.php and drives it with a
// fake clock. Background tabs are modeled two ways: timers frozen (Safari /
// Chrome discard the callback), and a request left in flight because its
// abort timer was frozen too. Returning must show the indicator without
// inserting those posts until the button is clicked.
const fs = require('fs');
const vm = require('vm');
const assert = require('assert');

const file = process.argv[2] || require('path').join(__dirname, '..', 'ap-admin.php');
const source = require('./admin-shell-source.js').adminShellSource(file);
const start = source.indexOf('(function () {\n  /** Replace a timeline card in place');
const end = source.indexOf('\n})();\n</script>', start);
assert(start > 0 && end > start, 'timeline boot script markers');
let js = source.slice(start, end + '\n})();'.length);
js = js.replace(/<\?=[\s\S]*?\?>/g, 'false');

function createEl(tag) {
  const el = {
    tagName: String(tag || 'div').toUpperCase(),
    id: '',
    hidden: false,
    textContent: '',
    style: {},
    dataset: {},
    children: [],
    parentElement: null,
    isConnected: true,
    _html: '',
    _on: {},
  };
  el.classList = {
    add(...names) { names.forEach((n) => n && el.classList._set.add(n)); },
    remove(...names) { names.forEach((n) => el.classList._set.delete(n)); },
    toggle(name, force) {
      const has = el.classList._set.has(name);
      const next = force === undefined ? !has : !!force;
      if (next) el.classList._set.add(name); else el.classList._set.delete(name);
      return next;
    },
    contains(name) { return el.classList._set.has(name); },
    _set: new Set(),
  };
  el.getAttribute = (key) => {
    if (key === 'id') return el.id || null;
    if (key === 'class') return [...el.classList._set].join(' ') || null;
    return Object.prototype.hasOwnProperty.call(el._attr || {}, key) ? el._attr[key] : null;
  };
  el._attr = {};
  el.setAttribute = (key, value) => {
    el._attr[key] = String(value);
    if (key === 'id') el.id = String(value);
    if (key === 'class') {
      el.classList._set = new Set(String(value).split(/\s+/).filter(Boolean));
    }
    if (key.startsWith('data-')) {
      const camel = key.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase());
      el.dataset[camel] = String(value);
    }
  };
  el.hasAttribute = (key) => el.getAttribute(key) != null;
  const matchOne = (node, sel) => {
    if (!node || !sel) return false;
    if (sel.includes('>')) {
      const bits = sel.split('>').map((s) => s.trim());
      if (bits.length === 2) {
        return matchOne(node, bits[1]) && node.parentElement && matchOne(node.parentElement, bits[0]);
      }
    }
    let rest = sel;
    const attrs = [];
    rest = rest.replace(/\[([^\]]+)\]/g, (_, body) => { attrs.push(body); return ''; });
    const classes = [];
    rest = rest.replace(/\.([A-Za-z0-9_-]+)/g, (_, c) => { classes.push(c); return ''; });
    let id = '';
    rest = rest.replace(/#([A-Za-z0-9_-]+)/g, (_, i) => { id = i; return ''; });
    const tagName = rest.trim().toLowerCase();
    if (tagName && node.tagName.toLowerCase() !== tagName) return false;
    if (id && node.id !== id) return false;
    if (classes.some((c) => !node.classList.contains(c))) return false;
    for (const attr of attrs) {
      const found = attr.match(/^([^*\s~|^$=]+)(\*=|=)?(.*)$/);
      if (!found) return false;
      const have = node.getAttribute(found[1]);
      if (have == null) return false;
      const value = (found[3] || '').replace(/^["']|["']$/g, '');
      if (found[2] === '*=' && !String(have).includes(value)) return false;
      if (found[2] === '=' && String(have) !== value) return false;
    }
    return true;
  };
  const match = (node, sel) => String(sel).split(',').some((part) => matchOne(node, part.trim()));
  el.querySelectorAll = (sel) => {
    const out = [];
    const walk = (node) => {
      (node.children || []).forEach((child) => {
        if (match(child, sel)) out.push(child);
        walk(child);
      });
    };
    walk(el);
    return out;
  };
  el.querySelector = (sel) => el.querySelectorAll(sel)[0] || null;
  el.appendChild = (child) => {
    if (child.parentElement) child.remove();
    child.parentElement = el;
    el.children.push(child);
    return child;
  };
  el.insertBefore = (child, before) => {
    if (child.nodeType === 11) {
      while (child.firstChild) el.insertBefore(child.firstChild, before);
      return child;
    }
    if (child.parentElement) child.remove();
    child.parentElement = el;
    const at = before ? el.children.indexOf(before) : -1;
    if (at < 0) el.children.push(child);
    else el.children.splice(at, 0, child);
    return child;
  };
  el.remove = () => {
    const parent = el.parentElement;
    if (!parent) return;
    parent.children = parent.children.filter((child) => child !== el);
    el.parentElement = null;
  };
  Object.defineProperty(el, 'firstChild', { get() { return el.children[0] || null; } });
  const serialize = (node) => {
    const attrs = Object.entries(node._attr || {}).map(([key, value]) => ' ' + key + '="' + value + '"').join('');
    const inner = (node.children || []).map(serialize).join('');
    return '<' + node.tagName.toLowerCase() + attrs + '>' + inner + '</' + node.tagName.toLowerCase() + '>';
  };
  Object.defineProperty(el, 'innerHTML', {
    get() { return el.children.length ? el.children.map(serialize).join('') : el._html; },
    set(html) {
      el._html = String(html || '');
      el.children = parseHTML(el._html);
      el.children.forEach((child) => { child.parentElement = el; });
    },
  });
  el.insertAdjacentHTML = (where, html) => {
    const parsed = parseHTML(html);
    parsed.forEach((child) => { child.parentElement = el; });
    if (where === 'afterbegin') el.children = parsed.concat(el.children);
    else el.children = el.children.concat(parsed);
  };
  el.getBoundingClientRect = () => ({ top: 900, bottom: 980, left: 0, right: 640, width: 640, height: 80 });
  el.addEventListener = (type, fn) => {
    el._on[type] = el._on[type] || [];
    el._on[type].push(fn);
  };
  el.click = () => (el._on.click || []).forEach((fn) => fn({}));
  return el;
}

let backlogParses = 0;
function parseHTML(html) {
  if (String(html).includes('data-note-id="idle-0"')) backlogParses++;
  const out = [];
  const re = /<([a-z0-9]+)([^>]*)>([\s\S]*?)<\/\1>/gi;
  let match;
  const text = String(html || '');
  while ((match = re.exec(text))) {
    const node = createEl(match[1]);
    const attrRe = /([^\s=]+)(?:\s*=\s*"([^"]*)")?/g;
    let attr;
    while ((attr = attrRe.exec(match[2] || ''))) {
      if (attr[1].startsWith('/')) continue;
      node.setAttribute(attr[1], attr[2] == null ? '' : attr[2]);
    }
    if (match[3] && match[3].includes('<')) node.innerHTML = match[3];
    out.push(node);
  }
  return out;
}

function boot(view) {
  const feed = createEl('div');
  feed.classList.add('feed');
  const items = createEl('div');
  items.id = 'timeline-items';
  items.dataset.view = view;
  items.dataset.offset = '0';
  items.dataset.limit = '15';
  items.dataset.hasMore = '1';
  items.dataset.newest = '1000';
  const sentinel = createEl('div');
  sentinel.id = 'timeline-sentinel';
  const status = createEl('div');
  status.id = 'timeline-status';
  const newBtn = createEl('button');
  newBtn.id = 'feed-new-btn';
  newBtn.hidden = true;
  newBtn.textContent = 'New posts';
  const topBtn = createEl('button');
  topBtn.id = 'feed-top-btn';
  const body = createEl('body');
  feed.appendChild(items);
  feed.appendChild(sentinel);
  feed.appendChild(status);
  body.appendChild(feed);
  body.appendChild(newBtn);
  body.appendChild(topBtn);

  let hidden = false;
  const docListeners = new Map();
  const winListeners = new Map();
  const listen = (map) => (type, fn) => {
    const list = map.get(type) || [];
    list.push(fn);
    map.set(type, list);
  };
  const emit = (map, type, event) => {
    for (const fn of map.get(type) || []) fn(event || {});
  };
  const doc = {
    body,
    documentElement: createEl('html'),
    readyState: 'complete',
    title: 'VAAK · Home',
    addEventListener: listen(docListeners),
    emit: (type, event) => emit(docListeners, type, event),
    createElement: (tag) => createEl(tag),
    createDocumentFragment: () => Object.assign(createEl('fragment'), {nodeType:11}),
    getElementById: (id) => body.querySelector('#' + id),
    querySelector: (sel) => body.querySelector(sel),
    querySelectorAll: (sel) => body.querySelectorAll(sel),
  };
  Object.defineProperty(doc, 'hidden', {
    get() { return hidden; },
    set(value) { hidden = !!value; },
  });
  Object.defineProperty(doc, 'visibilityState', {
    get() { return hidden ? 'hidden' : 'visible'; },
  });
  doc.documentElement.scrollTop = 0;
  doc.documentElement.scrollHeight = 2000;

  let now = 1700000000000;
  let serial = 0;
  const timers = new Map();
  const calls = [];
  function later(fn, ms, interval) {
    const id = ++serial;
    timers.set(id, { fn, at: now + Math.max(0, Number(ms) || 0), interval: !!interval, every: Number(ms) || 0 });
    return id;
  }
  const setTimeout = (fn, ms) => later(fn, ms, false);
  const setInterval = (fn, ms) => later(fn, ms, true);
  const clearTimeout = (id) => { timers.delete(id); };
  const clearInterval = clearTimeout;
  const win = {
    location: { href: 'https://example.test/vaak/?view=' + view, search: '?view=' + view, pathname: '/vaak/' },
    history: { pushState() {}, replaceState() {} },
    scrollY: 0,
    scrollTo() {},
    innerWidth: 1200,
    innerHeight: 800,
    getComputedStyle() { return { overflowY: 'visible' }; },
    requestAnimationFrame(fn) { return setTimeout(fn, 1000000); },
    addEventListener: listen(winListeners),
    emit: (type, event) => emit(winListeners, type, event),
    setTimeout,
    clearTimeout,
    setInterval,
    clearInterval,
    __vaakNavigationPending: false,
  };
  class FakeDate extends Date {
    constructor(...args) {
      if (args.length === 0) super(now);
      else super(...args);
    }
    static now() { return now; }
  }
  function defer() {
    let resolve;
    let reject;
    const promise = new Promise((ok, bad) => { resolve = ok; reject = bad; });
    return { promise, resolve, reject };
  }
  const fetch = (url, opts) => {
    const pending = defer();
    const call = { url: String(url), opts: opts || {}, pending };
    calls.push(call);
    const signal = opts && opts.signal;
    if (signal) {
      const abort = () => pending.reject(Object.assign(new Error('aborted'), { name: 'AbortError' }));
      if (signal.aborted) abort();
      else signal.addEventListener('abort', abort);
    }
    return pending.promise;
  };
  function IntersectionObserver() {}
  IntersectionObserver.prototype.observe = function observe() {};
  IntersectionObserver.prototype.disconnect = function disconnect() {};
  const ctx = vm.createContext({
    window: win,
    document: doc,
    fetch,
    history: win.history,
    AbortController,
    IntersectionObserver,
    FakeDate,
    Date: FakeDate,
    Promise,
    Number,
    String,
    Object,
    Array,
    Math,
    JSON,
    parseInt,
    encodeURIComponent,
    decodeURIComponent,
    setTimeout,
    clearTimeout,
    setInterval,
    clearInterval,
    URL,
    URLSearchParams,
    Infinity,
    NaN,
    Error,
    console,
  });
  // Keep Math.random stable so catch-up jitter is exactly 200ms.
  ctx.Math.random = () => 0;
  vm.runInContext(js, ctx);
  const flush = async () => { for (let n = 0; n < 40; n += 1) await Promise.resolve(); };
  async function advance(ms) {
    const till = now + ms;
    while (true) {
      let next = null;
      for (const entry of timers) {
        if (entry[1].at <= till && (!next || entry[1].at < next[1].at)) next = entry;
      }
      if (!next) break;
      now = next[1].at;
      const timer = next[1];
      timers.delete(next[0]);
      if (timer.interval) timers.set(next[0], { ...timer, at: now + timer.every });
      timer.fn();
      await flush();
    }
    now = till;
    await flush();
  }
  function elapse(ms) { now += ms; }
  function dropTimers() { timers.clear(); }
  function newer() { return calls.filter((call) => call.url.includes('newer=1')); }
  function response(noteId, newest, extra) {
    extra = extra || {};
    let body = Object.prototype.hasOwnProperty.call(extra, 'body') ? extra.body : null;
    if (body == null) {
      body = noteId
        ? '<article class="tweet" data-note-id="' + noteId + '"' + (extra.sort ? ' data-sort="' + extra.sort + '"' : '') + '></article>'
        : ' ';
    }
    return {
      ok: true,
      status: 200,
      headers: { get(name) { return String(name).toLowerCase() === 'x-newest' ? String(newest) : null; } },
      text: async () => body,
    };
  }
  win.vaakRenderInboxTitle = () => {
    const n = Math.max(0, parseInt(win.__vaakPendingPostCount, 10) || 0);
    doc.title = (n > 0 ? '(' + n + ') ' : '') + 'VAAK';
  };
  return { win, doc, items, newBtn: () => doc.getElementById('feed-new-btn'), calls, newer, response, advance, elapse, dropTimers, flush };
}

const result = [];
function check(ok, label) {
  assert(ok, label);
  result.push(label);
}

(async () => {
  const page = boot('home');
  await page.advance(5000);
  check(page.newer().length === 1 && page.newer()[0].url.includes('since=1000') && page.newer()[0].url.includes('view=home'), 'first visible check uses the painted cursor');
  page.newer()[0].pending.resolve(page.response('', 1000));
  await page.flush();
  check(page.items.children.length === 0 && page.newBtn().hidden, 'empty check leaves the feed and hides the indicator');

  // Timers keep running, tab hidden: one gentle check at 90s, not the 45s visible rate.
  page.doc.hidden = true;
  page.doc.emit('visibilitychange');
  const beforeHidden = page.newer().length;
  await page.advance(89999);
  check(page.newer().length === beforeHidden, 'hidden tab does not poll on the visible 45s cadence');
  await page.advance(1);
  check(page.newer().length === beforeHidden + 1, 'hidden tab polls once at the 90s background cadence');
  check(page.newer().at(-1).url.includes('since=1000'), 'background check keeps the same cursor');
  page.newer().at(-1).pending.resolve(page.response('note-hidden', 1500));
  await page.flush();
  check(page.newBtn().hidden === false && page.newBtn().textContent === '1 new post', 'background check arms the new-posts indicator');
  check(page.items.children.length === 0, 'background check does not insert posts into the feed');
  check(page.doc.title === '(1) VAAK', 'pending posts prefix the tab title');

  // Return inside the duplicate window must not stampede another request.
  page.doc.hidden = false;
  page.doc.emit('visibilitychange');
  page.win.emit('focus');
  const afterBackground = page.newer().length;
  await page.advance(2000);
  check(page.newer().length === afterBackground, 'returning just after a finished check does not refetch');

  page.newBtn().click();
  check(page.items.querySelector('article.tweet') && page.items.querySelector('article.tweet').getAttribute('data-note-id') === 'note-hidden', 'clicking the indicator inserts the waiting posts');
  check(page.newBtn().hidden === true && page.doc.title === 'VAAK', 'inserting clears the indicator and the title count');

  // Frozen tab: background timer never fires. Coming back must poll on its own.
  page.doc.hidden = true;
  page.doc.emit('visibilitychange');
  page.dropTimers();
  page.elapse(5 * 60 * 1000);
  page.doc.hidden = false;
  page.doc.emit('visibilitychange');
  page.win.emit('focus');
  page.win.emit('online');
  const beforeWake = page.newer().length;
  await page.advance(199);
  check(page.newer().length === beforeWake, 'return check waits out the anti-stampede jitter');
  await page.advance(1);
  await page.flush();
  check(page.newer().length === beforeWake + 1, 'frozen background tab checks as soon as it is visible again');
  check(page.newer().at(-1).url.includes('view=home') && page.newer().at(-1).url.includes('since=1500'), 'return check continues from the cursor, it does not jump to now');
  page.newer().at(-1).pending.resolve(page.response('note-wake', 1800));
  await page.flush();
  check(page.newBtn().textContent === '1 new post' && page.items.querySelector('[data-note-id="note-wake"]') == null, 'return check shows the indicator and still does not insert');

  // Request frozen in flight: its abort timer never runs, so the old catch-up
  // saw pollBusy and did nothing. Returning must abort that stale flight and
  // check again, without inserting.
  page.doc.hidden = true;
  page.doc.emit('visibilitychange');
  page.dropTimers();
  page.elapse(10000);
  page.doc.hidden = false;
  page.doc.emit('visibilitychange');
  await page.advance(200);
  await page.flush();
  const frozen = page.newer().at(-1);
  check(frozen.opts.signal && !frozen.opts.signal.aborted, 'a return check is in flight before the tab freezes');
  page.dropTimers();
  page.elapse(60000);
  page.doc.hidden = true;
  page.doc.emit('visibilitychange');
  page.dropTimers();
  page.doc.hidden = false;
  page.doc.emit('visibilitychange');
  await page.advance(200);
  await page.flush();
  check(frozen.opts.signal.aborted, 'the frozen request is aborted');
  const replacement = page.newer().at(-1);
  check(replacement !== frozen && replacement.url.includes('since='), 'return replaces the frozen check and keeps the cursor');
  check(page.items.querySelector('[data-note-id="note-wake"]') == null, 'aborting the stale poll does not insert anything');
  replacement.pending.resolve(page.response('', 1800));
  await page.flush();

  // pagehide suspends the timer. A tab switch that does not restore via
  // bfcache still has to poll when the same document becomes visible.
  const beforeHide = page.newer().length;
  page.win.emit('pagehide');
  page.elapse(120000);
  await page.advance(5000);
  check(page.newer().length === beforeHide, 'pagehide stops the owned poll timer');
  page.doc.hidden = false;
  page.doc.emit('visibilitychange');
  await page.advance(200);
  await page.flush();
  check(page.newer().length === beforeHide + 1, 'becoming visible after pagehide resumes the poller');
  page.newer().at(-1).pending.resolve(page.response('', 1800));
  await page.flush();

  // Network reconnect after a failed check.
  const failed = page.newer().length;
  page.doc.hidden = true;
  page.doc.emit('visibilitychange');
  page.dropTimers();
  page.elapse(10000);
  page.doc.hidden = false;
  page.doc.emit('visibilitychange');
  await page.advance(200);
  const reconnect = page.newer().at(-1);
  check(page.newer().length === failed + 1, 'a visible return started a check before the failure');
  reconnect.pending.reject(Object.assign(new Error('offline'), { name: 'TypeError' }));
  await page.flush();
  const afterFail = page.newer().length;
  page.win.emit('online');
  await page.advance(200);
  await page.flush();
  check(page.newer().length === afterFail + 1, 'coming back online retries a failed new-posts check');
  page.newer().at(-1).pending.resolve(page.response('', 1800));
  await page.flush();

  async function expectView(view, allowed) {
    page.items.dataset.view = view;
    page.items.dataset.newest = '1000';
    page.win.vaakBootTimeline(view);
    page.doc.hidden = true;
    page.doc.emit('visibilitychange');
    page.dropTimers();
    page.elapse(10000);
    page.doc.hidden = false;
    page.doc.emit('visibilitychange');
    const before = page.newer().length;
    await page.advance(200);
    await page.flush();
    const added = page.newer().slice(before);
    if (allowed) {
      check(added.length === 1 && added[0].url.includes('view=' + view) && added[0].url.includes('since=1000'), view + ' timeline polls on return');
      added[0].pending.resolve(page.response('', 1000));
      await page.flush();
    } else {
      check(added.length === 0, view + ' does not use the home/local/federated head poller');
    }
  }
  await expectView('local', true);
  await expectView('feed', true);
  await expectView('bluesky', false);
  await expectView('mentions', false);
  await expectView('outbox', false);

  check(!source.includes("view === 'lists'") || !source.slice(source.indexOf('function timelineHeadPollView'), source.indexOf('function pollTimelineAutomatically')).includes("'lists'"), 'list pages are not given this head poller');

  // Response → counter. The cursor moves only after the body is a real card,
  // and an X-Newest past those cards cannot skip a post the bar never showed.
  const held = boot('home');
  await held.advance(5000);
  held.win.scrollY = 480;
  held.newer()[0].pending.resolve(held.response('post-a', 99999, { sort: 1100 }));
  await held.flush();
  check(held.items.children.length === 0, 'a returned card is held instead of inserted');
  check(held.newBtn().hidden === false && held.newBtn().textContent === '1 new post' && held.newBtn().classList.contains('show'), 'the bar counts the held card');
  check(held.newBtn().classList.contains('is-pinned'), 'the bar becomes the floating pill while scrolled down');
  const heldSpacer = () => held.doc.getElementById('feed-new-spacer');
  check(heldSpacer() && heldSpacer().style.height === '80px', 'pinning leaves a spacer the height of the bar so cards do not jump');
  // A short composer puts the in-flow bar under the top bar well before
  // 120px. It used to vanish there and come back pinned at 120px.
  held.win.scrollY = 80;
  heldSpacer().getBoundingClientRect = () => ({ top: 820, bottom: 860, left: 0, right: 640, width: 640, height: 40 });
  held.win.emit('scroll', {});
  check(held.newBtn().classList.contains('is-pinned') && !held.newBtn().hidden, 'the pill stays pinned while the in-flow spot is scrolled out of view');
  heldSpacer().getBoundingClientRect = () => ({ top: 900, bottom: 980, left: 0, right: 640, width: 640, height: 80 });
  held.win.emit('scroll', {});
  check(!held.newBtn().classList.contains('is-pinned') && !held.newBtn().hidden && !heldSpacer(), 'the bar drops back into the feed once its spot is on screen');
  held.win.scrollY = 480;
  held.win.emit('scroll', {});
  check(held.newBtn().classList.contains('is-pinned') && heldSpacer(), 'scrolling down pins it again');
  check(held.items.dataset.newest === '1100', 'data-sort caps an X-Newest that is ahead of the card');

  // The boot timer is armed at t=0 and the first check is at 5s, so the
  // next eligible visible check is the timer that lands at 90s.
  await held.advance(85000);
  check(held.newer().at(-1).url.includes('since=1100'), 'the next poll starts at the card that was actually shown to the counter');
  held.newer().at(-1).pending.resolve(held.response('', 50000, {
    body: '<article class="tweet" data-note-id="post-a" data-sort="1100"></article><article class="tweet" data-note-id="post-b" data-sort="1200"></article>',
  }));
  await held.flush();
  check(held.newBtn().textContent === '2 new posts', 'a later poll adds to the count and drops the duplicate');
  check(held.items.dataset.newest === '1200', 'duplicate cards still advance the cursor to their data-sort ceiling');

  await held.advance(45000);
  held.newer().at(-1).pending.resolve(held.response('', 80000, { body: '<div class="nope">not a post</div>' }));
  await held.flush();
  check(held.items.dataset.newest === '1200' && held.newBtn().textContent === '2 new posts', 'a body with no timeline card does not move the cursor or the count');

  await held.advance(45000);
  held.newer().at(-1).pending.resolve(held.response('', 70000));
  await held.flush();
  check(held.items.dataset.newest === '1200', 'an empty body does not move the cursor');

  await held.advance(45000);
  held.newer().at(-1).pending.resolve(held.response('', 99999, {
    body: '<div class="notif-status-embed"><article class="tweet" data-note-id="wrapped" data-sort="1300"></article></div>',
  }));
  await held.flush();
  check(held.newBtn().textContent === '3 new posts' && held.items.dataset.newest === '1300', 'a wrapped card counts and its data-sort caps X-Newest');

  const timelineNode = held.items;
  held.newBtn().remove();
  await held.advance(45000);
  held.newer().at(-1).pending.resolve(held.response('post-c', 1400, { sort: 1400 }));
  await held.flush();
  check(held.newBtn() && held.newBtn().textContent === '4 new posts', 'a missing new-posts button is recreated by the poll');
  held.newBtn().click();
  const inserted = held.items.querySelectorAll('article.tweet').map((el) => el.getAttribute('data-note-id'));
  check(held.items === timelineNode && inserted.join(',') === 'post-c,wrapped,post-b,post-a', 'click inserts the held cards at the top of the same timeline');
  check(held.newBtn().hidden === true && held.items.querySelectorAll('[data-note-id="post-a"]').length === 1, 'click clears the indicator and does not duplicate a card');

  const backlog = boot('home');
  for (let i = 0; i < 60; i++) {
    await backlog.advance(i === 0 ? 5000 : (i === 1 ? 85000 : 45000));
    backlog.newer().at(-1).pending.resolve(backlog.response('idle-' + i, 2000+i, {sort:2000+i}));
    await backlog.flush();
  }
  check(backlogParses === 1, '60 polls parse the first held card only once');
  check(backlog.newBtn().textContent === '60 new posts', 'long idle backlog keeps every post');
  backlog.newBtn().click();
  check(backlogParses === 2 && backlog.items.children.length === 60, 'revealing the full backlog parses it once');
  check(backlog.items.firstChild.getAttribute('data-note-id') === 'idle-59', 'fragment insertion keeps newest first');

  const drift = boot('home');
  await drift.advance(5000);
  drift.newer()[0].pending.resolve(drift.response('', 1000));
  await drift.flush();
  drift.items.dataset.view = 'local';
  drift.doc.hidden = true;
  drift.doc.emit('visibilitychange');
  drift.dropTimers();
  drift.elapse(10000);
  drift.doc.hidden = false;
  drift.doc.emit('visibilitychange');
  await drift.advance(200);
  await drift.flush();
  const drifted = drift.newer().slice(1);
  check(drifted.length === 1 && drifted[0].url.includes('view=local') && drifted[0].url.includes('since=1000'), 'Local is polled from the live timeline view when the boot closure still says home');

  // The latest local post is already painted (PHP note URI). The poll returns
  // the Rust card for that same post (Mastodon id + URI). It must not arm the
  // bar or insert a second copy, and the cursor still moves to that card.
  const dup = boot('local');
  dup.items.innerHTML = '<article class="tweet" data-note-id="https://mkultra.monster/users/valerie/notes/local-1" data-status-id="555"></article>';
  await dup.advance(5000);
  check(dup.newer()[0].url.includes('view=local') && dup.newer()[0].url.includes('since=1000'), 'local poll still starts from the painted cursor');
  dup.newer()[0].pending.resolve(dup.response('', 99999, {
    body: '<article class="tweet" data-timeline-key="555" data-status-id="555" data-note-id="https://mkultra.monster/users/valerie/notes/local-1/" data-sort="1600"></article>',
  }));
  await dup.flush();
  check(dup.newBtn().hidden === true, 'a polled copy of the visible local post does not arm the bar');
  check(dup.items.querySelectorAll('article.tweet').length === 1, 'clicking is unnecessary because the visible post was not queued');
  check(dup.items.dataset.newest === '1600', 'the cursor advances to the newest rendered post even when it was already shown');

  const rustPainted = boot('local');
  rustPainted.items.innerHTML = '<article class="tweet" data-timeline-key="555" data-sort="1600"></article>';
  await rustPainted.advance(5000);
  rustPainted.newer()[0].pending.resolve(rustPainted.response('', 99999, {
    body: '<article class="tweet" data-note-id="https://mkultra.monster/users/valerie/notes/local-1" data-status-id="555" data-sort="1600"></article>',
  }));
  await rustPainted.flush();
  check(rustPainted.newBtn().hidden === true && rustPainted.items.querySelectorAll('article.tweet').length === 1, 'a PHP poll of a Rust-painted card is the same post');

  const boost = boot('local');
  boost.items.innerHTML = '<article class="tweet" data-timeline-key="555" data-note-id="https://mkultra.monster/users/valerie/notes/local-1" data-status-id="555"></article>';
  await boost.advance(5000);
  boost.newer()[0].pending.resolve(boost.response('', 1800, {
    body: '<article class="tweet tweet-boost" data-timeline-key="boost:999" data-status-id="999" data-announce-id="42" data-sort="1700"></article>',
  }));
  await boost.flush();
  check(boost.newBtn().textContent === '1 new post' && boost.items.querySelectorAll('article.tweet').length === 1, 'a new boost of a visible post still counts');
  boost.newBtn().click();
  check(boost.items.querySelector('[data-timeline-key="boost:999"]') && boost.items.querySelectorAll('article.tweet').length === 2, 'the boost is inserted beside the original, not instead of it');

  const sameBoost = boot('local');
  sameBoost.items.innerHTML = '<article class="tweet tweet-boost" data-timeline-key="boost:42" data-announce-id="42" data-sort="1700"></article>';
  await sameBoost.advance(5000);
  sameBoost.newer()[0].pending.resolve(sameBoost.response('', 1800, {
    body: '<article class="tweet tweet-boost" data-timeline-key="boost:999" data-status-id="999" data-announce-id="42" data-sort="1700"></article>',
  }));
  await sameBoost.flush();
  check(sameBoost.newBtn().hidden === true && sameBoost.items.querySelectorAll('article.tweet').length === 1, 'the same boost painted with a different status id is not counted again');

  await dup.advance(85000);
  check(dup.newer().at(-1).url.includes('since=1600'), 'the next poll starts at the post that was already on screen');
  dup.newer().at(-1).pending.resolve(dup.response('', 2000, {
    body: '<article class="tweet" data-timeline-key="556" data-status-id="556" data-note-id="https://mkultra.monster/users/someone/notes/fresh" data-sort="1800"></article>',
  }));
  await dup.flush();
  check(dup.newBtn().textContent === '1 new post', 'a genuinely new post still arms the bar');
  dup.newBtn().click();
  check(dup.items.querySelector('[data-status-id="556"]') && dup.items.querySelectorAll('[data-status-id="555"]').length === 1, 'the new post is prepended and the visible post stays single');
  check(dup.newBtn().hidden === true && dup.items.dataset.newest === '1800', 'inserting the new post clears the bar and moves the cursor');

  const own = boot('local');
  await own.advance(5000);
  own.newer()[0].pending.resolve(own.response('', 1000));
  await own.flush();
  const ownInsert = own.win.novaRefreshTimelinePreservingPosition({ freshPost: true, published: '2026-10-05T01:57:08.000Z' });
  await own.flush();
  const ownCall = own.newer().at(-1);
  check(ownCall.url.includes('fresh_post=1') && ownCall.url.includes('view=local'), 'an own post asks the timeline for that post without reloading');
  ownCall.pending.resolve(own.response('', 1791165428, {
    body: '<article class="tweet tweet-own" data-timeline-key="777" data-status-id="777" data-note-id="https://mkultra.monster/users/valerie/notes/new" data-sort="1791165428"></article>',
  }));
  await ownInsert;
  check(own.items.querySelector('[data-note-id="https://mkultra.monster/users/valerie/notes/new"]'), 'the own post is inserted immediately');
  check(own.newBtn().hidden === true, 'the immediate insert does not leave the new-posts bar up');
  check(own.items.dataset.newest === '1791165428', 'the cursor moves to the inserted own post');
  const ownAgain = own.win.novaPollTimeline();
  await own.flush();
  own.newer().at(-1).pending.resolve(own.response('', 1791165428, {
    body: '<article class="tweet" data-note-id="https://mkultra.monster/users/valerie/notes/new/" data-status-id="777" data-sort="1791165428"></article>',
  }));
  await ownAgain;
  await own.flush();
  check(own.newBtn().hidden === true && own.items.querySelectorAll('[data-status-id="777"]').length === 1, 'the following poll does not duplicate the own post');

  // Home paints the author's own post from its own row, not from a head poll.
  const ownHome = boot('home');
  await ownHome.advance(5000);
  ownHome.newer()[0].pending.resolve(ownHome.response('', 1000));
  await ownHome.flush();
  const ownNote = 'https://mkultra.monster/users/valerie/notes/instant';
  const homeInsert = ownHome.win.novaInsertOwnPost(ownNote);
  await ownHome.flush();
  const ownFetch = ownHome.calls.at(-1);
  check(ownFetch.url.includes('own_post=' + encodeURIComponent(ownNote)) && !ownFetch.url.includes('newer=1'), 'an own Home post is fetched alone, not through a head poll');
  ownFetch.pending.resolve(ownHome.response('', 0, {
    body: '<article class="tweet tweet-own" data-timeline-key="888" data-status-id="888" data-note-id="' + ownNote + '" data-sort="1791165500"></article>',
  }));
  check(await homeInsert === true, 'the own-post insert reports success');
  check(ownHome.items.children[0] && ownHome.items.children[0].getAttribute('data-note-id') === ownNote, 'the own post lands at the top of Home right away');
  check(ownHome.newBtn().hidden === true, 'the own post does not raise the new-posts bar');
  check(ownHome.items.dataset.newest === '1000', 'the poll cursor stays put so posts that came in meanwhile are not skipped');
  const homeNext = ownHome.win.novaPollTimeline();
  await ownHome.flush();
  check(ownHome.newer().at(-1).url.includes('since=1000'), 'the next head poll still starts from the old cursor');
  ownHome.newer().at(-1).pending.resolve(ownHome.response('', 1791167301, {
    body: '<article class="tweet" data-timeline-key="888" data-status-id="888" data-note-id="' + ownNote + '/" data-sort="1791167301"></article>'
      + '<article class="tweet" data-status-id="889" data-note-id="https://mkultra.monster/users/friend/notes/x" data-sort="1791165400"></article>',
  }));
  await homeNext;
  await ownHome.flush();
  check(ownHome.items.querySelectorAll('[data-status-id="888"]').length === 1, 'the poll copy of the own post (ranked or not) is not painted again');
  check(ownHome.newBtn().textContent === '1 new post', 'only the other new post is counted on the bar');

  // A stream or poll that saw the post first parked it behind the bar.
  const ownPend = boot('home');
  await ownPend.advance(5000);
  ownPend.newer()[0].pending.resolve(ownPend.response('', 1100, {
    body: '<article class="tweet" data-status-id="901" data-note-id="https://mkultra.monster/users/valerie/notes/parked" data-sort="1100"></article>'
      + '<article class="tweet" data-status-id="902" data-note-id="https://mkultra.monster/users/friend/notes/y" data-sort="1090"></article>',
  }));
  await ownPend.flush();
  check(ownPend.newBtn().textContent === '2 new posts', 'setup: the own post is waiting behind the bar');
  const pendInsert = ownPend.win.novaInsertOwnPost('https://mkultra.monster/users/valerie/notes/parked');
  await ownPend.flush();
  ownPend.calls.at(-1).pending.resolve(ownPend.response('', 0, {
    body: '<article class="tweet" data-status-id="901" data-note-id="https://mkultra.monster/users/valerie/notes/parked" data-sort="1100"></article>',
  }));
  await pendInsert;
  check(ownPend.items.querySelectorAll('[data-status-id="901"]').length === 1, 'the parked own post is shown');
  check(ownPend.newBtn().textContent === '1 new post', 'the bar drops the own post and keeps the other one');
  ownPend.newBtn().click();
  check(ownPend.items.querySelectorAll('[data-status-id="901"]').length === 1 && ownPend.items.querySelectorAll('[data-status-id="902"]').length === 1, 'tapping the bar afterwards does not paint the own post twice');

  // A reply to your own post comes back as a thread card that carries the parent.
  const selfReply = boot('home');
  selfReply.items.innerHTML = '<article class="tweet" data-status-id="950" data-note-id="https://mkultra.monster/users/valerie/notes/root" data-sort="1000"></article>'
    + '<article class="tweet" data-status-id="940" data-note-id="https://mkultra.monster/users/friend/notes/z" data-sort="990"></article>';
  await selfReply.advance(5000);
  selfReply.newer()[0].pending.resolve(selfReply.response('', 1000));
  await selfReply.flush();
  const threadCard = '<article class="tweet tweet-thread">'
    + '<div class="tweet-thread-seg tweet-thread-seg--ancestor" data-note-id="https://mkultra.monster/users/valerie/notes/root"></div>'
    + '<div class="tweet-thread-rail"></div>'
    + '<div class="tweet-thread-seg tweet-thread-seg--tip" data-note-id="https://mkultra.monster/users/valerie/notes/reply"></div></article>';
  const replyInsert = selfReply.win.novaInsertOwnPost('https://mkultra.monster/users/valerie/notes/reply');
  await selfReply.flush();
  selfReply.calls.at(-1).pending.resolve(selfReply.response('', 0, { body: threadCard }));
  check(await replyInsert === true, 'a self-reply insert reports success');
  const top = selfReply.items.children[0];
  check(top && top.classList.contains('tweet-thread'), 'the self-reply lands at the top as its thread card');
  check(!selfReply.items.querySelector('[data-status-id="950"]') && selfReply.items.querySelectorAll('[data-status-id="940"]').length === 1, 'the standalone parent card is replaced, other posts stay');
  check(selfReply.newBtn().hidden === true, 'the self-reply does not raise the new-posts bar');
  const replyPoll = selfReply.win.novaPollTimeline();
  await selfReply.flush();
  selfReply.newer().at(-1).pending.resolve(selfReply.response('', 1791167301, { body: threadCard }));
  await replyPoll;
  await selfReply.flush();
  check(selfReply.newBtn().hidden === true && selfReply.items.children.filter((c) => c.classList.contains('tweet-thread')).length === 1, 'the poll copy of the thread card is not painted again');

  // No card (not this account's post, a reply to someone else, a DM): the caller falls back.
  const ownMiss = boot('home');
  await ownMiss.advance(5000);
  ownMiss.newer()[0].pending.resolve(ownMiss.response('', 1000));
  await ownMiss.flush();
  const missInsert = ownMiss.win.novaInsertOwnPost('https://mkultra.monster/users/valerie/notes/gone');
  await ownMiss.flush();
  ownMiss.calls.at(-1).pending.resolve({ ok: true, status: 204, headers: { get() { return null; } }, text: async () => '' });
  check(await missInsert === false && ownMiss.items.children.length === 0, 'a 204 inserts nothing and reports failure');
  const ownLocal = boot('local');
  check(await ownLocal.win.novaInsertOwnPost(ownNote) === false && !ownLocal.calls.some((c) => c.url.includes('own_post=')), 'Local and Federated keep the head refresh');

  // Parking the column for Notifications must stop the head poll and keep the
  // pill. Coming back re-arms that same poll and still waits for a tap.
  const parked = boot('home');
  await parked.advance(5000);
  parked.newer()[0].pending.resolve(parked.response('parked-post', 1100, { sort: 1100 }));
  await parked.flush();
  check(parked.newBtn().textContent === '1 new post' && parked.newBtn().hidden === false, 'park setup shows the new-posts pill');
  const parkedItems = parked.items;
  const pollsBeforePark = parked.newer().length;
  const heldSnap = parked.win.vaakPauseTimelineForPark();
  await parked.advance(120000);
  check(parked.newer().length === pollsBeforePark, 'a parked timeline does not poll or open a stream');
  check(parked.newBtn().textContent === '1 new post' && parked.items === parkedItems && parked.items.children.length === 0, 'parking keeps the pill and does not insert or rebuild the timeline');
  check(heldSnap && heldSnap.pendingCount === 1 && String(heldSnap.pendingHtml).includes('parked-post'), 'pause keeps a copy of the posts the pill is holding');
  // A later timeline boot clears the shared closure. The parked Home pill
  // has to come back from the copy, not from whatever that boot left behind.
  const homeFeed = parked.items.parentElement;
  const homeBtn = parked.newBtn();
  const homeTop = parked.doc.getElementById('feed-top-btn');
  homeFeed.remove();
  homeBtn.remove();
  if (homeTop) homeTop.remove();
  const localFeed = parked.doc.createElement('div');
  localFeed.classList.add('feed');
  const localItems = parked.doc.createElement('div');
  localItems.id = 'timeline-items';
  localItems.dataset.view = 'local';
  localItems.dataset.offset = '0';
  localItems.dataset.limit = '15';
  localItems.dataset.hasMore = '0';
  localItems.dataset.newest = '50';
  const localSentinel = parked.doc.createElement('div');
  localSentinel.id = 'timeline-sentinel';
  const localStatus = parked.doc.createElement('div');
  localStatus.id = 'timeline-status';
  localFeed.appendChild(localItems);
  localFeed.appendChild(localSentinel);
  localFeed.appendChild(localStatus);
  parked.doc.body.appendChild(localFeed);
  check(parked.win.vaakBootTimeline('local') === true, 'opening another timeline boots a fresh column');
  parked.win.vaakPauseTimelineForPark();
  localFeed.remove();
  parked.doc.body.appendChild(homeFeed);
  parked.doc.body.appendChild(homeBtn);
  if (homeTop) parked.doc.body.appendChild(homeTop);
  const resumed = parked.win.vaakResumeParkedTimeline(heldSnap);
  check(resumed === true, 'resume reattaches the same timeline');
  check(parked.newBtn().textContent === '1 new post' && parked.newBtn().hidden === false && parked.items.children.length === 0, 'resume restores the held posts after another timeline boot');
  await parked.advance(45000);
  check(parked.newer().length === pollsBeforePark + 1, 'resume re-arms the existing poll instead of fetching immediately');
  parked.newer().at(-1).pending.resolve(parked.response('', 1200, {
    body: '<article class="tweet" data-note-id="parked-post" data-sort="1100"></article>' +
      '<article class="tweet" data-note-id="parked-next" data-sort="1200"></article>',
  }));
  await parked.flush();
  check(parked.newBtn().textContent === '2 new posts', 'restored pending keys suppress a duplicate after the parked timeline resumes');
  check(parked.items === parkedItems && parked.items.children.length === 0, 'resuming still waits for a tap before inserting');

  // Headers arrived before sleep. The body ignores abort, and browser
  // timers never fired. Focus alone must unlock the old tab without reload.
  const stuck = boot('home');
  let deliverLate;
  const body = new Promise(resolve => { deliverLate = resolve; });
  const stalled = stuck.win.vaakSwapTimelineView('local', true);
  const old = stuck.calls.find(call => call.url.includes('offset=0'));
  old.pending.resolve({ ...stuck.response('', 0), text: () => body });
  await stuck.flush();
  stuck.dropTimers();
  stuck.elapse(60000);
  stuck.win.emit('focus');
  await stuck.flush();
  check(old.opts.signal.aborted && !stuck.win.__vaakNavigationPending, 'wake releases a stalled timeline switch');
  check(await stalled === false && stuck.items.dataset.view === 'home', 'timed out switch keeps the current feed');
  const retry = stuck.win.vaakSwapTimelineView('feed', true);
  const next = stuck.calls.at(-1);
  check(next.url.includes('view=feed'), 'next tab is usable without reloading');
  next.pending.resolve(stuck.response('retry', 2020));
  await stuck.flush();
  check(await retry === true, 'retry succeeds');
  deliverLate('late response');
  await stuck.flush();
  check(stuck.items.dataset.view === 'feed', 'abandoned body cannot overwrite the new tab');

  const hung = boot('home');
  await hung.advance(5000);
  hung.newer()[0].pending.resolve({ ...hung.response('', 0), text: () => new Promise(() => {}) });
  await hung.flush();
  hung.dropTimers();
  hung.elapse(60000);
  hung.doc.emit('visibilitychange');
  hung.win.emit('focus');
  await hung.advance(200);
  await hung.flush();
  check(hung.newer().length === 2, 'a stuck poll body is replaced once after wake');

  const idle = boot('local');
  idle.doc.emit('resume');
  idle.dropTimers();
  idle.elapse(90000);
  idle.doc.emit('resume');
  idle.win.emit('resume');
  await idle.advance(200);
  check(idle.newer().length === 1, 'a lost catch-up timer is replaced once on document resume');

  // The screen slept for an hour with the same tab visible and focused.
  const away = boot('home');
  await away.advance(5000);
  away.newer()[0].pending.resolve({ ...away.response('', 0), text: () => new Promise(() => {}) });
  await away.flush();
  away.dropTimers();
  away.elapse(3600000);
  for (const type of ['pointermove','pointerdown','wheel','keydown']) away.win.emit(type, {});
  await away.flush();
  await away.advance(300);
  check(away.newer()[0].opts.signal.aborted, 'input alone aborts an hour-old stalled body');
  check(away.newer().length === 2, 'an input burst produces exactly one recovery poll');
  away.newer()[1].pending.resolve(away.response('after-idle', 1300, {sort:1300}));
  await away.flush();
  check(away.newBtn().textContent === '1 new post', 'the same tab works again without a refresh');
  await away.advance(45000);
  check(away.newer().length === 3, 'first input restores the regular timer');
  const stillLive = boot('home');
  await stillLive.advance(5000);
  stillLive.newer()[0].pending.resolve(stillLive.response('', 0));
  await stillLive.flush();
  await stillLive.advance(85000);
  stillLive.win.emit('keydown', {});
  await stillLive.advance(300);
  check(!stillLive.newer().at(-1).opts.signal.aborted && stillLive.newer().length === 2, 'first input preserves a fresh in-flight poll');

  const paging = boot('feed');
  const firstPage = paging.win.vaakRestoreTimelinePosition({ offset: 15 });
  const stalledPage = paging.calls.find(c => c.url.includes('offset=0'));
  await paging.advance(20100);
  check(stalledPage.opts.signal.aborted, 'stalled pagination has a deadline');
  await firstPage;
  const retryPage = paging.win.vaakRestoreTimelinePosition({ offset: 15 });
  const pages = paging.calls.filter(c => c.url.includes('offset=0'));
  check(pages.length === 2, 'pagination timeout preserves the cursor and allows a retry');
  pages[1].pending.resolve(paging.response('', 0));
  await paging.flush();
  await retryPage;

  // Tapping Home while Home is open refreshes page one from the ranked index,
  // which can be older than the live head poll. The posts behind the button
  // must survive that refresh instead of being thrown away.
  const refresh = boot('home');
  await refresh.advance(5000);
  refresh.newer()[0].pending.resolve(refresh.response('fresh-1', 2000, { sort: 2000 }));
  await refresh.flush();
  check(refresh.newBtn().textContent === '1 new post', 'refresh scenario starts with one post behind the button');
  const swapping = refresh.win.vaakSwapTimelineView('home', true);
  await refresh.flush();
  const pageCall = refresh.calls.find((call) => call.url.includes('offset=0') && !call.url.includes('newer=1'));
  check(!!pageCall, 'tapping Home on Home fetches page one again');
  pageCall.pending.resolve(refresh.response('', 0, {
    body: '<article class="tweet" data-note-id="stale-1" data-sort="900"></article>',
  }));
  await refresh.flush();
  check(await swapping === true, 'the refresh swap finishes');
  const ids = refresh.items.querySelectorAll('article.tweet').map((el) => el.getAttribute('data-note-id'));
  check(ids[0] === 'fresh-1' && ids.includes('stale-1'), 'the waiting post is on top of the refreshed list');
  check(refresh.newBtn().hidden === true && refresh.doc.title === 'VAAK', 'the refresh clears the indicator');
  check(refresh.items.dataset.newest === '2000', 'a stale page head does not move the poll cursor back');
  const followUp = refresh.newer().at(-1);
  check(refresh.newer().length === 2 && followUp.url.includes('since=2000'), 'the refresh checks the live head once more');
  followUp.pending.resolve(refresh.response('fresh-2', 2100, { sort: 2100 }));
  await refresh.flush();
  const after = refresh.items.querySelectorAll('article.tweet').map((el) => el.getAttribute('data-note-id'));
  check(after[0] === 'fresh-2' && after.length === 3 && refresh.newBtn().hidden === true, 'posts found by that check go straight in, not behind the button');

  const refreshAgain = boot('home');
  await refreshAgain.advance(5000);
  refreshAgain.newer()[0].pending.resolve(refreshAgain.response('same-1', 2000, { sort: 2000 }));
  await refreshAgain.flush();
  const swapAgain = refreshAgain.win.vaakSwapTimelineView('home', true);
  await refreshAgain.flush();
  refreshAgain.calls.find((call) => call.url.includes('offset=0') && !call.url.includes('newer=1')).pending.resolve(refreshAgain.response('', 0, {
    body: '<article class="tweet" data-note-id="same-1" data-sort="2000"></article><article class="tweet" data-note-id="older" data-sort="900"></article>',
  }));
  await refreshAgain.flush();
  await swapAgain;
  check(refreshAgain.items.querySelectorAll('article.tweet').length === 2, 'a waiting post the fresh page already has is not painted twice');

  // Desktop scroll mode must come from CSS, not the feed's height at boot.
  // A short first page picked window mode and the pinned pill's tap never
  // scrolled the feed back to the new posts.
  const scrollFn = js.slice(js.indexOf('function feedIsScrollContainer'), js.indexOf('function scrollApi'));
  check(scrollFn.length > 0 && !/scrollHeight|clientHeight/.test(scrollFn), 'feed scroll mode does not depend on the first page height');
  check(!/\bNEAR_TOP_PX\b/.test(js), 'scroll handler does not read an undefined constant');
  // Soft-nav swaps section.main, so the boot-time .feed is detached when Home
  // comes back. The observer rebind must re-read the live .feed first.
  const rebind = js.slice(js.indexOf('function bindInfiniteScrollObserver'), js.indexOf('bindInfiniteScrollObserver();'));
  const syncRoot = js.slice(js.indexOf('function syncScrollRoot'), js.indexOf('let io = null;'));
  check(/syncScrollRoot\(\)/.test(rebind) && /closest\('\.feed'\)/.test(syncRoot) && /root = liveFeed/.test(syncRoot), 'timeline rebind follows the live .feed after soft-nav');

  console.log(JSON.stringify({ file, checks: result.length, passed: true, labels: result }, null, 2));
})().catch((error) => {
  console.error(error && error.stack ? error.stack : error);
  process.exitCode = 1;
});
