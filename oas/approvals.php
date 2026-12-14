<?php
defined('OAS') || exit;
if (!$mgmt) { echo '<div class="card">Akses ditolak.</div>'; return; }
$pend = $pdo->prepare("SELECT a.*, d.title, d.file_name, d.file_size, d.id doc_id, u.name owner_name FROM approvals a JOIN documents d ON d.id = a.document_id JOIN users u ON u.id = d.owner_id WHERE a.approver_id = ? AND a.status = 'pending' ORDER BY a.created_at ASC");
$pend->execute([$uid]); $pending = $pend->fetchAll();
$hs = $pdo->prepare("SELECT a.*, d.title, u.name owner_name FROM approvals a JOIN documents d ON d.id = a.document_id JOIN users u ON u.id = d.owner_id WHERE a.approver_id = ? AND a.status <> 'pending' ORDER BY a.decided_at DESC, a.id DESC LIMIT 30");
$hs->execute([$uid]); $history = $hs->fetchAll();
$self = 'office.php?tab=approvals';
?>
<h2 class="oas-h2">Menunggu keputusan Anda (<?= count($pending) ?>)</h2>
<?php if (!$pending): ?><div class="card" style="text-align:center;padding:30px"><h3>Semua beres</h3><p class="muted">Tidak ada dokumen yang menunggu persetujuan Anda.</p></div><?php endif; ?>
<div class="oas-tasks">
<?php foreach ($pending as $a): ?>
    <article class="card oas-task"><div class="oas-task-head"><h3><?= e($a['title']) ?></h3><span class="muted"><?= e(time_ago($a['created_at'])) ?></span></div>
        <p class="oas-meta">Diajukan <b><?= e($a['owner_name']) ?></b> · <?= e($a['file_name'] ?: '-') ?><?= $a['file_size'] ? ' (' . e(oas_human_size($a['file_size'])) . ')' : '' ?></p>
        <div class="oas-task-actions"><a class="btn-sm" href="document_download.php?id=<?= (int)$a['doc_id'] ?>" target="_blank" rel="noopener">Buka dokumen</a></div>
        <form method="post" class="oas-form" style="margin-top:12px"><?= csrf_field() ?><input type="hidden" name="action" value="approval_decide"><input type="hidden" name="approval_id" value="<?= (int)$a['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>">
            <div class="wide"><label>Komentar (wajib jika menolak)</label><textarea name="comments" rows="2" maxlength="1000" placeholder="Catatan untuk pemilik dokumen"></textarea></div>
            <div class="wide oas-task-actions"><button class="btn-sm primary" name="status" value="approved">Setujui</button><button class="btn-sm danger" name="status" value="rejected" onclick="return confirm('Tolak dokumen ini dan kembalikan ke pemilik?')">Tolak</button></div></form>
    </article>
<?php endforeach; ?>
</div>
<h2 class="oas-h2" style="margin-top:24px">Riwayat keputusan</h2>
<div class="card" style="padding:0;overflow:hidden"><?php if (!$history): ?><div style="padding:24px" class="muted">Belum ada keputusan.</div><?php else: ?>
<div class="table-wrap"><table class="eis-stack oas-table"><thead><tr><th>Dokumen</th><th>Pemilik</th><th>Keputusan</th><th>Komentar</th><th>Waktu</th></tr></thead><tbody>
<?php foreach ($history as $a): ?><tr><td data-label="Dokumen"><a class="text-link" href="office.php?tab=documents&amp;doc=<?= (int)$a['document_id'] ?>"><?= e($a['title']) ?></a></td><td data-label="Pemilik"><?= e($a['owner_name']) ?></td><td data-label="Keputusan"><?= badge($a['status']) ?></td><td data-label="Komentar"><?= e($a['comments'] ?: '-') ?></td><td data-label="Waktu"><?= e(fmt_dt($a['decided_at'] ?: $a['updated_at'])) ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?></div>
