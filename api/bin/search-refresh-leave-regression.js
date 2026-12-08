// Leaving Search while "Look up remote" is still fetching must not drag the
// person back to Search, and an overflow menu open during a soft-nav must not
// stay painted on <body>. Seen 2026-12-08: a remote profile opened from Search
// jumped back to Search a few seconds later (the slow remote lookup finished,
// found its results list detached, and fell back to softNavTo('search')), and
// the profile's open ⋯ panel stayed on screen until a full reload.
const fs = require('fs');
const vm = require('vm');
const path = require('path');

const app = path.join(__dirname, '..', 'assets', 'app');
const checks = [];
function check(ok, label) {
  if (!ok) {
    console.error(JSON.stringify({ passed: false, failed: label, checks }, null, 2));
    process.exit(1);
  }
  checks.push(label);
}
function slice(source, startMark, endMark) {
  const start = source.indexOf(startMark);
  check(start >= 0, 'found ' + startMark.trim().slice(0, 60));
  const end = source.indexOf(endMark, start);
  check(end > start, 'found end of ' + startMark.trim().slice(0, 60));
  return source.slice(start, end + endMark.length);
}

// --- Search "Look up remote" refresh -------------------------------------
const s10 = fs.readFileSync(path.join(app, 'vaak-10.js'), 'utf8');
const refreshJs = 'let searchRefreshSeq = 0;\n'
  + slice(s10, '  async function refreshSearchResults(form, q, resolve) {', '\n  }\n')
  + '\nthis.refreshSearchResults = refreshSearchResults;';

function el(extra) {
  const attrs = {};
  return Object.assign({
    isConnected: true,
    classList: { add() {}, remove() {} },
    setAttribute(k, v) { attrs[k] = v; },
    removeAttribute(k) { delete attrs[k]; },
    replaceWith() {},
  }, extra || {});
}

async function run(leaveBeforeAnswer, answer) {
  let navigatedTo = null;
  let replaced = false;
  const results = el({ replaceWith() { replaced = true; } });
  const tabs = el();
  const main = el({ querySelector: (sel) => (sel === '[data-search-results]' ? results : sel === '.search-tabs' ? tabs : null) });
  const form = el({ closest: () => main, querySelector: () => null });
  let live = main;
  const ctx = {
    URLSearchParams,
    document: {
      querySelector: (sel) => (sel === 'section.main' ? live : null),
      createElement: () => ({ set innerHTML(v) {}, querySelector: () => el() }),
    },
    history: { replaceState() {} },
    window: {
      vaakSoftNavTo: (view) => { navigatedTo = view; },
      vaakBootSearch() {},
    },
    fetch: async () => {
      if (leaveBeforeAnswer) {
        // The person opened a profile while the lookup was running.
        results.isConnected = false;
        main.isConnected = false;
        live = el();
      }
      return answer();
    },
  };
  vm.runInNewContext(refreshJs, ctx);
  await ctx.refreshSearchResults(form, '@alice@ex.social', true);
  return { navigatedTo, replaced };
}

const okAnswer = () => ({
  ok: true, status: 200,
  headers: { get: (k) => (k === 'X-VAAK-View' ? 'search' : null) },
  text: async () => '<div data-search-results></div><div class="search-tabs"></div>',
});
const failAnswer = () => { throw new Error('network'); };

(async () => {
  let r = await run(true, okAnswer);
  check(r.navigatedTo === null && !r.replaced, 'a lookup that finishes after leaving Search is dropped');
  r = await run(true, failAnswer);
  check(r.navigatedTo === null, 'a lookup that fails after leaving Search does not soft-nav back to Search');
  r = await run(false, okAnswer);
  check(r.navigatedTo === null && r.replaced, 'a lookup that finishes on Search still swaps the results in place');
  r = await run(false, failAnswer);
  check(r.navigatedTo === 'search', 'a failed lookup while still on Search keeps the soft-nav fallback');

  // --- Portaled overflow panels ------------------------------------------
  const s03 = fs.readFileSync(path.join(app, 'vaak-03.js'), 'utf8');
  const menuJs = slice(s03, '  function vaakPostMenuBodyFor(menu) {', '\n  }\n')
    + slice(s03, '  function vaakRestorePostActionMenuBody(menu) {', '\n  }\n')
    + slice(s03, '  function vaakClosePostActionMenus(except) {', 'window.vaakClosePostActionMenus = function () { vaakClosePostActionMenus(); };');
  check(/vaakClosePostActionMenus\(\)/.test(fs.readFileSync(path.join(app, 'vaak-09.js'), 'utf8')),
    'soft-nav closes open overflow menus before swapping the column');

  // Detached <details>: the panel lives on <body>, its menu left with the old column.
  const bodyKids = [];
  const panel = {
    parentNode: null, parentElement: null,
    _cls: new Set(['post-action-menu__body', 'is-portaled']),
    classList: { remove(c) { panel._cls.delete(c); }, add(c) { panel._cls.add(c); } },
    style: {},
    getAttribute: (k) => (k === 'data-menu-id' ? 'pam-1' : null),
  };
  const docBody = {
    removeChild(n) { bodyKids.splice(bodyKids.indexOf(n), 1); n.parentNode = null; },
  };
  panel.parentNode = docBody;
  bodyKids.push(panel);
  const ctx = {
    HTMLElement: function () {},
    document: {
      querySelectorAll: (sel) => {
        if (sel === '.post-action-menu[open]') return [];
        if (sel === '.post-action-menu__body.is-portaled') return bodyKids.filter((n) => n._cls.has('is-portaled'));
        return [];
      },
      querySelector: () => null,
    },
    window: {},
  };
  vm.runInNewContext(menuJs, ctx);
  ctx.window.vaakClosePostActionMenus();
  check(bodyKids.length === 0, 'an orphaned portaled panel is removed when menus close');

  console.log(JSON.stringify({ passed: true, checks }, null, 2));
})().catch((e) => { console.error(e); process.exit(1); });
