'use strict';
const assert = require('node:assert/strict');
const vm = require('node:vm');
const js = require('fs').readFileSync(__dirname+'/../assets/app/vaak-07.js','utf8');
const src = js.slice(js.indexOf('  function watchInlineQuotes()'),js.indexOf('  const BOOST_HYDRATE_SELECTOR'));
let now = 0, observe, resume, tick, response = [], requests = 0, replacements = 0;
const boot = {s07:[false,"",7]};
const document = {
  hidden:false,
  addEventListener(name,cb){resume=cb;},
  createElement(){return {content:{firstElementChild:{classList:{contains:n=>n==='quote-block'}}}};}
};
const ctx = {
  VAAK_BOOT:boot, document, window:{VAAK_BOOT:boot,IntersectionObserver:true,AbortController,location:{search:'?view=local'}},
  Date:{now:()=>now}, URLSearchParams, AbortController, clearTimeout(){},
  setTimeout(cb,ms){if (cb.name==='check') tick=async()=>{now+=ms; await cb();};},
  IntersectionObserver:class {
    constructor(cb){observe=cb;}
    observe(){}
    unobserve(){}
  },
  fetch:async (url,opts)=>{
    requests++;
    assert.match(url,/view=local.*viewer=7/);
    assert.equal(opts.cache,'no-store');
    const urls=JSON.parse(decodeURIComponent(opts.headers['X-Vaak-Quotes']));
    assert.ok(urls.length<=4);
    assert.equal(new Set(urls).size,urls.length);
    if (response===false) throw new Error('offline');
    return {ok:true,json:async()=>response};
  }
};
vm.runInNewContext(src+'this.enqueue=enqueueInlineQuotes;',ctx);
function link(n) {
  const a={isConnected:true,dataset:{quoteWait:'https://remote.test/notes/'+n}};
  a.closest=selector=>{
    assert.equal(selector,'.quote-block');
    return {contains:()=>false,replaceWith(){replacements++;a.isConnected=false;}};
  };
  return a;
}
function show(links) {
  ctx.enqueue({querySelectorAll:()=>links});
  observe(links.map(target=>({target,isIntersecting:true})));
}
(async()=>{
  const links=[link(1),link(1),link(2)];
  document.hidden=true;
  show(links);
  assert.equal(tick,undefined);
  document.hidden=false;
  resume();
  response=[null,null];
  await tick();
  assert.equal(replacements,0);
  response=['<div class="quote-block"></div>',null];
  await tick();
  assert.equal(replacements,2);
  response=false;
  const last=tick;
  tick=null;
  await last();
  assert.equal(tick,null);
  assert.equal(requests,3);
  assert.ok(links[2].isConnected);
  show([link(3)]);
  response=['<div class="quote-block"></div>'];
  boot.s07[2]=8;
  await tick();
  assert.equal(replacements,2);
  console.log('Inline quotes browser queue PASS');
})().catch(e=>{console.error(e);process.exitCode=1;});
