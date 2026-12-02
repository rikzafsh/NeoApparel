<?php
require_once 'db.php';
require_once 'functions.php';
require_once 'image_lib.php';
$u = need_role($pdo, ['manager', 'admin']);
$uid = (int)$u['id'];

const RP_REASONS = ['Tidak sesuai produk', 'Foto buram atau terlalu gelap', 'Memuat data pribadi atau wajah', 'Konten tidak pantas', 'Duplikat / spam'];
$tab = in_array($_GET['tab'] ?? '', ['pending', 'approved', 'rejected'], true) ? $_GET['tab'] : 'pending';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $act = (string)($_POST['action'] ?? '');
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
    $reason = trim((string)($_POST['reason'] ?? ''));
    $custom = trim((string)($_POST['reason_text'] ?? ''));
    if ($custom !== '') { $reason = $custom; }
    $reason = mb_substr($reason, 0, 250);
    if (!$ids || !in_array($act, ['approve', 'reject'], true)) { flash('error', 'Pilih minimal satu foto.'); go('review_photos.php?tab=' . $tab); }
    if ($act === 'reject' && $reason === '') { flash('error', 'Alasan penolakan wajib diisi.'); go('review_photos.php?tab=' . $tab); }

    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT i.id, i.status, r.user_id, r.id review_id, p.name pname FROM review_images i JOIN product_reviews r ON r.id = i.review_id JOIN products p ON p.id = r.product_id WHERE i.id IN ($in)");
    $st->execute($ids);
    $rows = $st->fetchAll();
    $new = $act === 'approve' ? 'approved' : 'rejected';
    $upd = $pdo->prepare('UPDATE review_images SET status = ?, reject_reason = ?, moderated_by = ?, moderated_at = NOW() WHERE id = ?');
    $byUser = []; $done = 0;
    foreach ($rows as $r) {
        if ($r['status'] === $new) { continue; }
        $upd->execute([$new, $new === 'rejected' ? $reason : null, $uid, $r['id']]);
        audit($pdo, $uid, 'review_photo_' . $act, 'review_images', (int)$r['id'], ['status' => $r['status']], ['status' => $new, 'reason' => $new === 'rejected' ? $reason : null]);
        $byUser[(int)$r['user_id']][] = $r; $done++;
    }
    foreach ($byUser as $buyer => $list) {
        $n = count($list); $pn = $list[0]['pname'];
        if ($new === 'approved') { notify($pdo, $buyer, 'review_photo', 'Foto ulasan disetujui', $n . ' foto pada ulasan "' . $pn . '" kini tampil di halaman produk.', 'review', (int)$list[0]['review_id']); }
        else { notify($pdo, $buyer, 'review_photo', 'Foto ulasan ditolak', $n . ' foto pada ulasan "' . $pn . '" tidak ditampilkan. Alasan: ' . $reason, 'review', (int)$list[0]['review_id']); }
    }
    flash('success', $done ? $done . ' foto ' . ($new === 'approved' ? 'disetujui' : 'ditolak') . '.' : 'Tidak ada perubahan.');
    go('review_photos.php?tab=' . $tab);
}

$counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
foreach ($pdo->query('SELECT status, COUNT(*) c FROM review_images GROUP BY status')->fetchAll() as $r) { $counts[$r['status']] = (int)$r['c']; }
$per = 24; $page = max(1, (int)($_GET['page'] ?? 1)); $off = ($page - 1) * $per;
$st = $pdo->prepare("SELECT i.*, r.rating, r.review, r.product_id, p.name pname, bu.name buyer, mu.name modname
    FROM review_images i JOIN product_reviews r ON r.id = i.review_id JOIN products p ON p.id = r.product_id JOIN users bu ON bu.id = r.user_id LEFT JOIN users mu ON mu.id = i.moderated_by
    WHERE i.status = ? ORDER BY " . ($tab === 'pending' ? 'i.created_at ASC' : 'i.moderated_at DESC') . ", i.id DESC LIMIT $per OFFSET $off");
$st->execute([$tab]); $items = $st->fetchAll();
$pages = max(1, (int)ceil($counts[$tab] / $per));
$pageTitle = 'Moderasi foto ulasan';
include 'layout_top.php';
$modOn = (bool)neo_config('review_photo_moderation', true);
?>
<div class="head"><div><h1>Moderasi foto ulasan</h1><p>Tinjau foto yang diunggah pembeli. Foto yang disetujui tampil di halaman produk. Mode saat ini: <b><?= $modOn ? 'moderasi aktif (foto baru menunggu persetujuan)' : 'langsung tayang (moderasi nonaktif)' ?></b>.</p></div></div>

<div class="chips" style="margin-bottom:16px">
    <?php foreach (['pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak'] as $k => $lbl): ?>
        <a class="chip <?= $tab === $k ? 'on' : '' ?>" href="review_photos.php?tab=<?= $k ?>"><?= $lbl ?> (<?= $counts[$k] ?>)</a>
    <?php endforeach; ?>
</div>

<?php if (!$items): ?>
    <div class="card"><div class="empty-state"><?= icon('camera') ?><h3><?= $tab === 'pending' ? 'Tidak ada foto yang menunggu' : 'Belum ada foto' ?></h3><p>Foto ulasan baru dari pembeli akan muncul di sini.</p></div></div>
<?php else: ?>
<form method="post" id="modForm"><?= csrf_field() ?>
    <div class="mod-grid">
    <?php foreach ($items as $it): $live = img_exists($it['file_key']); ?>
        <div class="mod-card">
            <div class="mod-img" style="background:<?= e($it['dominant_color'] ?: '#eee') ?>">
                <label style="position:absolute;inset:0;cursor:pointer;margin:0" title="Pilih foto">
                    <?php if ($live): ?><img src="<?= e(img_url($it['file_key'], 'md')) ?>" alt="Foto ulasan oleh <?= e($it['buyer']) ?>" loading="lazy"><?php endif; ?>
                    <input type="checkbox" name="ids[]" value="<?= (int)$it['id'] ?>" aria-label="Pilih foto <?= (int)$it['id'] ?>"></label>
            </div>
            <div class="mod-body">
                <a href="product.php?id=<?= (int)$it['product_id'] ?>#ulasan" target="_blank" rel="noopener"><b><?= e($it['pname']) ?></b></a>
                <span class="stars" aria-label="<?= (int)$it['rating'] ?> dari 5"><?= str_repeat('★', (int)$it['rating']) . str_repeat('☆', 5 - (int)$it['rating']) ?></span>
                <?php if ($it['review']): ?><p><?= e(mb_strimwidth($it['review'], 0, 140, '…')) ?></p><?php endif; ?>
                <small><?= e($it['buyer']) ?> · <?= e(date('d M Y H:i', strtotime($it['created_at']))) ?> · <?= (int)$it['width'] ?>×<?= (int)$it['height'] ?></small>
                <?php if ($it['status'] === 'rejected' && $it['reject_reason']): ?><small>Alasan: <?= e($it['reject_reason']) ?></small><?php endif; ?>
                <?php if ($it['modname']): ?><small>Ditinjau: <?= e($it['modname']) ?></small><?php endif; ?>
                <?php if ($live): ?><a class="btn ghost sm" href="<?= e(img_url($it['file_key'], 'lg')) ?>" target="_blank" rel="noopener">Lihat ukuran penuh</a><?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
    </div>

    <div class="mod-bulk">
        <label style="display:flex;gap:6px;align-items:center;margin:0"><input type="checkbox" id="modAll"> Pilih semua</label>
        <span id="modCount" style="font-size:12px;opacity:.85">0 dipilih</span>
        <?php if ($tab !== 'approved'): ?><button class="btn primary sm" name="action" value="approve">Setujui</button><?php endif; ?>
        <?php if ($tab !== 'rejected'): ?>
            <select name="reason" aria-label="Alasan penolakan"><option value="">Alasan penolakan…</option><?php foreach (RP_REASONS as $rs): ?><option><?= e($rs) ?></option><?php endforeach; ?></select>
            <input name="reason_text" placeholder="atau tulis alasan lain" maxlength="250" style="font-size:12px;padding:7px 9px;min-width:150px">
            <button class="btn danger sm" name="action" value="reject">Tolak</button>
        <?php endif; ?>
    </div>
</form>
<?php if ($pages > 1): ?><div class="pager" style="margin-top:16px"><?php for ($i = 1; $i <= $pages; $i++): ?><a class="chip <?= $i === $page ? 'on' : '' ?>" href="review_photos.php?tab=<?= $tab ?>&page=<?= $i ?>"><?= $i ?></a><?php endfor; ?></div><?php endif; ?>
<script>
(function () {
  var f = document.getElementById('modForm'), all = document.getElementById('modAll'), cnt = document.getElementById('modCount');
  function boxes() { return [].slice.call(f.querySelectorAll('input[name="ids[]"]')); }
  function upd() { cnt.textContent = boxes().filter(function (b) { return b.checked; }).length + ' dipilih'; }
  all.addEventListener('change', function () { boxes().forEach(function (b) { b.checked = all.checked; }); upd(); });
  f.addEventListener('change', upd);
  f.addEventListener('submit', function (e) {
    var n = boxes().filter(function (b) { return b.checked; }).length;
    if (!n) { e.preventDefault(); alert('Pilih minimal satu foto.'); }
  });
})();
</script>
<?php endif; ?>
<?php include 'layout_bottom.php'; ?>
