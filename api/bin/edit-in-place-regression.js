// Edit on a post opens the shared composer in place on every page, and the
// saved text is swapped into the cards already on screen. Two pieces guard
// that: soft-nav must leave composer links (Edit / Reply / Quote on an open
// post) alone, and the compose follow-up must patch instead of reloading.
const vm = require('vm');
const assert = require('assert');
const path = require('path');

const file = process.argv[2] || path.join(__dirname, '..', 'ap-admin.php');
const source = require('./admin-shell-source.js').adminShellSource(file);

function extractFunction(name) {
  const start = source.indexOf('  function ' + name + '(');
  assert(start > 0, 'missing function ' + name);
  let i = source.indexOf('{', start);
  let depth = 0;
  for (; i < source.length; i++) {
    if (source[i] === '{') depth++;
    else if (source[i] === '}' && --depth === 0) return source.slice(start, i + 1);
  }
  throw new Error('unterminated function ' + name);
}

const checks = [];
function check(ok, label) {
  assert(ok, label);
  checks.push(label);
}

const ctx = {
  URL,
  window: { location: { href: 'https://mkultra.monster/vaak/?view=status&object=x', origin: 'https://mkultra.monster' } },
};
vm.createContext(ctx);
vm.runInContext(extractFunction('statusViewFromAnchor') + '\nthis.statusViewFromAnchor = statusViewFromAnchor;', ctx);
const link = (href) => ({
  href: new URL(href, ctx.window.location.href).href,
  target: '',
  hasAttribute: () => false,
});
const note = encodeURIComponent('https://mkultra.monster/users/val/notes/a1');
check(ctx.statusViewFromAnchor(link('/vaak/?view=status&object=' + note + '&from=home')) === 'status',
  'a plain open-post link still soft-navs');
check(ctx.statusViewFromAnchor(link('/vaak/?view=status&object=' + note + '&from=home&compose=1&edit_note=' + note)) === '',
  'Edit on an open post is left to the composer');
check(ctx.statusViewFromAnchor(link('/vaak/?view=status&object=' + note + '&compose=1&reply_to=' + note)) === '',
  'Reply on an open post is left to the composer');

const begin = source.indexOf('/* vaak-compose-followup:start */');
const end = source.indexOf('/* vaak-compose-followup:end */', begin);
assert(begin > 0 && end > begin, 'compose follow-up markers');
const fctx = { window: {}, document: { querySelectorAll: () => [] } };
vm.createContext(fctx);
vm.runInContext(source.slice(begin, end), fctx);
const decide = fctx.window.vaakDecideComposeFollowup;
const n = 'https://mkultra.monster/users/val/notes/a1';
check(decide({ mode: 'edit_status', noteId: n, statusPage: false, poller: true, preservingRefresh: true }) === 'patch-edit',
  'an edit on Home patches the card in place');
check(decide({ mode: 'edit_status', noteId: n, statusPage: false, poller: false }) === 'patch-edit',
  'an edit on a profile patches the card in place');
check(decide({ mode: 'edit_status', noteId: n, statusPage: true }) === 'hydrate-edit',
  'an edit on an open post keeps the thread repaint');
check(typeof fctx.window.vaakPatchEditedPost === 'function', 'the patch helper is exported');

const clickAt = source.indexOf("ev.target.closest('.js-edit-post')");
assert(clickAt > 0, 'edit click handler');
const clickBody = source.slice(clickAt, source.indexOf('});', clickAt));
check(clickBody.indexOf('openEditComposer(btn)') !== -1
  && clickBody.indexOf('openEditComposer(btn)') < clickBody.indexOf('window.location.assign'),
  'Edit opens the composer in place before any full-page fallback');

console.log(JSON.stringify({ file, passed: true, checks }, null, 2));
