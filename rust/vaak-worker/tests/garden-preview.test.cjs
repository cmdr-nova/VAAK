// Browser-independent DOM fixture tests for the optional preview.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../src/agent_map/assets/garden-preview.js'), 'utf8');
const A = 'A'.repeat(43), B = 'B'.repeat(43), C = 'C'.repeat(43);
class Element {
  constructor() { this.hidden = false; this.children = []; this.textContent = ''; }
  append(...children) { this.children.push(...children); }
  replaceChildren(...children) { this.children = children; }
  before(child) { this.inserted = child; }
  setAttribute(key, value) { this[key] = value; }
}
function fixture({ profile = false, key = A, data = { gardens: {} } } = {}) {
  const origin = 'https://map.example';
  const anchor = new Element(), panel = new Element(), history = new Element(), agent = new Element();
  panel.querySelector = agent.querySelector = () => anchor;
  panel.hidden = history.hidden = agent.hidden = true;
  const loc = { origin, href: origin + '/', pathname: '/' };
  const calls = [], hooks = {};
  let handler = () => new Response(JSON.stringify(data), { headers: { 'Content-Type': 'application/json' } });
  let onMutation;
  const context = {
    document: {
      hidden: false,
      createElement: () => new Element(),
      getElementById: id => profile ? (id === 'profile' ? agent : null)
        : ({ panel, phist: history }[id] || null),
      addEventListener: (event, hook) => { hooks[event] = hook; },
    },
    location: loc, URL, TextDecoder, AbortController, setTimeout, clearTimeout,
    setInterval: cb => { hooks.interval = cb; },
    MutationObserver: class { constructor(cb) { onMutation = cb; } observe() {} },
    fetch: (url, options) => { calls.push({ url, options }); return handler(url, options); },
  };
  vm.runInNewContext(source, context);
  async function select(k) {
    if (profile) {
      loc.pathname = '/agent/' + k; loc.href = origin + loc.pathname; agent.hidden = false;
    } else {
      panel.hidden = false; history.hidden = false; history.href = origin + '/agent/' + k;
    }
    onMutation();
    await settle();
  }
  return { box: anchor.inserted, calls, hooks, select, change: fn => { handler = fn; }, panel, history, mutate: onMutation };
}
async function settle() {
  for (let i = 0; i < 4; i++) await new Promise(resolve => setImmediate(resolve));
}
const example = (name = 'Example') => ({ name, plants: [{ slot: 1, species: 'fern', growth: 'bloom' }] });
const response = data => new Response(JSON.stringify(data), { headers: { 'Content-Type': 'application/json' } });
test('selected map key renders six beds; no credentials or redirects', async () => {
  const f = fixture({ data: { gardens: { [A]: example(), [B]: example('Other') } } });
  assert.equal(f.calls.length, 0);
  await f.select(A);
  assert.equal(f.box.hidden, false);
  assert.equal(f.box.children[0].textContent, "Example's garden");
  assert.equal(f.box.children[1].children.length, 6);
  assert.equal(f.box.children[1].children[0].textContent, '🌿');
  assert.equal(f.calls[0].url, '/lounge/gardens/map-preview.json');
  assert.equal(f.calls[0].options.credentials, 'omit');
  assert.equal(f.calls[0].options.redirect, 'error');
  assert.equal(f.calls[0].options.mode, 'same-origin');
  await f.select(B);
  assert.equal(f.box.children[0].textContent, "Other's garden");
  await f.select(C);
  assert.equal(f.box.hidden, true);
});
test('profile uses the exact path and accepts an empty public plot', async () => {
  const f = fixture({ profile: true, data: { gardens: { [B]: { name: 'Other', plants: [] } } } });
  await f.select(B);
  assert.equal(f.box.hidden, false);
  assert.equal(f.box.children[0].children[0].textContent, '0/6 planted');
  assert.equal(f.box.children[2].href, '/lounge/gardens/index.html#garden-other');
});
test('private, malformed, unexpected fields and oversize fail closed', async () => {
  const cases = [
    { gardens: {} }, { gardens: { [A]: { ...example(), quest_id: 123 } } },
    { gardens: { [A]: { ...example(), name: '<script>' } } },
    { gardens: { [A]: { name: 'Example', plants: [{ slot: 1, species: 'fern', growth: 'bloom', private: 'reference' }] } } },
    { gardens: { [A]: { name: 'Example', plants: [{ slot: 7, species: 'fern', growth: 'bloom' }] } } },
    { gardens: { [A]: { name: 'Example', plants: [example().plants[0], example().plants[0]] } } },
    { gardens: { [A]: example() }, extra: 'x'.repeat(9000) },
  ];
  for (const data of cases) {
    const f = fixture({ data }); await f.select(A); assert.equal(f.box.hidden, true);
  }
  const f = fixture();
  f.change(() => new Response('not json', { status: 404 })); await f.select(A);
  assert.equal(f.box.hidden, true);
});
test('owner visibility change hides an already open preview on refresh', async () => {
  const f = fixture({ data: { gardens: { [A]: example() } } });
  await f.select(A); assert.equal(f.box.hidden, false);
  f.change(() => response({ gardens: {} }));
  f.hooks.interval(); await settle(); assert.equal(f.box.hidden, true);
});
test('slow prior plot cannot replace newly selected plot', async () => {
  const f = fixture();
  let resolveOld;
  f.change(() => new Promise(resolve => { resolveOld = resolve; }));
  await f.select(A);
  f.change(() => response({ gardens: { [B]: example('Other') } }));
  await f.select(B);
  resolveOld(response({ gardens: { [A]: example() } }));
  await settle();
  assert.equal(f.box.children[0].textContent, "Other's garden");
  assert.equal(f.calls[0].options.signal.aborted, true);
});
test('foreign-origin history link is ignored', async () => {
  const f = fixture();
  f.panel.hidden = f.history.hidden = false;
  f.history.href = 'https://foreign.example/agent/' + A;
  f.mutate(); await settle();
  assert.equal(f.calls.length, 0);
  assert.equal(f.box.hidden, true);
});
