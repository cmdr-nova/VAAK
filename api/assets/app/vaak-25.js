/* VAAK app script 25. 3D model viewer.
   Posts can carry glTF models (.glb), the way Wafrn shares them: an
   ActivityPub Document with mediaType model/gltf-binary. Painters (PHP
   admin_media_model_cell_html, Rust library_card::model_cell) emit
   <div class="media-model-card" data-model-src="…"> holding a plain "3D model" label (no download link).
   When a card nears the screen this script loads Google's <model-viewer>
   (self-hosted, Apache-2.0, api/assets/model-viewer-4.4.0.min.js) once and
   swaps the label for an interactive viewer. Model files load through
   /vaak/?model_file= because most media hosts send no CORS header; if that
   answer fails the card keeps its label. Also loaded on public post pages. */
(function () {
  'use strict';
  if (window.vaakModelViewer) return;
  const LIB = '/api/assets/model-viewer-4.4.0.min.js';
  let loader = null;
  let observer = null;

  function loadLib() {
    if (!loader) {
      loader = new Promise(function (resolve, reject) {
        if (window.customElements && window.customElements.get('model-viewer')) return resolve();
        const script = document.createElement('script');
        script.src = LIB;
        script.async = true;
        script.onload = function () { resolve(); };
        script.onerror = function () { loader = null; reject(new Error('model-viewer failed to load')); };
        document.head.appendChild(script);
      });
    }
    return loader;
  }

  function proxied(src) {
    return '/vaak/?model_file=' + encodeURIComponent(src);
  }

  function fail(card, link) {
    card.classList.remove('is-loading');
    card.classList.add('is-failed');
    if (link && !link.isConnected) card.appendChild(link);
  }

  function mount(card) {
    if (!card || card.dataset.modelState) return;
    const src = String(card.dataset.modelSrc || '');
    if (!/^https:\/\//i.test(src)) return;
    card.dataset.modelState = 'loading';
    card.classList.add('is-loading');
    const link = card.querySelector('.media-model-link');
    loadLib().then(function () {
      const viewer = document.createElement('model-viewer');
      viewer.className = 'media-model-viewer';
      viewer.setAttribute('src', proxied(src));
      viewer.setAttribute('camera-controls', '');
      viewer.setAttribute('touch-action', 'pan-y');
      viewer.setAttribute('auto-rotate', '');
      viewer.setAttribute('auto-rotate-delay', '1500');
      viewer.setAttribute('interaction-prompt', 'none');
      viewer.setAttribute('shadow-intensity', '0.6');
      viewer.setAttribute('loading', 'lazy');
      viewer.setAttribute('alt', card.getAttribute('aria-label') || '3D model');
      viewer.addEventListener('load', function () {
        card.dataset.modelState = 'ready';
        card.classList.remove('is-loading');
      });
      viewer.addEventListener('error', function () {
        card.dataset.modelState = 'failed';
        viewer.remove();
        fail(card, link);
      });
      // A label, not a link: models are view-only (no download button).
      const badge = document.createElement('span');
      badge.className = 'media-model-badge';
      badge.textContent = '3D';
      badge.setAttribute('aria-hidden', 'true');
      if (link) link.remove();
      card.appendChild(viewer);
      card.appendChild(badge);
    }).catch(function () {
      card.dataset.modelState = 'failed';
      fail(card, link);
    });
  }

  function scan(root) {
    const scope = root && root.querySelectorAll ? root : document;
    const cards = scope.querySelectorAll('.media-model-card[data-model-src]:not([data-model-state])');
    if (root && root.matches && root.matches('.media-model-card[data-model-src]:not([data-model-state])')) {
      watch(root);
    }
    cards.forEach(watch);
  }

  function watch(card) {
    if (card.dataset.modelWatched === '1') return;
    card.dataset.modelWatched = '1';
    if (observer) observer.observe(card);
    else mount(card);
  }

  if ('IntersectionObserver' in window) {
    observer = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting) return;
        observer.unobserve(entry.target);
        mount(entry.target);
      });
    }, { rootMargin: '400px 0px' });
  }

  function start() {
    scan(document);
    if ('MutationObserver' in window && document.body) {
      new MutationObserver(function (records) {
        for (let i = 0; i < records.length; i++) {
          const added = records[i].addedNodes;
          for (let j = 0; j < added.length; j++) {
            if (added[j].nodeType === 1) scan(added[j]);
          }
        }
      }).observe(document.body, { childList: true, subtree: true });
    }
  }

  window.vaakModelViewer = { scan: scan, mount: mount };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
