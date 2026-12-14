<?php
defined('OAS') || exit;
$showAll = $mgmt && !empty($_GET['all']);
$self = oas_url(['tab' => 'announcements', 'all' => $showAll ? 1 : null]);
$edit = (int)($_GET['edit'] ?? 0);
$cond = $showAll ? '' : 'WHERE (a.expires_at IS NULL OR a.expires_at > NOW())';
$list = $pdo->query("SELECT a.*, u.name author, (SELECT COUNT(*) FROM announcement_reads r WHERE r.announcement_id = a.id) read_count FROM announcements a JOIN users u ON u.id = a.author_id $cond ORDER BY a.pinned DESC, a.created_at DESC LIMIT 50")->fetchAll();
$readBefore = [];
if ($list) {
    $ids = implode(',', array_map('intval', array_column($list, 'id')));
    $rs = $pdo->prepare("SELECT announcement_id FROM announcement_reads WHERE user_id = ? AND announcement_id IN ($ids)"); $rs->execute([$uid]);
    $readBefore = array_flip(array_map('intval', $rs->fetchAll(PDO::FETCH_COLUMN)));
    foreach ($list as $a) { if (!isset($readBefore[(int)$a['id']])) { $pdo->prepare('INSERT IGNORE INTO announcement_reads(announcement_id,user_id) VALUES(?,?)')->execute([$a['id'], $uid]); } }
}
$staffCount = count(oas_staff_users($pdo));
$editRow = null;
if ($edit) { foreach ($list as $a) { if ((int)$a['id'] === $edit && ((int)$a['author_id'] === $uid || has_any(['admin']))) { $editRow = $a; } } }
?>
<?php if ($mgmt): ?>
<details class="card oas-create" <?= $editRow ? 'open' : '' ?>><summary><b><?= $editRow ? 'Ubah pengumuman' : '+ Buat pengumuman' ?></b></summary>
    <form method="post" class="oas-form"><?= csrf_field() ?><input type="hidden" name="action" value="ann_save"><input type="hidden" name="announcement_id" value="<?= (int)($editRow['id'] ?? 0) ?>"><input type="hidden" name="back" value="<?= e(oas_url(['tab' => 'announcements'])) ?>">
        <div class="wide"><label for="an_t">Judul</label><input id="an_t" name="title" required maxlength="200" value="<?= e($editRow['title'] ?? '') ?>"></div>
        <div class="wide"><label for="an_b">Isi</label><textarea id="an_b" name="body" rows="4" required maxlength="5000"><?= e($editRow['body'] ?? '') ?></textarea></div>
        <div><label for="an_e">Berlaku sampai (opsional)</label><input id="an_e" type="date" name="expires_at" value="<?= e($editRow && $editRow['expires_at'] ? substr($editRow['expires_at'], 0, 10) : '') ?>"></div>
        <div><label>&nbsp;</label><label class="oas-check"><input type="checkbox" name="pinned" value="1" <?= !empty($editRow['pinned']) ? 'checked' : '' ?>> Sematkan di atas</label></div>
        <div class="wide"><button class="btn-sm primary"><?= $editRow ? 'Simpan' : 'Publikasikan' ?></button> <small class="muted">Semua pegawai (<?= $staffCount ?>) akan menerima notifikasi.</small></div>
    </form></details>
<div class="chips"><a class="chip <?= !$showAll ? 'on' : '' ?>" href="office.php?tab=announcements">Aktif</a><a class="chip <?= $showAll ? 'on' : '' ?>" href="office.php?tab=announcements&amp;all=1">Termasuk kedaluwarsa</a></div>
<?php endif; ?>
<?php if (!$list): ?><div class="card" style="text-align:center;padding:36px"><h3>Belum ada pengumuman</h3><p class="muted">Pengumuman dari manager akan tampil di sini.</p></div><?php endif; ?>
<div class="oas-tasks">
<?php foreach ($list as $a): $isNew = !isset($readBefore[(int)$a['id']]) && (int)$a['author_id'] !== $uid; $expired = $a['expires_at'] && strtotime($a['expires_at']) < time(); $canManage = (int)$a['author_id'] === $uid || has_any(['admin']); ?>
    <article class="card oas-task <?= $a['pinned'] ? 'focus' : '' ?>">
        <div class="oas-task-head"><h3><?= $a['pinned'] ? '📌 ' : '' ?><?= e($a['title']) ?></h3><span><?= $isNew ? '<span class="status-pill info">Baru</span> ' : '' ?><?= $expired ? '<span class="status-pill neutral">Kedaluwarsa</span>' : '' ?></span></div>
        <p class="oas-task-desc"><?= nl2br(e($a['body'])) ?></p>
        <p class="oas-meta">Oleh <b><?= e($a['author']) ?></b> · <?= e(fmt_dt($a['created_at'])) ?><?= $a['expires_at'] ? ' · berlaku sampai ' . e(date('d M Y', strtotime($a['expires_at']))) : '' ?><?= $canManage ? ' · dibaca ' . (int)$a['read_count'] . ' dari ' . $staffCount . ' pegawai' : '' ?></p>
        <?php if ($canManage): ?><div class="oas-task-actions"><a class="btn-sm" href="<?= e(oas_url(['tab' => 'announcements', 'all' => $showAll ? 1 : null, 'edit' => (int)$a['id']])) ?>">Ubah</a>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="ann_delete"><input type="hidden" name="announcement_id" value="<?= (int)$a['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>"><button class="btn-sm danger" onclick="return confirm('Hapus pengumuman ini?')">Hapus</button></form></div><?php endif; ?>
    </article>
<?php endforeach; ?>
</div>
