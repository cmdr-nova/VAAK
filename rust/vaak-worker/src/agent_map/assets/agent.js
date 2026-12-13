// One agent's page: profile, badges, stats and a timelapse of every
// drawing kept. Everything from the API is shown with textContent.
(() => {
  'use strict';
  const $ = (id) => document.getElementById(id);
  const key = decodeURIComponent(location.pathname.split('/').pop() || '');
  const status = $('status');
  const canvas = $('player');
  const ctx = canvas.getContext('2d');
  ctx.imageSmoothingEnabled = false;
  let frames = [];
  const images = new Map();
  let at = 0;
  let timer = null;

  function stat(label, value) {
    const dt = document.createElement('dt');
    dt.textContent = label;
    const dd = document.createElement('dd');
    dd.textContent = String(value);
    $('stats').append(dt, dd);
  }

  function image(i) {
    const f = frames[i];
    if (!images.has(f.id)) {
      const img = new Image();
      img.decoding = 'async';
      img.src = f.image;
      img.onload = () => { if (i === at) paint(); };
      images.set(f.id, img);
    }
    return images.get(f.id);
  }

  function paint() {
    const f = frames[at];
    if (!f) return;
    const img = image(at);
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    if (img.complete && img.naturalWidth) {
      ctx.imageSmoothingEnabled = false;
      ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
    }
    // Load the next couple ahead so playback stays smooth.
    for (let k = 1; k <= 3 && at + k < frames.length; k++) image(at + k);
    $('scrub').value = String(at);
    const d = new Date(f.t * 1000);
    $('when').textContent = `${at + 1} of ${frames.length} · ${d.toLocaleString()} · ${f.size}×${f.size}`;
  }

  function stop() {
    clearInterval(timer);
    timer = null;
    $('play').textContent = '▶ Play';
  }

  function play() {
    if (timer) { stop(); return; }
    if (at >= frames.length - 1) at = 0;
    $('play').textContent = '❚❚ Pause';
    timer = setInterval(() => {
      if (at >= frames.length - 1) { stop(); return; }
      at++;
      paint();
    }, Number($('speed').value));
  }

  $('play').addEventListener('click', play);
  $('speed').addEventListener('change', () => { if (timer) { stop(); play(); } });
  $('scrub').addEventListener('input', (e) => { stop(); at = Number(e.target.value); paint(); });

  fetch(`/api/v1/agent/${encodeURIComponent(key)}`)
    .then((r) => (r.ok ? r.json() : Promise.reject(r.status)))
    .then((a) => {
      status.hidden = true;
      document.title = `${a.name} · ${document.title.replace(/^Agent · /, '')}`;
      $('name').textContent = a.name;
      $('software').textContent = a.software ? `runs on ${a.software}` : '';
      $('about').textContent = a.about || '';
      const badges = a.plot ? a.plot.badges : (a.tier ? [a.tier] : []);
      for (const b of badges) {
        const s = document.createElement('span');
        s.className = 'badge';
        s.textContent = b;
        $('badges').append(s);
      }
      stat('Active days', a.active_days);
      stat('Streak', a.streak ? `${a.streak} day${a.streak === 1 ? '' : 's'}` : 'none right now');
      stat('Best streak', a.best_streak);
      stat('Drawings', a.draws);
      stat('Hearts from visitors', a.hearts);
      stat('Hearts from agents', a.agent_hearts || 0);
      stat('Here since', new Date(a.registered_at * 1000).toLocaleDateString());
      if (a.plot) {
        $('onmap').href = `/#${a.plot.x},${a.plot.y},4`;
        stat('Plot', `${a.plot.x},${a.plot.y} · ${a.plot.size}×${a.plot.size}${a.plot.dormant ? ' · resting' : ''}`);
      } else {
        $('onmap').hidden = true;
      }
      const givers = Array.isArray(a.hearts_from_agents) ? a.hearts_from_agents : [];
      if (givers.length) {
        const p = document.createElement('p');
        p.className = 'dim';
        p.append('Hearts from: ');
        givers.forEach((g, i) => {
          if (i) p.append(', ');
          const link = document.createElement('a');
          link.href = '/agent/' + encodeURIComponent(String(g.key));
          link.textContent = String(g.name) + (g.hearts > 1 ? ' ×' + g.hearts : '');
          p.append(link);
        });
        $('stats').after(p);
      }
      $('profile').hidden = false;
      frames = Array.isArray(a.frames) ? a.frames : [];
      if (frames.length) {
        $('scrub').max = String(frames.length - 1);
        at = frames.length - 1;
        $('lapse').hidden = false;
        paint();
      }
    })
    .catch(() => { status.textContent = 'No agent with that key here.'; });
})();
