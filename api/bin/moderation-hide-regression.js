// Blocks and mutes take the account's posts off timelines already on screen
// (api/assets/app/vaak-24.js modHide): author, booster and quoted author
// cards go at once, mention-only cards stay, a failed save brings them back,
// the server's alias list (Bluesky DID vs handle) catches the rest, and other
// tabs follow a blocked domain. Needs Playwright (headless Chromium):
//   node api/bin/moderation-hide-regression.js
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');
const assert = require('assert');
const script = fs.readFileSync(path.join(__dirname, '..', 'assets', 'app', 'vaak-24.js'));
const card = (key, author, opts = {}) => `<article class="tweet${opts.boost ? ' tweet-boost' : ''}" data-timeline-key="${key}">
 ${opts.booster ? `<div class="meta"><a data-profile-hover-actor="${opts.booster}">B</a> boosted</div>` : ''}
 <div class="tweet-hd"><img class="tweet-av" ${author.startsWith('https://bsky') ? '' : `data-profile-hover-actor="${author}"`}></div>
 <div class="tweet-body">hello <a href="?view=remote_profile&actor=${encodeURIComponent(opts.mention || '')}">@m</a>
 ${opts.quote ? `<div class="quote"><img data-profile-hover-actor="${opts.quote}"></div>` : ''}</div>
 <details class="post-action-menu"><summary>⋯</summary>
  <form method="post" action="/vaak/?view=home"><input type="hidden" name="action" value="user_block_add"><input type="hidden" name="return_actor" value="${author}"><input type="hidden" name="target" value="${author}"><button type="submit" class="blk">Block</button></form>
  <form method="post" action="/vaak/?view=home"><input type="hidden" name="action" value="mute_remote"><input type="hidden" name="return_actor" value="${author}"><input type="hidden" name="actor_id" value="${author}"><button type="submit" class="mute">Mute</button></form>
 </details></article>`;
const html = `<!doctype html><html><body><section class="main"><div id="timeline-items" data-view="home">
${card('a1', 'https://ex.social/users/alice')}
${card('a2', 'https://ex.social/@alice')}
${card('b1', 'https://other.net/users/bob', { booster: 'https://ex.social/users/alice', boost: true })}
${card('c1', 'https://other.net/users/carol', { quote: 'https://ex.social/users/alice' })}
${card('d1', 'https://other.net/users/dan', { mention: 'https://ex.social/users/alice' })}
${card('e1', 'https://bsky.app/profile/did:plc:eve')}
${card('e2', 'https://bsky.app/profile/eve.bsky.social')}
${card('f1', 'https://sub.bad.example/users/x')}
</div></section>
<script>window.VAAK_BOOT={s03:['acct1']};window.VAAK_CSRF='x';window.toasts=[];window.apAdminToast=(m,e)=>toasts.push([m,e]);</script>
<script src="/vaak-24.js"></script></body></html>`;
(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage();
  let respond = null;
  await page.route('**/*', async (route) => {
    const u = new URL(route.request().url());
    if (u.pathname === '/vaak-24.js') return route.fulfill({ body: script, contentType: 'text/javascript' });
    if (u.pathname === '/vaak/' && route.request().method() === 'POST') {
      const r = respond;
      if (r.delay) await new Promise((z) => setTimeout(z, r.delay));
      return route.fulfill(r);
    }
    return route.fulfill({ body: html, contentType: 'text/html' });
  });
  await page.goto('http://test.local/vaak/?view=home');
  const shown = () => page.$$eval('#timeline-items > article', (a) => a.filter((x) => !x.hidden && x.isConnected).map((x) => x.dataset.timelineKey).join(','));
  const press = (sel) => page.evaluate((s) => { const b = document.querySelector(s); b.form.requestSubmit(b); }, sel);
  const answer = (body, delay) => ({ status: 200, contentType: 'application/json', body: JSON.stringify(body), delay: delay || 150 });
  try {
    respond = answer({ ok: true, notice: 'User has been blocked.', hide: { refs: ['https://ex.social/users/alice'], host: '', mute: false } });
    await press('[data-timeline-key="a1"] .blk');
    assert.strictEqual(await shown(), 'd1,e1,e2,f1', 'block hides author, /@ alias, booster and quoted author at once');
    await page.waitForTimeout(400);
    assert.strictEqual(await page.$$eval('#timeline-items > article', (a) => a.length), 4, 'saved block removes the cards');

    respond = answer({ ok: true, notice: 'User has been muted.', hide: { refs: ['did:plc:eve', 'https://bsky.app/profile/did:plc:eve', 'eve.bsky.social', 'https://bsky.app/profile/eve.bsky.social'], host: '', mute: true } });
    await press('[data-timeline-key="e1"] .mute');
    assert.strictEqual(await shown(), 'd1,e2,f1', 'mute hides the DID card at once');
    await page.waitForTimeout(400);
    assert.strictEqual(await shown(), 'd1,f1', 'server aliases hide the handle card too');

    respond = answer({ ok: false, error: 'Nope' }, 300);
    await press('[data-timeline-key="f1"] .blk');
    assert.strictEqual(await shown(), 'd1', 'hidden while saving');
    await page.waitForTimeout(600);
    assert.strictEqual(await shown(), 'd1,f1', 'a failed save brings the card back');

    await page.evaluate(() => {
      const v = JSON.stringify({ hide: { refs: [], host: 'bad.example', mute: false }, at: Date.now() });
      window.dispatchEvent(new StorageEvent('storage', { key: 'vaak.modhide.v1:acct1', newValue: v }));
    });
    assert.strictEqual(await shown(), 'd1', 'another tab’s domain block hides subdomain posts');
    console.log('moderation-hide-regression: ok');
  } finally {
    await browser.close();
  }
})().catch((e) => { console.error(e); process.exit(1); });
