<?php
defined('OAS') || exit;
$st = (string)($_GET['st'] ?? 'all');
$stLabels = ['all' => 'Semua', 'draft' => 'Draf', 'under_review' => 'Ditinjau', 'approved' => 'Disetujui', 'archived' => 'Arsip'];
if (!isset($stLabels[$st])) { $st = 'all'; }
$q = trim((string)($_GET['q'] ?? ''));
$focus = (int)($_GET['doc'] ?? 0);
$page = max(1, (int)($_GET['page'] ?? 1)); $per = 12;
$approvers = array_values(array_filter(oas_approvers($pdo), fn($a) => (int)$a['id'] !== $uid));

$where = []; $p = [];
if (!$mgmt) { $where[] = 'd.owner_id = ?'; $p[] = $uid; }
if ($st !== 'all') { $where[] = 'd.status = ?'; $p[] = $st; }
if ($q !== '') { $where[] = '(d.title LIKE ? OR d.file_name LIKE ?)'; array_push($p, "%$q%", "%$q%"); }
if ($focus) { $where = ['d.id = ?']; $p = [$focus]; if (!$mgmt) { $where[] = '(d.owner_id = ? OR EXISTS (SELECT 1 FROM approvals a WHERE a.document_id = d.id AND a.approver_id = ?))'; array_push($p, $uid, $uid); } }
$W = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$c = $pdo->prepare("SELECT COUNT(*) FROM documents d $W"); $c->execute($p); $total = (int)$c->fetchColumn();
$s = $pdo->prepare("SELECT d.*, u.name owner_name FROM documents d JOIN users u ON u.id = d.owner_id $W ORDER BY d.updated_at DESC, d.id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
$s->execute($p); $docs = $s->fetchAll();
$hist = [];
if ($docs) {
    $ids = implode(',', array_map('intval', array_column($docs, 'id')));
    foreach ($pdo->query("SELECT a.*, u.name approver_name FROM approvals a JOIN users u ON u.id = a.approver_id WHERE a.document_id IN ($ids) ORDER BY a.id DESC")->fetchAll() as $a) { $hist[(int)$a['document_id']][] = $a; }
}
$self = oas_url(['tab' => 'documents', 'st' => $st === 'all' ? null : $st, 'q' => $q, 'page' => $page > 1 ? $page : null]);
$base = ['tab' => 'documents', 'q' => $q];
?>
<details class="card oas-create"><summary><b>+ Unggah dokumen</b></summary>
    <form method="post" enctype="multipart/form-data" class="oas-form"><?= csrf_field() ?><input type="hidden" name="action" value="doc_upload"><input type="hidden" name="back" value="<?= e($self) ?>">
        <div class="wide"><label for="dt">Judul dokumen</label><input id="dt" name="title" required maxlength="200" placeholder="mis. SOP Retur Barang v2"></div>
        <div><label for="df">File (maks. 10 MB)</label><input id="df" type="file" name="document" required accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.jpg,.jpeg,.png"></div>
        <div><label for="da">Ajukan persetujuan ke</label><select id="da" name="approver_id"><option value="0">— simpan sebagai draf —</option><?php foreach ($approvers as $a): ?><option value="<?= (int)$a['id'] ?>"><?= e($a['name']) ?> (<?= e($a['roles']) ?>)</option><?php endforeach; ?></select></div>
        <div class="wide"><button class="btn-sm primary">Unggah</button> <small class="muted">PDF, Word, Excel, PowerPoint, TXT, JPG, PNG. Berkas disimpan privat dan hanya dapat dibuka pemilik, approver, serta manager/admin.</small></div>
    </form></details>
<div class="chips"><?php foreach ($stLabels as $k => $l): ?><a class="chip <?= $st === $k ? 'on' : '' ?>" href="<?= e(oas_url($base + ['st' => $k === 'all' ? null : $k])) ?>"><?= e($l) ?></a><?php endforeach; ?></div>
<form method="get" class="card oas-filter"><input type="hidden" name="tab" value="documents"><input type="hidden" name="st" value="<?= e($st) ?>">
    <div><label for="dq">Cari dokumen</label><input id="dq" name="q" value="<?= e($q) ?>" placeholder="judul atau nama file"></div><button class="btn-sm primary">Cari</button><a class="btn-sm" href="office.php?tab=documents">Reset</a></form>

<?php if (!$docs): ?><div class="card" style="text-align:center;padding:36px"><h3>Belum ada dokumen</h3><p class="muted">Unggah dokumen pertama Anda untuk diajukan ke manager.</p></div><?php endif; ?>
<div class="oas-tasks">
<?php foreach ($docs as $d): $mineDoc = (int)$d['owner_id'] === $uid; $h = $hist[(int)$d['id']] ?? []; $last = $h[0] ?? null; $exists = (bool)oas_doc_file($d); ?>
    <article class="card oas-task <?= (int)$d['id'] === $focus ? 'focus' : '' ?>" id="doc-<?= (int)$d['id'] ?>">
        <div class="oas-task-head"><h3><?= e($d['title']) ?></h3><?= badge($d['status']) ?></div>
        <p class="oas-meta"><?= e($d['owner_name']) ?> · <?= e($d['file_name'] ?: '-') ?><?= $d['file_size'] ? ' (' . e(oas_human_size($d['file_size'])) . ')' : '' ?> · diperbarui <?= e(time_ago($d['updated_at'])) ?></p>
        <?php if ($last): ?><p class="oas-note <?= $last['status'] === 'rejected' ? 'bad' : '' ?>"><b><?= e($last['approver_name']) ?></b> — <?= e(status_label($last['status'])) ?><?= $last['comments'] ? ': ' . e($last['comments']) : '' ?></p><?php endif; ?>
        <div class="oas-task-actions">
            <?php if ($exists): ?><a class="btn-sm" href="document_download.php?id=<?= (int)$d['id'] ?>" target="_blank" rel="noopener">Buka</a><a class="btn-sm" href="document_download.php?id=<?= (int)$d['id'] ?>&amp;dl=1">Unduh</a><?php else: ?><span class="muted">Berkas tidak tersedia</span><?php endif; ?>
            <?php if ($d['status'] !== 'archived' && ($mineDoc || $mgmt)): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="doc_archive"><input type="hidden" name="document_id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>"><button class="btn-sm" onclick="return confirm('Arsipkan dokumen ini?')">Arsipkan</button></form><?php endif; ?>
            <?php if (in_array($d['status'], ['draft', 'archived'], true) && ($mineDoc || $mgmt)): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="doc_delete"><input type="hidden" name="document_id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>"><button class="btn-sm danger" onclick="return confirm('Hapus dokumen ini beserta filenya?')">Hapus</button></form><?php endif; ?>
        </div>
        <?php if ($mineDoc && $d['status'] === 'draft'): ?>
        <details class="oas-more" <?= (int)$d['id'] === $focus ? 'open' : '' ?>><summary>Ajukan untuk persetujuan</summary>
            <form method="post" enctype="multipart/form-data" class="oas-form"><?= csrf_field() ?><input type="hidden" name="action" value="doc_resubmit"><input type="hidden" name="document_id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>">
                <div><label>Approver</label><select name="approver_id" required><option value="">Pilih…</option><?php foreach ($approvers as $a): ?><option value="<?= (int)$a['id'] ?>"><?= e($a['name']) ?></option><?php endforeach; ?></select></div>
                <div><label>Ganti file (opsional)</label><input type="file" name="document" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.jpg,.jpeg,.png"></div>
                <div class="wide"><button class="btn-sm primary">Ajukan</button></div></form></details>
        <?php endif; ?>
        <?php if (count($h) > 1): ?><details class="oas-more"><summary>Riwayat persetujuan (<?= count($h) ?>)</summary><?php foreach ($h as $a): ?><div class="oas-comment"><b><?= e($a['approver_name']) ?></b> · <?= badge($a['status']) ?> <small><?= e(fmt_dt($a['decided_at'] ?: $a['created_at'])) ?></small><?= $a['comments'] ? '<br>' . e($a['comments']) : '' ?></div><?php endforeach; ?></details><?php endif; ?>
    </article>
<?php endforeach; ?>
</div>
<?= oas_pager($total, $per, $page, ['tab' => 'documents', 'st' => $st === 'all' ? null : $st, 'q' => $q]) ?>
