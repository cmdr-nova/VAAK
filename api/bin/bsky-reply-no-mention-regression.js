// Replies to Bluesky posts must not prefill the parent author's @handle.
// Bluesky threads replies through the record's reply ref and its apps never
// add the handle; fediverse replies (and Bridgy copies, which go out over
// ActivityPub) keep the seed. Runs the production applyReplyQuoteChrome()
// against a fake form, and checks the PHP helper admin_reply_target_is_bluesky()
// agrees with vaakIsBlueskyPostUrl() on the same URLs.
const vm = require('vm');
const assert = require('assert');
const path = require('path');
const { execFileSync } = require('child_process');

const file = process.argv[2] || path.join(__dirname, '..', 'ap-admin.php');
const source = require('./admin-shell-source.js').adminShellSource(file);

function extractFunction(src, marker) {
  const start = src.indexOf(marker);
  assert(start >= 0, 'missing ' + marker);
  let i = src.indexOf('{', start);
  let depth = 0;
  for (; i < src.length; i++) {
    if (src[i] === '{') depth++;
    else if (src[i] === '}' && --depth === 0) return src.slice(start, i + 1);
  }
  throw new Error('unterminated ' + marker);
}

function el(tag, props) {
  return Object.assign({
    tagName: tag.toUpperCase(), style: {}, dataset: {}, value: '', textContent: '',
    type: 'text', placeholder: '', readOnly: false,
    setSelectionRange() {},
    querySelector() { return null; },
  }, props || {});
}

function openReply(opts) {
  const ta = el('textarea');
  const replyTo = el('input');
  const toActor = el('input', { type: 'hidden' });
  const spoiler = el('input');
  const form = {
    querySelector(selector) { return selector === 'input[name="spoiler_text"]' ? spoiler : null; },
    insertBefore() {},
  };
  const byId = {
    'compose-content': ta,
    'compose-modal-title': el('h2'),
    'compose-submit-btn': el('button'),
  };
  const ctx = {
    form,
    document: { getElementById: (id) => byId[id] || null },
    window: { VAAK_ACTOR_KEY: 'cmdr_nova', VAAK_BOOT: {} },
    VAAK_BOOT: {},
    composeMode: '',
    actionField: el('input'), noteIdField: el('input'), draftIdField: el('input'),
    returnField: null, timelineItems: null,
    setTimeout() {},
    clearQuoteChrome() {},
    ensureComposeTargetFields: () => ({ replyTo, toActor }),
    vaakPaintComposeReplyContext() {},
    vaakUpdateComposeCharCount() {},
    bindReplyPrivacyGuard() {},
  };
  vm.createContext(ctx);
  vm.runInContext([
    extractFunction(source, '  function isOwnNoteUrl('),
    extractFunction(source, '  function vaakIsBlueskyPostUrl('),
    // Boot value s15[6] = the viewer's own Bluesky handle(s).
    extractFunction(source, '  function vaakOwnBskyHandles(').replace(/<\?=[\s\S]*?\?>/g, '["Valerie.bsky.mkultra.monster"]'),
    // The shell inlines PHP boot values; stand in a plain string.
    extractFunction(source, '  function applyReplyQuoteChrome(').replace(/<\?=[\s\S]*?\?>/g, "'home'"),
    'applyReplyQuoteChrome(' + JSON.stringify(opts) + ');',
  ].join('\n'), ctx);
  assert.strictEqual(spoiler.value, opts.cw || '');
  return ta;
}

// Inheriting a CW leaves the same separator before a lowercase first word.
for (const cw of ['', 'Discussion']) {
  const field = openReply({
    replyTo: 'https://remote.wales/users/ada/statuses/1',
    mention: 'ada@remote.wales', cw,
  });
  field.value += 'i think';
  assert.strictEqual(field.value, '@ada@remote.wales i think');
}

// Fediverse reply: author + other mentions seeded, as before.
let ta = openReply({
  replyTo: 'https://remote.example/users/ada/statuses/1',
  toActor: 'https://remote.example/users/ada',
  mention: 'ada@remote.example,bea@other.example',
});
assert.strictEqual(ta.value, '@ada@remote.example @bea@other.example ');
assert.strictEqual(ta.dataset.requiredReplyMention, '@ada@remote.example');

// Bluesky post link: nothing prefilled, no privacy-guard author.
ta = openReply({
  replyTo: 'https://bsky.app/profile/did:plc:abc123/post/3kxyz',
  mention: 'alice.bsky.social,carol.example.com',
});
assert.strictEqual(ta.value, '');
assert.strictEqual(ta.dataset.autoMention, undefined);
assert.strictEqual(ta.dataset.requiredReplyMention, undefined);

// at:// record URI: same.
ta = openReply({
  replyTo: 'at://did:plc:abc123/app.bsky.feed.post/3kxyz',
  mention: 'alice.bsky.social',
});
assert.strictEqual(ta.value, '');

// Bridgy copy of a Bluesky post goes out over ActivityPub: keep the seed.
ta = openReply({
  replyTo: 'https://bsky.brid.gy/convert/ap/at://did:plc:abc123/app.bsky.feed.post/3kxyz',
  mention: 'alice.bsky.social@bsky.brid.gy',
});
assert.strictEqual(ta.value, '@alice.bsky.social@bsky.brid.gy ');

// Local peer (to= only) still seeded.
ta = openReply({
  replyTo: 'https://mkultra.monster/users/shana_flux/notes/9',
  toActor: 'https://mkultra.monster/users/shana_flux',
});
assert.strictEqual(ta.value, '@shana_flux ');

// A local parent that tagged your own Bluesky handle: that handle is you, so
// it is not seeded back (either spelling), the parent author still is.
ta = openReply({
  replyTo: 'https://mkultra.monster/users/shana_flux/notes/10',
  toActor: 'https://mkultra.monster/users/shana_flux',
  mention: 'shana_flux,valerie.bsky.mkultra.monster,valerie.bsky.mkultra.monster@bsky.app,cmdr_nova@vaak.monster',
});
assert.strictEqual(ta.value, '@shana_flux ');

// PHP and JS agree on which targets count as Bluesky posts.
const cases = {
  'https://bsky.app/profile/alice.bsky.social/post/3kxyz': true,
  'https://bsky.app/profile/did:plc:abc123/post/3kxyz/': true,
  'https://www.bsky.app/profile/did:plc:abc123/post/3kxyz?ref=x': true,
  'at://did:plc:abc123/app.bsky.feed.post/3kxyz': true,
  'https://bsky.app/profile/alice.bsky.social': false,
  'at://did:plc:abc123/app.bsky.feed.like/3kxyz': false,
  'https://bsky.brid.gy/convert/ap/at://did:plc:abc123/app.bsky.feed.post/3kxyz': false,
  'https://remote.example/users/ada/statuses/1': false,
  'https://mkultra.monster/users/cmdr_nova/notes/1': false,
  '': false,
};
const jsCtx = {};
vm.createContext(jsCtx);
vm.runInContext(extractFunction(source, '  function vaakIsBlueskyPostUrl('), jsCtx);
const phpFn = extractFunction(source, 'function admin_reply_target_is_bluesky(');
const phpOut = execFileSync('php', ['-r', phpFn + '\n'
  + '$out = []; foreach (json_decode(stream_get_contents(STDIN), true) as $u) {'
  + ' $out[$u] = admin_reply_target_is_bluesky($u); } echo json_encode($out);'],
  { input: JSON.stringify(Object.keys(cases)) });
const php = JSON.parse(String(phpOut));
for (const [url, want] of Object.entries(cases)) {
  assert.strictEqual(jsCtx.vaakIsBlueskyPostUrl(url), want, 'js ' + url);
  assert.strictEqual(php[url], want, 'php ' + url);
}

console.log('bsky-reply-no-mention-regression: ok');
