/* Neo Apparel - utilitas media: kompres gambar sisi klien + lightbox (zoom, geser, keyboard).
   Tanpa dependensi. Dimuat oleh halaman produk, ulasan, galeri admin, dan moderasi foto. */
(function (global) {
  'use strict';

  /* ---------- kompres gambar di peramban ---------- */
  function loadBitmap(file) {
    if (global.createImageBitmap) {
      return global.createImageBitmap(file, { imageOrientation: 'from-image' }).catch(function () { return viaImage(file); });
    }
    return viaImage(file);
  }
  function viaImage(file) {
    return new Promise(function (resolve, reject) {
      var url = URL.createObjectURL(file), img = new Image();
      img.onload = function () { URL.revokeObjectURL(url); resolve(img); };
      img.onerror = function () { URL.revokeObjectURL(url); reject(new Error('Gambar tidak dapat dibaca')); };
      img.src = url;
    });
  }
  /** Mengecilkan sisi terpanjang ke `max` px dan mengodekan ulang (WebP, cadangan JPEG). Mengembalikan File. */
  function compress(file, opt) {
    opt = opt || {};
    var max = opt.max || 2000, q = opt.quality || 0.86;
    if (!/^image\/(jpeg|png|webp)$/.test(file.type)) { return Promise.resolve(file); }
    return loadBitmap(file).then(function (bmp) {
      var w = bmp.width, h = bmp.height, s = Math.min(1, max / Math.max(w, h));
      if (s === 1 && file.size < 900 * 1024) { return file; }
      var c = document.createElement('canvas'); c.width = Math.round(w * s); c.height = Math.round(h * s);
      c.getContext('2d').drawImage(bmp, 0, 0, c.width, c.height);
      if (bmp.close) { bmp.close(); }
      return new Promise(function (resolve) {
        c.toBlob(function (blob) {
          if (blob && blob.size < file.size) {
            var ext = blob.type === 'image/webp' ? 'webp' : 'jpg';
            resolve(new File([blob], (file.name || 'foto').replace(/\.[^.]+$/, '') + '.' + ext, { type: blob.type }));
          } else { resolve(file); }
        }, 'image/webp', q);
      });
    }).catch(function () { return file; });
  }

  /* ---------- lightbox ---------- */
  var lb = null, items = [], idx = 0, zoomed = false, lastFocus = null, tx = null;
  function build() {
    lb = document.createElement('div');
    lb.className = 'lb'; lb.setAttribute('role', 'dialog'); lb.setAttribute('aria-modal', 'true'); lb.setAttribute('aria-label', 'Penampil foto'); lb.hidden = true;
    lb.innerHTML = '<button type="button" class="lb-close" aria-label="Tutup">×</button>' +
      '<button type="button" class="lb-nav prev" aria-label="Foto sebelumnya">‹</button>' +
      '<div class="lb-stage"><img class="lb-img" alt=""><div class="lb-spin" aria-hidden="true"></div></div>' +
      '<button type="button" class="lb-nav next" aria-label="Foto berikutnya">›</button>' +
      '<div class="lb-bar"><span class="lb-count"></span><span class="lb-cap"></span><span class="lb-hint">Klik gambar untuk memperbesar</span></div>';
    document.body.appendChild(lb);
    lb.addEventListener('click', function (e) { if (e.target === lb || e.target.classList.contains('lb-stage')) { close(); } });
    lb.querySelector('.lb-close').onclick = close;
    lb.querySelector('.prev').onclick = function () { go(-1); };
    lb.querySelector('.next').onclick = function () { go(1); };
    var img = lb.querySelector('.lb-img');
    img.addEventListener('click', function (e) { toggleZoom(e); });
    img.addEventListener('mousemove', function (e) { if (zoomed) { pan(e); } });
    img.addEventListener('load', function () { lb.classList.remove('loading'); });
    lb.addEventListener('touchstart', function (e) { tx = e.touches.length === 1 ? e.touches[0].clientX : null; }, { passive: true });
    lb.addEventListener('touchend', function (e) {
      if (tx === null || zoomed) { return; }
      var dx = e.changedTouches[0].clientX - tx; tx = null;
      if (Math.abs(dx) > 50) { go(dx < 0 ? 1 : -1); }
    });
  }
  function toggleZoom(e) {
    var img = lb.querySelector('.lb-img'); zoomed = !zoomed;
    lb.classList.toggle('zoomed', zoomed);
    if (zoomed) { pan(e); } else { img.style.transformOrigin = '50% 50%'; }
  }
  function pan(e) {
    var img = lb.querySelector('.lb-img'), r = img.getBoundingClientRect();
    var x = Math.max(0, Math.min(100, (e.clientX - r.left) / r.width * 100)), y = Math.max(0, Math.min(100, (e.clientY - r.top) / r.height * 100));
    img.style.transformOrigin = x + '% ' + y + '%';
  }
  function show() {
    var it = items[idx], img = lb.querySelector('.lb-img');
    zoomed = false; lb.classList.remove('zoomed'); img.style.transformOrigin = '50% 50%';
    lb.classList.add('loading');
    img.style.background = it.color || '#111';
    img.src = it.src; img.alt = it.alt || '';
    lb.querySelector('.lb-count').textContent = (idx + 1) + ' / ' + items.length;
    lb.querySelector('.lb-cap').textContent = it.caption || '';
    lb.classList.toggle('single', items.length < 2);
    [idx + 1, idx - 1].forEach(function (n) { if (items[n]) { (new Image()).src = items[n].src; } });
  }
  function go(d) { if (items.length < 2) { return; } idx = (idx + d + items.length) % items.length; show(); }
  function open(list, start) {
    if (!lb) { build(); }
    items = list; idx = start || 0; lastFocus = document.activeElement;
    lb.hidden = false; document.documentElement.classList.add('lb-open'); show();
    lb.querySelector('.lb-close').focus();
    document.addEventListener('keydown', onKey);
  }
  function close() {
    if (!lb || lb.hidden) { return; }
    lb.hidden = true; document.documentElement.classList.remove('lb-open');
    document.removeEventListener('keydown', onKey);
    if (lastFocus && lastFocus.focus) { lastFocus.focus(); }
  }
  function onKey(e) {
    if (e.key === 'Escape') { close(); }
    else if (e.key === 'ArrowRight') { go(1); }
    else if (e.key === 'ArrowLeft') { go(-1); }
    else if (e.key === 'Tab') { e.preventDefault(); lb.querySelector('.lb-close').focus(); }
  }
  /* Elemen dengan data-lb-group + data-lb-src membuka lightbox untuk seluruh grup. */
  document.addEventListener('click', function (e) {
    var el = e.target.closest ? e.target.closest('[data-lb-src]') : null;
    if (!el) { return; }
    var group = el.getAttribute('data-lb-group') || '';
    var nodes = [].slice.call(document.querySelectorAll('[data-lb-src]')).filter(function (n) { return (n.getAttribute('data-lb-group') || '') === group; });
    e.preventDefault();
    open(nodes.map(function (n) {
      return { src: n.getAttribute('data-lb-src'), alt: n.getAttribute('data-lb-alt') || '', caption: n.getAttribute('data-lb-caption') || '', color: n.getAttribute('data-lb-color') || '' };
    }), nodes.indexOf(el));
  });

  global.NeoMedia = { compress: compress, openLightbox: open, closeLightbox: close };
})(window);
