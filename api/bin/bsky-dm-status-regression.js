// Exercise the live DM status handler after a background DID check completes.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(__dirname + '/../assets/app/vaak-02.js', 'utf8');
const handler = source.slice(source.indexOf('function showPeerStatus('), source.indexOf('function refreshList('));
const draft = { value: 'unsent draft' };
const accept = { form: {} };
const fields = [draft, {}];
let notice;
let readOnly = false;
let reply = { querySelectorAll: () => fields, before: el => { notice = el; } };
const context = {
  alive: true, bskyConvo: 'test', closeReactPop() {},
  workspace: {
    classList: { add(value) { readOnly = value === 'dm-read-only'; } },
    querySelector(selector) {
      if (selector === 'form.dm-reply-form') return reply;
      if (selector.includes('accept')) return accept;
      if (selector === '[data-dm-readonly]') return notice;
    },
  },
  document: { createElement: () => ({dataset: {}, setAttribute() {}}) },
};
vm.runInNewContext(handler, context);
context.showPeerStatus('');
assert.equal(readOnly, false);
context.showPeerStatus('Account suspended');
assert.ok(readOnly && reply.hidden && fields.every(el => el.disabled) && accept.form.hidden);
assert.equal(draft.value, 'unsent draft');
assert.match(notice.textContent, /Account suspended.*read-only/);
reply = null; // The server also renders a notice without a composer.
context.showPeerStatus('Account deleted');
assert.match(notice.textContent, /Account deleted/);
context.alive = false;
context.showPeerStatus('Account deactivated');
assert.match(notice.textContent, /Account deleted/);
console.log('Bluesky DM status updates PASS');
