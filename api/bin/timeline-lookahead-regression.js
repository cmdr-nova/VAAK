'use strict';
const assert = require('node:assert/strict');
const vm = require('node:vm');
const source = n => require('fs').readFileSync(__dirname + '/../assets/app/vaak-' + n + '.js','utf8');

function lookahead() {
  const js = source('07');
  const part = (start, end) => js.slice(js.indexOf(start), js.indexOf(end, js.indexOf(start)));
  let watcher, mutations, stopped = 0;
  const connection = {};
  const ctx = {
    VAAK_BOOT:{s07:[false,'https://media.test/mkultra/cache/avatar/']},
    viewName:'home', window:{innerHeight:800, location:{origin:'https://local.test'},navigator:{connection}},
    document:{hidden:false}, URL, sc:{ioRoot:null},
    items:{isConnected:true, contains:() => true, nodeType:1, matches:()=>false, querySelectorAll:()=>[]},
    IntersectionObserver:class {
      constructor(cb) { watcher=cb; }
      unobserve() {}
      disconnect() { stopped++; }
    },
    MutationObserver:class {
      constructor(cb) { mutations=cb; }
      observe() {}
      disconnect() { stopped++; }
    }
  };
  vm.runInNewContext(part('  function canLookAhead()', '  // Scroll pages') +
    part('  let stopAvatarLookahead', '  let io = null;') +
    'bindAvatarLookahead(); this.stop = stopAvatarLookahead;',ctx);
  assert.equal(ctx.prefetchDistancePx(),2800);
  const avatar = (src='https://local.test/img') => ({src, loading:'lazy', closest:()=>null});
  const trigger = imgs => watcher(imgs.map(target=>({target,isIntersecting:true})));
  const remote = avatar('https://other.test/pic');
  const local = Array.from({length:10},()=>avatar());
  trigger([remote,...local]);
  assert.equal(remote.loading,'lazy');
  assert.equal(local.filter(i=>i.loading==='eager').length,8);
  const cached = avatar('https://media.test/mkultra/cache/avatar/a.webp');
  const outside = avatar('https://media.test/mkultra/media/photo.webp');
  trigger([cached, outside]);
  assert.equal(cached.loading,'eager');
  assert.equal(outside.loading,'lazy');
  const deferred = avatar();
  ctx.document.hidden=true;
  trigger([deferred]);
  ctx.document.hidden=false;
  connection.saveData=true;
  assert.equal(ctx.prefetchDistancePx(),2000);
  trigger([deferred]);
  connection.saveData=false;
  ctx.viewName='remote_profile';
  assert.equal(ctx.prefetchDistancePx(),2000);
  trigger([deferred]);
  assert.equal(deferred.loading,'lazy');
  assert.equal(typeof mutations,'function');
  ctx.stop();
  assert.equal(stopped,2);
}

async function repairs() {
  const actor='https://social.test/users/a', fallback='/default', url='https://local.test/a';
  const images=[], timers=[];
  let now=0, requests=0, scans=0, notify;
  const avatars = {[actor]:url};
  const ctx={
    window:{VAAK_CSRF:'scope'}, VAAK_BOOT:{s20:[fallback]}, Date:{now:()=>now},
    FormData:class { set(){} append(){} },
    document:{body:{},addEventListener(){},querySelectorAll:()=>{scans++;return images;}},
    setTimeout(fn) { return timers.push(fn); },
    MutationObserver:class { constructor(fn){notify=fn;} observe(){} },
    fetch:async()=>{requests++;return {ok:true,json:async()=>({avatars})};}
  };
  vm.runInNewContext(source('20'),ctx);
  function append(id=actor) {
    const img={nodeType:1,matches:()=>true,src:fallback,dataset:{profileHoverActor:id},getAttribute(){return this.src;}};
    images.push(img);
    notify([{addedNodes:[img]}]);
    return img;
  }
  const first=append();
  for(let i=0;i<39;i++) {
    avatars[actor+i]=url+i;
    append(actor+i);
  }
  scans=0;
  await timers.shift()();
  assert.equal(scans,1);
  assert.equal(images[39].src,url+'38');
  assert.equal(first.src,url);
  assert.equal(append().src,url);
  assert.equal(requests,1);
  assert.equal(timers.length,0);
  now=91000;
  assert.equal(append().src,fallback);
  await timers.shift()();
  assert.equal(append().src,url);
  ctx.window.VAAK_CSRF='next';
  assert.equal(append().src,fallback);
  await timers.shift()();
  for(let i=0;i<256;i++) append(actor+'/other/'+i);
  assert.equal(append().src,fallback);
}
lookahead();
repairs().then(()=>console.log('timeline lookahead and avatar reuse PASS')).catch(e=>{console.error(e);process.exitCode=1;});
