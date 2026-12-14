<?php
defined('OAS') || exit;
$st = (string)($_GET['st'] ?? 'all');
$stLabels = ['all' => 'Semua', 'draft' => 'Draf', 'under_review' => 'Ditinjau', 'approved' => 'Disetujui', 'archived' => 'Arsip'];
if (!isset($stLabels[$st])) { $st = 'all'; }
$q = trim((string)($_GET['q'] ?? ''));
$cat = (string)($_GET['cat'] ?? ''); if (!in_array($cat, OAS_DOC_CATEGORIES, true)) { $cat = ''; }
$tag = oas_parse_tags((string)($_GET['tag'] ?? ''))[0] ?? '';
$ret = (string)($_GET['ret'] ?? ''); if (!in_array($ret, ['expired', 'soon'], true) || !$mgmt) { $ret = ''; }
$focus = (int)($_GET['doc'] ?? 0);
$page = max(1, (int)($_GET['page'] ?? 1)); $per = 12;
$approvers = array_values(array_filter(oas_approvers($pdo), fn($a) => (int)$a['id'] !== $uid));

$where = []; $p = [];
if (!$mgmt) { $where[] = 'd.owner_id = ?'; $p[] = $uid; }
if ($st !== 'all') { $where[] = 'd.status = ?'; $p[] = $st; }
if ($cat !== '') { $where[] = 'd.category = ?'; $p[] = $cat; }
if ($tag !== '') { $where[] = 'EXISTS (SELECT 1 FROM document_tags t WHERE t.document_id = d.id AND t.tag = ?)'; $p[] = $tag; }
if ($ret === 'expired') { $where[] = "d.retention_until < CURDATE() AND d.status <> 'archived'"; }
if ($ret === 'soon') { $where[] = "d.retention_until BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY) AND d.status <> 'archived'"; }
if ($q !== '') { $where[] = '(d.title LIKE ? OR d.file_name LIKE ? OR d.category LIKE ?)'; array_push($p, "%$q%", "%$q%", "%$q%"); }
if ($focus) { $where = ['d.id = ?']; $p = [$focus]; if (!$mgmt) { $where[] = '(d.owner_id = ? OR EXISTS (SELECT 1 FROM approvals a WHERE a.document_id = d.id AND a.approver_id = ?))'; array_push($p, $uid, $uid); } }
$W = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$c = $pdo->prepare("SELECT COUNT(*) FROM documents d $W"); $c->execute($p); $total = (int)$c->fetchColumn();
$s = $pdo->prepare("SELECT d.*, u.name owner_name FROM documents d JOIN users u ON u.id = d.owner_id $W ORDER BY d.updated_at DESC, d.id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
$s->execute($p); $docs = $s->fetchAll();
$hist = []; $vers = []; $tagsBy = [];
$cloud = $pdo->query('SELECT tag, COUNT(*) n FROM document_tags GROUP BY tag ORDER BY n DESC, tag LIMIT 14')->fetchAll();
if ($docs) {
    foreach ($pdo->query('SELECT document_id, tag FROM document_tags WHERE document_id IN (' . implode(',', array_map('intval', array_column($docs, 'id'))) . ') ORDER BY tag')->fetchAll() as $tg) { $tagsBy[(int)$tg['document_id']][] = $tg['tag']; }
    $idsV = implode(',', array_map('intval', array_column($docs, 'id')));
    foreach ($pdo->query("SELECT v.*, u.name uname FROM document_versions v LEFT JOIN users u ON u.id = v.uploaded_by WHERE v.document_id IN ($idsV) ORDER BY v.version_no DESC")->fetchAll() as $v) { $vers[(int)$v['document_id']][] = $v; }
    $ids = implode(',', array_map('intval', array_column($docs, 'id')));
    foreach ($pdo->query("SELECT a.*, u.name approver_name FROM approvals a JOIN users u ON u.id = a.approver_id WHERE a.document_id IN ($ids) ORDER BY a.id DESC")->fetchAll() as $a) { $hist[(int)$a['document_id']][] = $a; }
}
$self = oas_url(['tab' => 'documents', 'st' => $st === 'all' ? null : $st, 'q' => $q, 'cat' => $cat, 'tag' => $tag, 'ret' => $ret, 'page' => $page > 1 ? $page : null]);
$base = ['tab' => 'documents', 'q' => $q, 'cat' => $cat, 'tag' => $tag, 'ret' => $ret];
$accept = '.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.jpg,.jpeg,.png';
$approverPick = function (string $label = 'Approver') use ($approvers): string {
    $h = '';
    foreach ([1, 2, 3] as $n) {
        $h .= '<div><label>' . ($n === 1 ? $label . ' langkah 1' : 'Langkah ' . $n . ' (opsional)') . '</label><select name="approver_ids[]"><option value="0">' . ($n === 1 ? '— pilih —' : '— tidak ada —') . '</option>';
        foreach ($approvers as $a) { $h .= '<option value="' . (int)$a['id'] . '">' . e($a['name']) . ' (' . e($a['roles']) . ')</option>'; }
        $h .= '</select></div>';
    }
    return $h;
};
?>
<details class="card oas-create"><summary><b>+ Unggah dokumen</b></summary>
    <form method="post" enctype="multipart/form-data" class="oas-form"><?= csrf_field() ?><input type="hidden" name="action" value="doc_upload"><input type="hidden" name="back" value="<?= e($self) ?>">
        <div class="wide"><label for="dt">Judul dokumen</label><input id="dt" name="title" required maxlength="200" placeholder="mis. SOP Retur Barang v2"></div>
        <div><label for="dc">Kategori</label><select id="dc" name="category"><?php foreach (OAS_DOC_CATEGORIES as $c): ?><option><?= e($c) ?></option><?php endforeach; ?></select></div>
        <div><label for="df">File (maks. 10 MB)</label><input id="df" type="file" name="document" required accept="<?= $accept ?>"></div>
        <div><label for="dtg">Tag (pisahkan koma)</label><input id="dtg" name="tags" maxlength="120" placeholder="mis. sop, retur, 2026"></div>
        <div><label for="dret">Simpan sampai (opsional)</label><input id="dret" type="date" name="retention_until"></div>
        <div class="wide"><small class="muted">Persetujuan bertingkat: pilih 1–3 approver berurutan. Kosongkan semuanya untuk menyimpan sebagai draf.</small></div>
        <?= $approverPick('Approver') ?>
        <div class="wide"><button class="btn-sm primary">Unggah</button> <small class="muted">PDF, Word, Excel, PowerPoint, TXT, JPG, PNG. Berkas disimpan privat dan hanya dapat dibuka pemilik, approver, serta manager/admin.</small></div>
    </form></details>
<div class="chips"><?php foreach ($stLabels as $k => $l): ?><a class="chip <?= $st === $k ? 'on' : '' ?>" href="<?= e(oas_url($base + ['st' => $k === 'all' ? null : $k])) ?>"><?= e($l) ?></a><?php endforeach; ?></div>
<?php if ($cloud || $mgmt): ?><div class="chips"><?php foreach ($cloud as $c): ?><a class="chip <?= $tag === $c['tag'] ? 'on' : '' ?>" href="<?= e(oas_url($base + ['tag' => $tag === $c['tag'] ? null : $c['tag'], 'st' => $st === 'all' ? null : $st])) ?>">#<?= e($c['tag']) ?> <small><?= (int)$c['n'] ?></small></a><?php endforeach; ?>
    <?php if ($mgmt): ?><span style="flex:1"></span><a class="chip <?= $ret === 'expired' ? 'on' : '' ?>" href="<?= e(oas_url(['tab' => 'documents', 'ret' => $ret === 'expired' ? null : 'expired'])) ?>">Masa simpan lewat</a><a class="chip <?= $ret === 'soon' ? 'on' : '' ?>" href="<?= e(oas_url(['tab' => 'documents', 'ret' => $ret === 'soon' ? null : 'soon'])) ?>">Segera berakhir</a><?php endif; ?></div><?php endif; ?>
<form method="get" class="card oas-filter"><input type="hidden" name="tab" value="documents"><input type="hidden" name="st" value="<?= e($st) ?>"><input type="hidden" name="tag" value="<?= e($tag) ?>"><input type="hidden" name="ret" value="<?= e($ret) ?>">
    <div><label for="dq">Cari dokumen</label><input id="dq" name="q" value="<?= e($q) ?>" placeholder="judul, nama file, atau kategori"></div>
    <div><label for="dcat">Kategori</label><select id="dcat" name="cat"><option value="">Semua</option><?php foreach (OAS_DOC_CATEGORIES as $c): ?><option <?= $cat === $c ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?></select></div><button class="btn-sm primary">Cari</button><a class="btn-sm" href="office.php?tab=documents">Reset</a></form>

<?php if (!$docs): ?><div class="card" style="text-align:center;padding:36px"><h3>Belum ada dokumen</h3><p class="muted">Unggah dokumen pertama Anda untuk diajukan ke manager.</p></div><?php endif; ?>
<div class="oas-tasks">
<?php foreach ($docs as $d): $mineDoc = (int)$d['owner_id'] === $uid; $h = $hist[(int)$d['id']] ?? []; $last = null; foreach ($h as $x) { if (in_array($x['status'], ['approved', 'rejected', 'pending'], true)) { $last = $x; break; } } $exists = (bool)oas_doc_file($d); ?>
    <article class="card oas-task <?= (int)$d['id'] === $focus ? 'focus' : '' ?>" id="doc-<?= (int)$d['id'] ?>">
        <div class="oas-task-head"><h3><?= e($d['title']) ?></h3><span><span class="status-pill neutral"><?= e($d['category']) ?> · v<?= (int)$d['version_no'] ?></span> <?= badge($d['status']) ?></span></div>
        <p class="oas-meta"><?= e($d['owner_name']) ?> · <?= e($d['file_name'] ?: '-') ?><?= $d['file_size'] ? ' (' . e(oas_human_size($d['file_size'])) . ')' : '' ?> · diperbarui <?= e(time_ago($d['updated_at'])) ?></p>
        <?php $dtags = $tagsBy[(int)$d['id']] ?? []; $rs = oas_retention_state($d['retention_until']); if ($dtags || $d['retention_until']): ?><p class="oas-meta" style="margin-top:0"><?php foreach ($dtags as $tg): ?><a class="chip" href="<?= e(oas_url(['tab' => 'documents', 'tag' => $tg])) ?>">#<?= e($tg) ?></a> <?php endforeach; ?><?php if ($d['retention_until']): ?><span class="status-pill <?= $rs === 'expired' ? 'danger' : ($rs === 'soon' ? 'warning' : 'neutral') ?>">Simpan sampai <?= e(date('d M Y', strtotime($d['retention_until']))) ?><?= $rs === 'expired' ? ' — berakhir' : '' ?></span><?php endif; ?></p><?php endif; ?>
        <?php if ($last): ?><p class="oas-note <?= $last['status'] === 'rejected' ? 'bad' : '' ?>"><b><?= e($last['approver_name']) ?></b> — <?= e(status_label($last['status'])) ?><?= $last['comments'] ? ': ' . e($last['comments']) : '' ?></p><?php endif; ?>
        <div class="oas-task-actions">
            <?php if ($exists): ?><a class="btn-sm" href="document_download.php?id=<?= (int)$d['id'] ?>" target="_blank" rel="noopener">Buka</a><a class="btn-sm" href="document_download.php?id=<?= (int)$d['id'] ?>&amp;dl=1">Unduh</a><?php else: ?><span class="muted">Berkas tidak tersedia</span><?php endif; ?>
            <?php if ($d['status'] !== 'archived' && ($mineDoc || $mgmt)): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="doc_archive"><input type="hidden" name="document_id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>"><button class="btn-sm" onclick="return confirm('Arsipkan dokumen ini?')">Arsipkan</button></form><?php endif; ?>
            <?php if (in_array($d['status'], ['draft', 'archived'], true) && ($mineDoc || $mgmt)): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="doc_delete"><input type="hidden" name="document_id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>"><button class="btn-sm danger" onclick="return confirm('Hapus dokumen ini beserta filenya?')">Hapus</button></form><?php endif; ?>
        </div>
        <?php if ($mineDoc && $d['status'] === 'draft'): ?>
        <details class="oas-more" <?= (int)$d['id'] === $focus ? 'open' : '' ?>><summary>Ajukan untuk persetujuan</summary>
            <form method="post" enctype="multipart/form-data" class="oas-form"><?= csrf_field() ?><input type="hidden" name="action" value="doc_resubmit"><input type="hidden" name="document_id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>">
                <?= $approverPick('Approver') ?>
                <div><label>Ganti file (opsional, jadi versi baru)</label><input type="file" name="document" accept="<?= $accept ?>"></div>
                <div><label>Catatan versi lama</label><input name="note" maxlength="300" placeholder="mis. Sebelum revisi harga"></div>
                <div class="wide"><button class="btn-sm primary">Ajukan</button></div></form></details>
        <?php endif; ?>
        <?php if ($mineDoc && in_array($d['status'], ['draft', 'approved'], true)): ?>
        <details class="oas-more"><summary>Unggah versi baru</summary>
            <form method="post" enctype="multipart/form-data" class="oas-form"><?= csrf_field() ?><input type="hidden" name="action" value="doc_new_version"><input type="hidden" name="document_id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>">
                <div><label>File versi <?= (int)$d['version_no'] + 1 ?></label><input type="file" name="document" required accept="<?= $accept ?>"></div>
                <div><label>Catatan untuk versi <?= (int)$d['version_no'] ?> (sebelumnya)</label><input name="note" maxlength="300"></div>
                <div class="wide"><small class="muted">Dokumen kembali ke draf dan perlu diajukan ulang. Versi lama tetap tersimpan.</small> <button class="btn-sm primary">Unggah versi</button></div></form></details>
        <?php endif; ?>
        <?php if ($mineDoc || $mgmt): ?>
        <details class="oas-more"><summary>Ubah judul / kategori</summary>
            <form method="post" class="oas-form"><?= csrf_field() ?><input type="hidden" name="action" value="doc_meta"><input type="hidden" name="document_id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>">
                <div class="wide"><label>Judul</label><input name="title" required maxlength="200" value="<?= e($d['title']) ?>"></div>
                <div><label>Kategori</label><select name="category"><?php foreach (OAS_DOC_CATEGORIES as $c): ?><option <?= $d['category'] === $c ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?></select></div>
                <div><label>Tag (pisahkan koma)</label><input name="tags" maxlength="120" value="<?= e(implode(', ', $tagsBy[(int)$d['id']] ?? [])) ?>"></div>
                <div><label>Simpan sampai</label><input type="date" name="retention_until" value="<?= e($d['retention_until'] ?? '') ?>"></div>
                <div class="wide"><button class="btn-sm primary">Simpan</button></div></form></details>
        <?php endif; ?>
        <?php $dv = $vers[(int)$d['id']] ?? []; if ($dv): ?><details class="oas-more"><summary>Versi sebelumnya (<?= count($dv) ?>)</summary><?php foreach ($dv as $v): ?><div class="oas-comment"><b>v<?= (int)$v['version_no'] ?></b> · <?= e($v['file_name'] ?: '-') ?> <small><?= e(fmt_dt($v['created_at'])) ?></small><?= $v['note'] ? '<br>' . e($v['note']) : '' ?><br><a class="text-link" href="document_download.php?id=<?= (int)$d['id'] ?>&amp;v=<?= (int)$v['version_no'] ?>" target="_blank" rel="noopener">Buka</a> · <a class="text-link" href="document_download.php?id=<?= (int)$d['id'] ?>&amp;v=<?= (int)$v['version_no'] ?>&amp;dl=1">Unduh</a></div><?php endforeach; ?></details><?php endif; ?>
        <?php if (count($h) > 1): ?><details class="oas-more"><summary>Riwayat persetujuan (<?= count($h) ?>)</summary><?php foreach ($h as $a): ?><div class="oas-comment"><b><?= e($a['approver_name']) ?></b> · langkah <?= (int)$a['step'] ?> · <?= badge($a['status']) ?> <small><?= e(fmt_dt($a['decided_at'] ?: $a['created_at'])) ?></small><?= $a['comments'] ? '<br>' . e($a['comments']) : '' ?></div><?php endforeach; ?></details><?php endif; ?>
    </article>
<?php endforeach; ?>
</div>
<?= oas_pager($total, $per, $page, ['tab' => 'documents', 'st' => $st === 'all' ? null : $st, 'q' => $q, 'cat' => $cat, 'tag' => $tag, 'ret' => $ret]) ?>
