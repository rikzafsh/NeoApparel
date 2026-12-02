<?php
require_once 'db.php';
require_once 'functions.php';
require_once 'image_lib.php';
$u = need_role($pdo, ['seller', 'manager', 'admin']);
$uid = (int)$u['id'];
const MEDIA_MAX_PER_PRODUCT = 12;

function mm_own(PDO $pdo, int $pid, int $uid): bool
{
    if (has_any(['admin', 'manager'])) { $s = $pdo->prepare('SELECT 1 FROM products WHERE id = ?'); $s->execute([$pid]); return (bool)$s->fetchColumn(); }
    $s = $pdo->prepare('SELECT 1 FROM products WHERE id = ? AND seller_id = ?'); $s->execute([$pid, $uid]);
    return (bool)$s->fetchColumn();
}
function mm_json(array $d, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}
function mm_row(array $r): array
{
    return ['id' => (int)$r['id'], 'color' => $r['color'], 'key' => $r['file_key'], 'w' => (int)$r['width'], 'h' => (int)$r['height'], 'dom' => $r['dominant_color'],
        'alt' => (string)$r['alt_text'], 'primary' => (int)$r['is_primary'] === 1, 'sm' => img_url($r['file_key'], 'sm'), 'md' => img_url($r['file_key'], 'md'), 'lg' => img_url($r['file_key'], 'lg')];
}

$pid = (int)($_GET['product_id'] ?? $_POST['product_id'] ?? 0);

/* ---------- API JSON ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('X-Content-Type-Options: nosniff');
    // Unggahan melebihi post_max_size membuat $_POST kosong sepenuhnya.
    if (!$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) { mm_json(['ok' => false, 'error' => 'Ukuran unggahan melebihi batas server (' . ini_get('post_max_size') . ').'], 413); }
    $sent = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!hash_equals($_SESSION['csrf'] ?? '', (string)$sent)) { mm_json(['ok' => false, 'error' => 'Sesi kedaluwarsa. Muat ulang halaman.'], 419); }
    if (!$pid || !mm_own($pdo, $pid, $uid)) { mm_json(['ok' => false, 'error' => 'Akses ditolak.'], 403); }
    $a = (string)($_POST['action'] ?? '');
    $colors = product_colors($pdo, $pid);
    $normColor = static function ($c) use ($colors) { $c = trim((string)$c); return ($c !== '' && in_array($c, $colors, true)) ? $c : null; };
    try {
        if ($a === 'upload') {
            $files = img_normalize_files($_FILES['image'] ?? null);
            if (!$files) { mm_json(['ok' => false, 'error' => 'Tidak ada berkas yang diterima.'], 400); }
            $cnt = (int)$pdo->query("SELECT COUNT(*) FROM product_images WHERE product_id = $pid")->fetchColumn();
            if ($cnt >= MEDIA_MAX_PER_PRODUCT) { mm_json(['ok' => false, 'error' => 'Maksimal ' . MEDIA_MAX_PER_PRODUCT . ' foto per produk.'], 422); }
            $img = img_process($files[0], 'product', (string)$pid);
            $color = $normColor($_POST['color'] ?? '');
            $order = (int)$pdo->query("SELECT COALESCE(MAX(sort_order), -1) + 1 FROM product_images WHERE product_id = $pid")->fetchColumn();
            $primary = $cnt === 0 ? 1 : 0;
            $nm = $pdo->prepare('SELECT name FROM products WHERE id = ?'); $nm->execute([$pid]);
            $pdo->prepare('INSERT INTO product_images (product_id, color, file_key, width, height, bytes, dominant_color, alt_text, sort_order, is_primary, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$pid, $color, $img['key'], $img['width'], $img['height'], $img['bytes'], $img['dominant'], mb_substr(trim($nm->fetchColumn() . ' ' . ($color ?? '')), 0, 160), $order, $primary, $uid]);
            $id = (int)$pdo->lastInsertId();
            audit($pdo, $uid, 'CREATE', 'product_images', $id, null, ['product_id' => $pid, 'key' => $img['key']]);
            $r = $pdo->prepare('SELECT * FROM product_images WHERE id = ?'); $r->execute([$id]);
            mm_json(['ok' => true, 'image' => mm_row($r->fetch())]);
        }
        $id = (int)($_POST['id'] ?? 0);
        $row = null;
        if ($id) { $s = $pdo->prepare('SELECT * FROM product_images WHERE id = ? AND product_id = ?'); $s->execute([$id, $pid]); $row = $s->fetch(); if (!$row) { mm_json(['ok' => false, 'error' => 'Foto tidak ditemukan.'], 404); } }
        if ($a === 'primary' && $row) {
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE product_images SET is_primary = 0 WHERE product_id = ?')->execute([$pid]);
            $pdo->prepare('UPDATE product_images SET is_primary = 1 WHERE id = ?')->execute([$id]);
            $pdo->commit();
            audit($pdo, $uid, 'UPDATE', 'product_images', $id, null, ['primary' => true]);
            mm_json(['ok' => true]);
        }
        if ($a === 'update' && $row) {
            $alt = mb_substr(trim((string)($_POST['alt_text'] ?? $row['alt_text'])), 0, 160);
            $color = array_key_exists('color', $_POST) ? $normColor($_POST['color']) : $row['color'];
            $pdo->prepare('UPDATE product_images SET alt_text = ?, color = ? WHERE id = ?')->execute([$alt !== '' ? $alt : null, $color, $id]);
            mm_json(['ok' => true, 'color' => $color, 'alt' => $alt]);
        }
        if ($a === 'reorder') {
            $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_POST['ids'] ?? ''))))));
            $own = $pdo->query("SELECT id FROM product_images WHERE product_id = $pid")->fetchAll(PDO::FETCH_COLUMN);
            if (array_diff($ids, array_map('intval', $own))) { mm_json(['ok' => false, 'error' => 'Daftar foto tidak valid.'], 400); }
            $pdo->beginTransaction();
            $up = $pdo->prepare('UPDATE product_images SET sort_order = ? WHERE id = ? AND product_id = ?');
            foreach ($ids as $i => $iid) { $up->execute([$i, $iid, $pid]); }
            $pdo->commit();
            mm_json(['ok' => true]);
        }
        if ($a === 'delete' && $row) {
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM product_images WHERE id = ?')->execute([$id]);
            if ((int)$row['is_primary'] === 1) {
                $pdo->prepare('UPDATE product_images SET is_primary = 1 WHERE product_id = ? ORDER BY sort_order, id LIMIT 1')->execute([$pid]);
            }
            $pdo->commit();
            img_delete($row['file_key']);
            audit($pdo, $uid, 'DELETE', 'product_images', $id, ['key' => $row['file_key']], null);
            mm_json(['ok' => true]);
        }
        mm_json(['ok' => false, 'error' => 'Aksi tidak dikenal.'], 400);
    } catch (RuntimeException $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        mm_json(['ok' => false, 'error' => $e->getMessage()], 422);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        mm_json(['ok' => false, 'error' => neo_config('debug') ? $e->getMessage() : 'Terjadi kesalahan di server.'], 500);
    }
}

/* ---------- halaman ---------- */
$pageTitle = 'Galeri produk';
if (!$pid) {
    $where = has_any(['admin', 'manager']) ? '1=1' : 'p.seller_id = ' . $uid;
    $list = $pdo->query("SELECT p.id, p.name, p.is_active, (SELECT COUNT(*) FROM product_images i WHERE i.product_id = p.id) n,
            (SELECT i.file_key FROM product_images i WHERE i.product_id = p.id ORDER BY i.is_primary DESC, i.sort_order, i.id LIMIT 1) cover,
            (SELECT c.name FROM product_categories pc JOIN categories c ON c.id = pc.category_id WHERE pc.product_id = p.id LIMIT 1) cat
        FROM products p WHERE $where ORDER BY n, p.name")->fetchAll();
    include 'layout_top.php'; ?>
    <div class="head"><div><h1>Galeri produk</h1><p>Pilih produk untuk mengelola foto. Produk tanpa foto tampil dengan ilustrasi otomatis.</p></div><a class="btn ghost" href="products.php">← Kelola produk</a></div>
    <div class="mm-pick">
    <?php foreach ($list as $p): ?>
        <a class="mm-pick-card" href="product_media.php?product_id=<?= (int)$p['id'] ?>">
            <span class="mm-pick-vis"><?= product_visual($p['cover'], (string)($p['cat'] ?? 'Lainnya'), null, $p['name']) ?></span>
            <b><?= e($p['name']) ?></b>
            <small class="<?= (int)$p['n'] === 0 ? 'low-stock' : 'muted' ?>"><?= (int)$p['n'] === 0 ? 'Belum ada foto' : (int)$p['n'] . ' foto' ?><?= $p['is_active'] ? '' : ' · nonaktif' ?></small>
        </a>
    <?php endforeach; if (!$list): ?><div class="empty-state"><p>Belum ada produk.</p></div><?php endif; ?>
    </div>
    <?php include 'layout_bottom.php'; exit;
}
if (!mm_own($pdo, $pid, $uid)) { render_error_page(403, 'Akses ditolak', 'Anda tidak memiliki akses ke produk ini.'); }
$prod = $pdo->prepare('SELECT * FROM products WHERE id = ?'); $prod->execute([$pid]); $prod = $prod->fetch();
if (!$prod) { render_error_page(404, 'Produk tidak ditemukan', 'Produk yang diminta tidak tersedia.'); }
$colors = product_colors($pdo, $pid);
$gallery = array_map('mm_row', product_gallery($pdo, $pid));
$cfg = ['pid' => $pid, 'csrf' => csrf(), 'max' => MEDIA_MAX_PER_PRODUCT, 'colors' => $colors, 'images' => $gallery, 'name' => $prod['name']];
$pageTitle = 'Galeri: ' . $prod['name'];
include 'layout_top.php';
?>
<div class="head"><div><h1>Galeri: <?= e($prod['name']) ?></h1><p>Foto pertama menjadi sampul di katalog. Atur urutan dengan seret atau tombol panah, dan kaitkan foto ke warna tertentu agar tampil saat pembeli memilih warna itu.</p></div>
    <div class="actions"><a class="btn ghost" href="products.php?product_id=<?= $pid ?>">← Produk</a><a class="btn ghost" href="product.php?id=<?= $pid ?>" target="_blank" rel="noopener">Lihat di toko ↗</a></div></div>

<div class="card" id="mm" data-cfg='<?= e(json_encode($cfg, JSON_UNESCAPED_UNICODE)) ?>'>
    <div class="mm-top">
        <div><b id="mmCount">0 / <?= MEDIA_MAX_PER_PRODUCT ?> foto</b><small class="muted" style="display:block">JPG, PNG, atau WEBP. Disarankan sisi terpendek ≥ 800 px, objek di tengah, latar bersih.</small></div>
        <div class="mm-target"><label for="mmColor">Foto baru untuk</label><select id="mmColor"><option value="">Semua warna</option><?php foreach ($colors as $c): ?><option value="<?= e($c) ?>"><?= e($c) ?></option><?php endforeach; ?></select></div>
    </div>
    <label class="mm-drop" id="mmDrop" tabindex="0">
        <input type="file" id="mmFile" accept="image/jpeg,image/png,image/webp" multiple hidden>
        <span class="mm-drop-ic"><?= icon('plus') ?></span>
        <b>Seret foto ke sini atau klik untuk memilih</b>
        <small>Foto dikecilkan di peramban sebelum dikirim, lalu dioptimalkan ke WebP di server (metadata lokasi dihapus).</small>
    </label>
    <div class="mm-errors" id="mmErr" role="alert" hidden></div>
    <noscript><div class="alert error">Halaman ini membutuhkan JavaScript untuk mengunggah foto.</div></noscript>
    <div class="mm-grid" id="mmGrid" aria-live="polite"></div>
    <p class="muted small" id="mmEmpty" hidden>Belum ada foto. Tanpa foto, katalog menampilkan ilustrasi otomatis sesuai kategori dan warna.</p>
</div>

<script src="assets/media.js" defer></script>
<script>
(function () {
  var root = document.getElementById('mm'), cfg = JSON.parse(root.getAttribute('data-cfg')), imgs = cfg.images.slice();
  var grid = document.getElementById('mmGrid'), errBox = document.getElementById('mmErr'), drop = document.getElementById('mmDrop'), file = document.getElementById('mmFile');
  var $ = function (id) { return document.getElementById(id); };
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : s; return d.innerHTML; }
  function api(action, data, done) {
    var fd = new FormData(); fd.append('action', action); fd.append('product_id', cfg.pid);
    Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
    fetch('product_media.php', { method: 'POST', headers: { 'X-CSRF-Token': cfg.csrf, 'Accept': 'application/json' }, body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Respons server tidak valid.' }; }); })
      .then(done, function () { done({ ok: false, error: 'Koneksi terputus.' }); });
  }
  function showErr(list) { errBox.hidden = !list.length; errBox.innerHTML = list.map(function (m) { return '<div>' + esc(m) + '</div>'; }).join(''); }
  function colorOptions(sel) {
    return '<option value="">Semua warna</option>' + cfg.colors.map(function (c) { return '<option' + (c === sel ? ' selected' : '') + ' value="' + esc(c) + '">' + esc(c) + '</option>'; }).join('');
  }
  var queue = [], busy = false, pending = [];
  function dropTile(t) { var k = pending.indexOf(t); if (k >= 0) { pending.splice(k, 1); } t.remove(); }
  function render() {
    $('mmCount').textContent = imgs.length + ' / ' + cfg.max + ' foto';
    $('mmEmpty').hidden = imgs.length > 0;
    grid.innerHTML = '';
    imgs.forEach(function (im, i) {
      var c = document.createElement('div'); c.className = 'mm-card' + (im.primary ? ' primary' : ''); c.draggable = true; c.dataset.id = im.id;
      c.innerHTML = '<div class="mm-thumb" style="background:' + esc(im.dom || '#eee') + '"><img src="' + esc(im.md) + '" alt="' + esc(im.alt) + '" loading="lazy" width="' + im.w + '" height="' + im.h + '" data-lb-src="' + esc(im.lg) + '" data-lb-group="gal" data-lb-alt="' + esc(im.alt) + '" data-lb-caption="' + esc(im.color ? 'Warna: ' + im.color : 'Semua warna') + '">' +
        (im.primary ? '<span class="mm-badge">Sampul</span>' : '') + '<span class="mm-color-tag">' + esc(im.color || 'Semua warna') + '</span></div>' +
        '<div class="mm-body"><input class="mm-alt" maxlength="160" value="' + esc(im.alt) + '" placeholder="Deskripsi foto (alt text)" aria-label="Deskripsi foto">' +
        '<select class="mm-col" aria-label="Warna foto">' + colorOptions(im.color) + '</select>' +
        '<div class="mm-actions"><button type="button" class="btn-sm" data-a="left"' + (i === 0 ? ' disabled' : '') + ' aria-label="Geser ke kiri">←</button>' +
        '<button type="button" class="btn-sm" data-a="right"' + (i === imgs.length - 1 ? ' disabled' : '') + ' aria-label="Geser ke kanan">→</button>' +
        '<button type="button" class="btn-sm" data-a="primary"' + (im.primary ? ' disabled' : '') + '>Jadikan sampul</button>' +
        '<button type="button" class="btn-sm danger" data-a="del">Hapus</button></div></div>';
      c.querySelector('.mm-alt').onchange = function () { var v = this.value; api('update', { id: im.id, alt_text: v }, function (r) { if (r.ok) { im.alt = r.alt; } else { showErr([r.error]); } }); };
      c.querySelector('.mm-col').onchange = function () { var v = this.value; api('update', { id: im.id, color: v }, function (r) { if (r.ok) { im.color = r.color; render(); } else { showErr([r.error]); } }); };
      c.querySelector('.mm-actions').onclick = function (e) { var a = e.target.getAttribute('data-a'); if (a) { act(a, i); } };
      c.ondragstart = function (e) { e.dataTransfer.setData('text/plain', String(i)); e.dataTransfer.effectAllowed = 'move'; c.classList.add('drag'); };
      c.ondragend = function () { c.classList.remove('drag'); };
      c.ondragover = function (e) { if (e.dataTransfer.types.indexOf('Files') < 0) { e.preventDefault(); c.classList.add('over'); } };
      c.ondragleave = function () { c.classList.remove('over'); };
      c.ondrop = function (e) { c.classList.remove('over'); var from = parseInt(e.dataTransfer.getData('text/plain'), 10); if (!isNaN(from) && e.dataTransfer.types.indexOf('Files') < 0) { e.preventDefault(); e.stopPropagation(); move(from, i); } };
      grid.appendChild(c);
    });
    pending.forEach(function (t) { grid.appendChild(t); });
  }
  function saveOrder() { api('reorder', { ids: imgs.map(function (m) { return m.id; }).join(',') }, function (r) { if (!r.ok) { showErr([r.error]); } }); }
  function move(from, to) { if (from === to) { return; } var m = imgs.splice(from, 1)[0]; imgs.splice(to, 0, m); render(); saveOrder(); }
  function act(a, i) {
    var im = imgs[i];
    if (a === 'left') { move(i, i - 1); } else if (a === 'right') { move(i, i + 1); }
    else if (a === 'primary') { api('primary', { id: im.id }, function (r) { if (r.ok) { imgs.forEach(function (m) { m.primary = m.id === im.id; }); render(); } else { showErr([r.error]); } }); }
    else if (a === 'del') {
      if (!confirm('Hapus foto ini? Tindakan tidak dapat dibatalkan.')) { return; }
      api('delete', { id: im.id }, function (r) { if (r.ok) { var wasPrimary = im.primary; imgs.splice(i, 1); if (wasPrimary && imgs.length) { imgs[0].primary = true; } render(); } else { showErr([r.error]); } });
    }
  }
  /* ---------- unggah: kompres -> kirim satu per satu dengan progres ---------- */
  var errors = [];
  function addFiles(list) {
    errors = []; showErr(errors);
    var room = cfg.max - imgs.length - queue.length;
    [].slice.call(list).forEach(function (f) {
      if (!/^image\/(jpeg|png|webp)$/.test(f.type)) { errors.push('"' + f.name + '": format harus JPG, PNG, atau WEBP.'); return; }
      if (room-- <= 0) { errors.push('"' + f.name + '": batas ' + cfg.max + ' foto tercapai.'); return; }
      var tile = document.createElement('div'); tile.className = 'mm-card uploading';
      tile.innerHTML = '<div class="mm-thumb"><span class="mm-up-name">' + esc(f.name) + '</span></div><div class="mm-body"><div class="mm-bar"><i style="width:0"></i></div><small class="muted mm-up-state">Menunggu…</small></div>';
      grid.appendChild(tile); pending.push(tile); queue.push({ f: f, tile: tile });
    });
    showErr(errors); pump();
  }
  function pump() {
    if (busy || !queue.length) { return; }
    busy = true; var job = queue.shift(), st = job.tile.querySelector('.mm-up-state'), bar = job.tile.querySelector('.mm-bar i');
    st.textContent = 'Mengecilkan…';
    NeoMedia.compress(job.f, { max: 2000 }).then(function (blob) {
      st.textContent = 'Mengunggah…';
      var fd = new FormData(); fd.append('action', 'upload'); fd.append('product_id', cfg.pid); fd.append('color', $('mmColor').value); fd.append('image', blob, blob.name || job.f.name);
      var x = new XMLHttpRequest(); x.open('POST', 'product_media.php'); x.setRequestHeader('X-CSRF-Token', cfg.csrf); x.setRequestHeader('Accept', 'application/json');
      x.upload.onprogress = function (e) { if (e.lengthComputable) { bar.style.width = Math.round(e.loaded / e.total * 100) + '%'; } };
      x.onload = function () {
        var r; try { r = JSON.parse(x.responseText); } catch (e) { r = { ok: false, error: 'Respons server tidak valid.' }; }
        if (r.ok) { imgs.push(r.image); if (imgs.length === 1) { imgs[0].primary = true; } dropTile(job.tile); render(); }
        else { errors.push(r.error && r.error.indexOf('"') === 0 ? r.error : '"' + job.f.name + '": ' + (r.error || 'gagal diunggah.')); dropTile(job.tile); showErr(errors); }
        busy = false; pump();
      };
      x.onerror = function () { errors.push('"' + job.f.name + '": koneksi terputus.'); dropTile(job.tile); showErr(errors); busy = false; pump(); };
      x.send(fd);
    });
  }
  file.onchange = function () { addFiles(file.files); file.value = ''; };
  drop.ondragover = function (e) { e.preventDefault(); drop.classList.add('over'); };
  drop.ondragleave = function () { drop.classList.remove('over'); };
  drop.ondrop = function (e) { e.preventDefault(); drop.classList.remove('over'); if (e.dataTransfer.files.length) { addFiles(e.dataTransfer.files); } };
  drop.onkeydown = function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); file.click(); } };
  render();
})();
</script>
<?php include 'layout_bottom.php'; ?>
