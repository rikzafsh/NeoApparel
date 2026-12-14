<?php
declare(strict_types=1);
require_once __DIR__ . '/mis_report_functions.php';
require_once __DIR__ . '/oas_functions.php';
$user = need_role($pdo, ['staff', 'seller', 'manager', 'admin']);
$uid = (int)$user['id'];
$mgmt = has_any(['manager', 'admin']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $act = (string)($_POST['action'] ?? '');
    try {
        if ($act === 'request') {
            $m = mis_report_month($_POST['m'] ?? '');
            $purpose = trim((string)($_POST['purpose'] ?? ''));
            if (mb_strlen($purpose) < 10) { throw new RuntimeException('Jelaskan keperluan laporan (minimal 10 karakter).'); }
            $dup = $pdo->prepare("SELECT COUNT(*) FROM report_requests WHERE requester_id = ? AND period_month = ? AND status = 'pending'");
            $dup->execute([$uid, $m]);
            if ((int)$dup->fetchColumn() > 0) { throw new RuntimeException('Anda sudah memiliki permintaan menunggu untuk bulan ini.'); }
            $pdo->prepare('INSERT INTO report_requests(requester_id, period_month, purpose) VALUES(?,?,?)')->execute([$uid, $m, mb_substr($purpose, 0, 300)]);
            $rid = (int)$pdo->lastInsertId();
            audit($pdo, $uid, 'CREATE', 'report_requests', $rid, null, ['month' => $m]);
            notify_roles($pdo, ['manager', 'admin'], 'report', 'Permintaan laporan bulanan', "{$user['name']} meminta laporan " . mis_report_month_label($m) . '.', 'report_request', $rid);
            flash('success', 'Permintaan terkirim. Anda akan diberi tahu setelah manager menanggapi.');
        } elseif ($act === 'cancel') {
            $n = $pdo->prepare("UPDATE report_requests SET status = 'cancelled' WHERE id = ? AND requester_id = ? AND status = 'pending'");
            $n->execute([(int)($_POST['id'] ?? 0), $uid]);
            flash($n->rowCount() ? 'success' : 'error', $n->rowCount() ? 'Permintaan dibatalkan.' : 'Permintaan tidak dapat dibatalkan.');
        } elseif (in_array($act, ['approve', 'reject'], true)) {
            if (!$mgmt) { throw new RuntimeException('Hanya manager/admin yang dapat memutuskan permintaan.'); }
            $id = (int)($_POST['id'] ?? 0);
            $note = trim((string)($_POST['note'] ?? ''));
            if ($act === 'reject' && $note === '') { throw new RuntimeException('Alasan penolakan wajib diisi.'); }
            $pdo->beginTransaction();
            try {
                $s = $pdo->prepare("SELECT * FROM report_requests WHERE id = ? AND status = 'pending' FOR UPDATE");
                $s->execute([$id]);
                $rq = $s->fetch();
                if (!$rq) { throw new RuntimeException('Permintaan tidak ditemukan atau sudah diproses.'); }
                if ((int)$rq['requester_id'] === $uid) { throw new RuntimeException('Anda tidak dapat memutuskan permintaan Anda sendiri.'); }
                $reportId = null;
                if ($act === 'approve') { $reportId = mis_report_save($pdo, mis_report_build($pdo, $rq['period_month']), 'request', $uid, 'Atas permintaan #' . $id); }
                $pdo->prepare('UPDATE report_requests SET status=?, decided_by=?, decided_at=NOW(), decision_note=?, report_id=? WHERE id=?')
                    ->execute([$act === 'approve' ? 'approved' : 'rejected', $uid, mb_substr($note, 0, 300) ?: null, $reportId, $id]);
                audit($pdo, $uid, 'REPORT_REQUEST_' . strtoupper($act), 'report_requests', $id, ['status' => 'pending'], ['status' => $act, 'report_id' => $reportId]);
                $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $e; }
            $lbl = mis_report_month_label($rq['period_month']);
            if ($act === 'approve') { notify($pdo, (int)$rq['requester_id'], 'report', 'Laporan bulanan siap', "Permintaan laporan {$lbl} disetujui." . ($note ? " Catatan: {$note}" : ''), 'report', $reportId); }
            else { notify($pdo, (int)$rq['requester_id'], 'report', 'Permintaan laporan ditolak', "Permintaan laporan {$lbl} ditolak. Alasan: {$note}", 'report_request', $id); }
            flash('success', $act === 'approve' ? 'Disetujui; laporan dibuat dan dikirim ke pemohon.' : 'Permintaan ditolak.');
        }
    } catch (RuntimeException $e) { flash('error', $e->getMessage()); }
    go('mis_report_requests.php');
}

$sLabel = ['pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak', 'cancelled' => 'Dibatalkan'];
$mine = $pdo->prepare('SELECT r.*, u.name decider FROM report_requests r LEFT JOIN users u ON u.id = r.decided_by WHERE r.requester_id = ? ORDER BY r.id DESC LIMIT 50');
$mine->execute([$uid]); $mine = $mine->fetchAll();
$queue = []; $hist = [];
if ($mgmt) {
    $queue = $pdo->query("SELECT r.*, u.name requester FROM report_requests r JOIN users u ON u.id = r.requester_id WHERE r.status = 'pending' ORDER BY r.created_at ASC")->fetchAll();
    $hist = $pdo->query("SELECT r.*, u.name requester, d.name decider FROM report_requests r JOIN users u ON u.id = r.requester_id LEFT JOIN users d ON d.id = r.decided_by WHERE r.status <> 'pending' ORDER BY r.decided_at DESC, r.id DESC LIMIT 30")->fetchAll();
}
$options = mis_report_month_options();
$pageTitle = 'Permintaan laporan';
include __DIR__ . '/layout_top.php';
?>
<header class="page-header"><div><div class="eyebrow">MIS / LAPORAN BULANAN</div><h1>Permintaan laporan bulanan</h1><p class="muted">Ajukan permintaan laporan satu bulan. Setelah disetujui manager atau admin, laporan lengkap (cetak/PDF dan CSV) tersedia di sini.</p></div>
    <?php if ($mgmt): ?><div class="page-actions"><a class="btn secondary" href="mis_monthly.php">Buka laporan bulanan</a></div><?php endif; ?></header>

<?php if ($mgmt): ?>
<h2 class="oas-h2">Menunggu keputusan (<?= count($queue) ?>)</h2>
<?php if (!$queue): ?><div class="card" style="text-align:center;padding:28px"><h3>Tidak ada permintaan menunggu</h3></div><?php endif; ?>
<div class="oas-tasks" style="margin-bottom:22px">
<?php foreach ($queue as $q): ?>
    <article class="card oas-task"><div class="oas-task-head"><h3>Laporan <?= e(mis_report_month_label($q['period_month'])) ?></h3><span class="muted"><?= e(time_ago($q['created_at'])) ?></span></div>
        <p class="oas-meta">Diminta <b><?= e($q['requester']) ?></b></p><p class="oas-task-desc"><?= nl2br(e($q['purpose'])) ?></p>
        <form method="post" class="oas-form" style="margin-top:12px"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$q['id'] ?>">
            <div class="wide"><label>Catatan (wajib jika menolak)</label><input name="note" maxlength="300" placeholder="mis. gunakan hanya untuk rapat internal"></div>
            <div class="wide oas-task-actions"><button class="btn-sm primary" name="action" value="approve">Setujui &amp; buat laporan</button><button class="btn-sm danger" name="action" value="reject" onclick="return confirm('Tolak permintaan ini?')">Tolak</button></div></form></article>
<?php endforeach; ?></div>
<?php endif; ?>

<?php if (!$mgmt): ?>
<details class="card oas-create" <?= !$mine ? 'open' : '' ?>><summary><b>+ Minta laporan bulanan</b></summary>
    <form method="post" class="oas-form"><?= csrf_field() ?><input type="hidden" name="action" value="request">
        <div><label for="rm">Bulan laporan</label><select id="rm" name="m"><?php foreach ($options as $v => $l): ?><option value="<?= e(date('Y-m', strtotime($v))) ?>" <?= $v === date('Y-m-01', strtotime('first day of last month')) ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="wide"><label for="rp">Keperluan</label><textarea id="rp" name="purpose" rows="3" required minlength="10" maxlength="300" placeholder="mis. bahan rapat evaluasi stok dengan supplier"></textarea></div>
        <div class="wide"><button class="btn-sm primary">Kirim permintaan</button></div></form></details>
<?php endif; ?>

<h2 class="oas-h2"><?= $mgmt ? 'Permintaan saya' : 'Permintaan saya' ?> (<?= count($mine) ?>)</h2>
<?php if (!$mine): ?><div class="card muted" style="padding:20px"><?= $mgmt ? 'Manager dan admin dapat membuka laporan langsung di menu Laporan bulanan.' : 'Belum ada permintaan.' ?></div><?php else: ?>
<div class="card" style="padding:0;overflow:hidden"><div class="table-wrap"><table class="eis-stack oas-table"><thead><tr><th>Bulan</th><th>Keperluan</th><th>Status</th><th>Keputusan</th><th></th></tr></thead><tbody>
<?php foreach ($mine as $r): ?><tr><td data-label="Bulan"><b><?= e(mis_report_month_label($r['period_month'])) ?></b><br><small class="muted"><?= e(time_ago($r['created_at'])) ?></small></td><td data-label="Keperluan"><?= e($r['purpose']) ?></td><td data-label="Status"><?= badge($r['status'], $sLabel[$r['status']]) ?></td>
    <td data-label="Keputusan"><?= $r['decider'] ? e($r['decider']) . ($r['decision_note'] ? ': ' . e($r['decision_note']) : '') : '-' ?></td>
    <td class="oas-act"><?php if ($r['status'] === 'approved' && $r['report_id']): ?><a class="btn-sm primary" href="mis_monthly.php?snap=<?= (int)$r['report_id'] ?>">Buka laporan</a>
        <?php elseif ($r['status'] === 'pending'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn-sm" onclick="return confirm('Batalkan permintaan?')">Batalkan</button></form><?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div></div><?php endif; ?>

<?php if ($mgmt && $hist): ?>
<h2 class="oas-h2" style="margin-top:24px">Riwayat keputusan</h2>
<div class="card" style="padding:0;overflow:hidden"><div class="table-wrap"><table class="eis-stack oas-table"><thead><tr><th>Bulan</th><th>Pemohon</th><th>Status</th><th>Diputuskan</th><th>Catatan</th><th></th></tr></thead><tbody>
<?php foreach ($hist as $r): ?><tr><td data-label="Bulan"><?= e(mis_report_month_label($r['period_month'])) ?></td><td data-label="Pemohon"><?= e($r['requester']) ?></td><td data-label="Status"><?= badge($r['status'], $sLabel[$r['status']]) ?></td><td data-label="Diputuskan"><?= e($r['decider'] ?: '-') ?> · <?= e(fmt_dt($r['decided_at'])) ?></td><td data-label="Catatan"><?= e($r['decision_note'] ?: '-') ?></td><td><?php if ($r['report_id']): ?><a class="btn-sm" href="mis_monthly.php?snap=<?= (int)$r['report_id'] ?>">Laporan</a><?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div></div><?php endif; ?>
<?php include __DIR__ . '/layout_bottom.php'; ?>
