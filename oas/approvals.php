<?php
defined('OAS') || exit;
if (!$mgmt) { echo '<div class="card">Akses ditolak.</div>'; return; }
$isAdmin = has_any(['admin']);
$esc = $isAdmin ? ' OR a.escalated_at IS NOT NULL' : '';
$pend = $pdo->prepare("SELECT a.*, d.title, d.file_name, d.file_size, d.id doc_id, d.version_no, d.category, u.name owner_name, df.name from_name
    FROM approvals a JOIN documents d ON d.id = a.document_id JOIN users u ON u.id = d.owner_id LEFT JOIN users df ON df.id = a.delegated_from
    WHERE a.status = 'pending' AND d.owner_id <> ? AND (a.approver_id = ?$esc) ORDER BY a.escalated_at IS NULL, a.created_at ASC");
$pend->execute([$uid, $uid]); $pending = $pend->fetchAll();
$chains = [];
if ($pending) {
    $ids = implode(',', array_unique(array_map('intval', array_column($pending, 'document_id'))));
    foreach ($pdo->query("SELECT a.id, a.document_id, a.step, a.status, u.name FROM approvals a JOIN users u ON u.id = a.approver_id WHERE a.document_id IN ($ids) ORDER BY a.id")->fetchAll() as $r) { $chains[(int)$r['document_id']][] = $r; }
}
$chainOf = function (array $a) use ($chains): array {
    $rows = $chains[(int)$a['document_id']] ?? []; $start = 0;
    foreach ($rows as $i => $r) { if ((int)$r['step'] === 1 && (int)$r['id'] <= (int)$a['id']) { $start = $i; } }
    return array_slice($rows, $start);
};
$hs = $pdo->prepare("SELECT a.*, d.title, u.name owner_name FROM approvals a JOIN documents d ON d.id = a.document_id JOIN users u ON u.id = d.owner_id WHERE a.approver_id = ? AND a.status IN ('approved','rejected') ORDER BY a.decided_at DESC, a.id DESC LIMIT 30");
$hs->execute([$uid]); $history = $hs->fetchAll();
$dl = $pdo->prepare('SELECT g.*, u.name delegate_name FROM approval_delegations g JOIN users u ON u.id = g.delegate_id WHERE g.user_id = ? AND g.end_date >= CURDATE() ORDER BY g.start_date');
$dl->execute([$uid]); $delegs = $dl->fetchAll();
$inDeleg = $pdo->prepare('SELECT g.*, u.name FROM approval_delegations g JOIN users u ON u.id = g.user_id WHERE g.delegate_id = ? AND CURDATE() BETWEEN g.start_date AND g.end_date'); $inDeleg->execute([$uid]); $inDeleg = $inDeleg->fetchAll();
$others = array_values(array_filter(oas_approvers($pdo), fn($a) => (int)$a['id'] !== $uid));
$self = 'office.php?tab=approvals';
?>
<?php foreach ($inDeleg as $g): ?><div class="oas-note" style="margin-bottom:10px">Anda menjadi pengganti <b><?= e($g['name']) ?></b> sampai <?= e(date('d M Y', strtotime($g['end_date']))) ?>.</div><?php endforeach; ?>
<h2 class="oas-h2">Menunggu keputusan Anda (<?= count($pending) ?>)</h2>
<?php if (!$pending): ?><div class="card" style="text-align:center;padding:30px"><h3>Semua beres</h3><p class="muted">Tidak ada dokumen yang menunggu persetujuan Anda.</p></div><?php endif; ?>
<div class="oas-tasks">
<?php foreach ($pending as $a): $chain = $chainOf($a); $overdue = $a['due_at'] && strtotime($a['due_at']) < time(); $take = (int)$a['approver_id'] !== $uid; ?>
    <article class="card oas-task <?= $a['escalated_at'] ? 'late' : '' ?>"><div class="oas-task-head"><h3><?= e($a['title']) ?></h3><span><?= $a['escalated_at'] ? '<span class="status-pill danger">Tereskalasi</span> ' : '' ?><span class="status-pill neutral"><?= e($a['category']) ?> · v<?= (int)$a['version_no'] ?></span></span></div>
        <p class="oas-meta">Diajukan <b><?= e($a['owner_name']) ?></b> · <?= e($a['file_name'] ?: '-') ?><?= $a['file_size'] ? ' (' . e(oas_human_size($a['file_size'])) . ')' : '' ?> · <?= e(time_ago($a['created_at'])) ?>
            <?php if ($a['due_at']): ?> · batas keputusan <b class="<?= $overdue ? 'late-text' : '' ?>"><?= e(fmt_dt($a['due_at'])) ?></b><?= $overdue ? ' — terlambat' : '' ?><?php endif; ?>
            <?php if ($a['from_name']): ?> · dialihkan dari <b><?= e($a['from_name']) ?></b><?php endif; ?></p>
        <?php if (count($chain) > 1): ?><p class="oas-chain"><?php foreach ($chain as $c): ?><span class="oas-step <?= e($c['status']) ?> <?= (int)$c['id'] === (int)$a['id'] ? 'now' : '' ?>" title="<?= e(status_label($c['status'])) ?>"><?= (int)$c['step'] ?>. <?= e($c['name']) ?></span><?php endforeach; ?></p><?php endif; ?>
        <?php if ($take): ?><p class="oas-note">Penyetuju semula: <b><?= e($pdo->query('SELECT name FROM users WHERE id = ' . (int)$a['approver_id'])->fetchColumn() ?: '-') ?></b>. Sebagai admin Anda dapat memutuskan karena sudah dieskalasi.</p><?php endif; ?>
        <div class="oas-task-actions"><a class="btn-sm" href="document_download.php?id=<?= (int)$a['doc_id'] ?>" target="_blank" rel="noopener">Buka dokumen</a></div>
        <form method="post" class="oas-form" style="margin-top:12px"><?= csrf_field() ?><input type="hidden" name="action" value="approval_decide"><input type="hidden" name="approval_id" value="<?= (int)$a['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>">
            <div class="wide"><label>Komentar (wajib jika menolak)</label><textarea name="comments" rows="2" maxlength="1000" placeholder="Catatan untuk pemilik dokumen"></textarea></div>
            <div class="wide oas-task-actions"><button class="btn-sm primary" name="status" value="approved">Setujui<?= count($chain) > 1 && (int)$a['step'] < count($chain) ? ' &amp; teruskan' : '' ?></button><button class="btn-sm danger" name="status" value="rejected" onclick="return confirm('Tolak dokumen ini dan kembalikan ke pemilik?')">Tolak</button></div></form>
    </article>
<?php endforeach; ?>
</div>

<h2 class="oas-h2" style="margin-top:24px">Delegasi saat berhalangan</h2>
<div class="card">
    <p class="muted" style="margin-top:0">Pilih manager/admin lain untuk menerima persetujuan Anda selama periode tertentu (cuti/dinas). Persetujuan yang sedang menunggu ikut dialihkan.</p>
    <?php foreach ($delegs as $g): ?><div class="oas-comment"><b><?= e($g['delegate_name']) ?></b> · <?= e(date('d M', strtotime($g['start_date']))) ?> – <?= e(date('d M Y', strtotime($g['end_date']))) ?><?= $g['note'] ? ' · ' . e($g['note']) : '' ?>
        <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="delegation_delete"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>"><button class="btn-sm danger" onclick="return confirm('Hapus delegasi ini?')">Hapus</button></form></div><?php endforeach; ?>
    <form method="post" class="oas-form" style="margin-top:10px"><?= csrf_field() ?><input type="hidden" name="action" value="delegation_create"><input type="hidden" name="back" value="<?= e($self) ?>">
        <div><label for="dg_u">Pengganti</label><select id="dg_u" name="delegate_id" required><option value="">Pilih…</option><?php foreach ($others as $o): ?><option value="<?= (int)$o['id'] ?>"><?= e($o['name']) ?> (<?= e($o['roles']) ?>)</option><?php endforeach; ?></select></div>
        <div><label for="dg_s">Mulai</label><input id="dg_s" type="date" name="start_date" required value="<?= e(date('Y-m-d')) ?>"></div>
        <div><label for="dg_e">Sampai</label><input id="dg_e" type="date" name="end_date" required value="<?= e(date('Y-m-d', strtotime('+7 days'))) ?>"></div>
        <div><label for="dg_n">Catatan</label><input id="dg_n" name="note" maxlength="200" placeholder="mis. Cuti tahunan"></div>
        <div class="wide"><button class="btn-sm primary">Simpan delegasi</button></div></form>
</div>

<h2 class="oas-h2" style="margin-top:24px">Riwayat keputusan</h2>
<div class="card" style="padding:0;overflow:hidden"><?php if (!$history): ?><div style="padding:24px" class="muted">Belum ada keputusan.</div><?php else: ?>
<div class="table-wrap"><table class="eis-stack oas-table"><thead><tr><th>Dokumen</th><th>Pemilik</th><th>Keputusan</th><th>Komentar</th><th>Waktu</th></tr></thead><tbody>
<?php foreach ($history as $a): ?><tr><td data-label="Dokumen"><a class="text-link" href="office.php?tab=documents&amp;doc=<?= (int)$a['document_id'] ?>"><?= e($a['title']) ?></a></td><td data-label="Pemilik"><?= e($a['owner_name']) ?></td><td data-label="Keputusan"><?= badge($a['status']) ?></td><td data-label="Komentar"><?= e($a['comments'] ?: '-') ?></td><td data-label="Waktu"><?= e(fmt_dt($a['decided_at'] ?: $a['updated_at'])) ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?></div>
