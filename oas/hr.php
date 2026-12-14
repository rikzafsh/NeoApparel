<?php
defined('OAS') || exit;
$sec = ($_GET['s'] ?? 'attendance') === 'leave' ? 'leave' : 'attendance';
$year = (int)date('Y');
$onLeave = oas_on_leave_today($pdo, $uid);
$pendLeave = $mgmt ? (int)$pdo->query("SELECT COUNT(*) FROM leave_requests WHERE status='pending' AND user_id <> " . (int)$uid)->fetchColumn() : 0;
$self = oas_url(['tab' => 'hr', 's' => $sec === 'leave' ? 'leave' : null]);
?>
<div class="chips"><a class="chip <?= $sec === 'attendance' ? 'on' : '' ?>" href="office.php?tab=hr">Absensi</a><a class="chip <?= $sec === 'leave' ? 'on' : '' ?>" href="office.php?tab=hr&amp;s=leave">Cuti<?= $pendLeave ? ' (' . $pendLeave . ')' : '' ?></a></div>

<?php if ($sec === 'attendance'):
    $t = $pdo->prepare('SELECT * FROM attendance WHERE user_id = ? AND work_date = CURDATE()'); $t->execute([$uid]); $today = $t->fetch();
    $h = $pdo->prepare('SELECT * FROM attendance WHERE user_id = ? ORDER BY work_date DESC LIMIT 14'); $h->execute([$uid]); $hist = $h->fetchAll();
?>
<div class="card oas-clock">
    <div><span class="muted">Hari ini · <?= e(date('d M Y')) ?></span>
        <h2 style="margin:4px 0"><?= $onLeave ? 'Anda sedang cuti' : ($today ? ($today['clock_out'] ? 'Selesai bekerja' : 'Sedang bekerja') : 'Belum absen masuk') ?></h2>
        <?php if ($today): ?><p class="oas-meta" style="margin:0">Masuk <b><?= e(substr($today['clock_in'], 11, 5)) ?></b><?= oas_is_late($today['clock_in']) ? ' <span class="status-pill danger">Terlambat</span>' : '' ?><?= $today['clock_out'] ? ' · Pulang <b>' . e(substr($today['clock_out'], 11, 5)) . '</b> · ' . e(oas_duration($today['clock_in'], $today['clock_out'])) : '' ?></p><?php endif; ?>
        <p class="muted" style="margin:6px 0 0;font-size:12.5px">Jam masuk <?= e(OAS_WORK_START) ?> (toleransi <?= (int)OAS_LATE_GRACE_MIN ?> menit).</p></div>
    <div>
    <?php if (!$onLeave && !$today): ?>
        <form method="post" class="oas-row-form"><?= csrf_field() ?><input type="hidden" name="action" value="att_in"><input type="hidden" name="back" value="<?= e($self) ?>"><input name="note" maxlength="200" placeholder="Catatan (opsional)" aria-label="Catatan"><button class="btn-sm primary">Absen masuk</button></form>
    <?php elseif ($today && !$today['clock_out']): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="att_out"><input type="hidden" name="back" value="<?= e($self) ?>"><button class="btn-sm primary">Absen pulang</button></form>
    <?php endif; ?>
    </div>
</div>

<h2 class="oas-h2" style="margin-top:20px">Riwayat 14 hari terakhir</h2>
<div class="card" style="padding:0;overflow:hidden"><?php if (!$hist): ?><div style="padding:24px" class="muted">Belum ada catatan absensi.</div><?php else: ?>
<div class="table-wrap"><table class="eis-stack oas-table"><thead><tr><th>Tanggal</th><th>Masuk</th><th>Pulang</th><th>Durasi</th><th>Catatan</th></tr></thead><tbody>
<?php foreach ($hist as $r): ?><tr><td data-label="Tanggal"><?= e(date('D, d M', strtotime($r['work_date']))) ?></td><td data-label="Masuk"><?= e(substr($r['clock_in'], 11, 5)) ?> <?= oas_is_late($r['clock_in']) ? '<span class="status-pill danger">Terlambat</span>' : '' ?></td><td data-label="Pulang"><?= $r['clock_out'] ? e(substr($r['clock_out'], 11, 5)) : '<span class="muted">belum</span>' ?></td><td data-label="Durasi"><?= e(oas_duration($r['clock_in'], $r['clock_out'])) ?></td><td data-label="Catatan"><?= e($r['note'] ?: '-') ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?></div>

<?php if ($mgmt):
    $staff = oas_staff_users($pdo);
    $att = []; foreach ($pdo->query('SELECT * FROM attendance WHERE work_date = CURDATE()')->fetchAll() as $r) { $att[(int)$r['user_id']] = $r; }
    $lv = []; foreach ($pdo->query("SELECT user_id FROM leave_requests WHERE status='approved' AND CURDATE() BETWEEN start_date AND end_date")->fetchAll(PDO::FETCH_COLUMN) as $x) { $lv[(int)$x] = true; }
    $present = 0; $late = 0; $away = 0;
    foreach ($staff as $x) { $i = (int)$x['id']; if (isset($lv[$i])) { $away++; } elseif (isset($att[$i])) { $present++; if (oas_is_late($att[$i]['clock_in'])) { $late++; } } }
    $m = preg_match('~^\d{4}-(0[1-9]|1[0-2])$~', (string)($_GET['m'] ?? '')) ? (string)$_GET['m'] : date('Y-m');
    $sum = $pdo->prepare("SELECT user_id, COUNT(*) days, SUM(TIME(clock_in) > ADDTIME(?, SEC_TO_TIME(? * 60))) late, AVG(TIMESTAMPDIFF(MINUTE, clock_in, clock_out)) avg_min FROM attendance WHERE work_date BETWEEN ? AND LAST_DAY(?) GROUP BY user_id");
    $sum->execute([OAS_WORK_START, OAS_LATE_GRACE_MIN, $m . '-01', $m . '-01']); $sumBy = []; foreach ($sum->fetchAll() as $r) { $sumBy[(int)$r['user_id']] = $r; }
    $lvm = $pdo->prepare("SELECT user_id, COALESCE(SUM(days),0) d FROM leave_requests WHERE status='approved' AND start_date BETWEEN ? AND LAST_DAY(?) GROUP BY user_id"); $lvm->execute([$m . '-01', $m . '-01']); $lvBy = []; foreach ($lvm->fetchAll() as $r) { $lvBy[(int)$r['user_id']] = (int)$r['d']; }
?>
<h2 class="oas-h2" style="margin-top:24px">Kehadiran hari ini</h2>
<p class="oas-meta" style="margin-top:0"><b><?= $present ?></b> hadir (<?= $late ?> terlambat) · <b><?= $away ?></b> cuti · <b><?= count($staff) - $present - $away ?></b> belum absen · dari <?= count($staff) ?> pegawai</p>
<div class="card" style="padding:0;overflow:hidden"><div class="table-wrap"><table class="eis-stack oas-table"><thead><tr><th>Pegawai</th><th>Status</th><th>Masuk</th><th>Pulang</th></tr></thead><tbody>
<?php foreach ($staff as $x): $i = (int)$x['id']; $r = $att[$i] ?? null; ?>
    <tr><td data-label="Pegawai"><?= e($x['name']) ?> <small class="muted"><?= e($x['roles']) ?></small></td>
        <td data-label="Status"><?= isset($lv[$i]) ? '<span class="status-pill info">Cuti</span>' : ($r ? ($r['clock_out'] ? '<span class="status-pill success">Pulang</span>' : '<span class="status-pill success">Hadir</span>') : '<span class="status-pill neutral">Belum absen</span>') ?><?= $r && oas_is_late($r['clock_in']) ? ' <span class="status-pill danger">Terlambat</span>' : '' ?></td>
        <td data-label="Masuk"><?= $r ? e(substr($r['clock_in'], 11, 5)) : '-' ?></td><td data-label="Pulang"><?= $r && $r['clock_out'] ? e(substr($r['clock_out'], 11, 5)) : '-' ?></td></tr>
<?php endforeach; ?></tbody></table></div></div>

<h2 class="oas-h2" style="margin-top:24px">Rekap bulanan</h2>
<form method="get" class="card oas-filter"><input type="hidden" name="tab" value="hr"><div><label for="hm">Bulan</label><input id="hm" type="month" name="m" value="<?= e($m) ?>"></div><button class="btn-sm primary">Tampilkan</button></form>
<div class="card" style="padding:0;overflow:hidden"><div class="table-wrap"><table class="eis-stack oas-table"><thead><tr><th>Pegawai</th><th>Hari hadir</th><th>Terlambat</th><th>Rata-rata durasi</th><th>Hari cuti</th></tr></thead><tbody>
<?php foreach ($staff as $x): $i = (int)$x['id']; $r = $sumBy[$i] ?? null; ?>
    <tr><td data-label="Pegawai"><?= e($x['name']) ?></td><td data-label="Hari hadir"><?= $r ? (int)$r['days'] : 0 ?></td><td data-label="Terlambat"><?= $r ? (int)$r['late'] : 0 ?></td><td data-label="Rata-rata durasi"><?= $r && $r['avg_min'] !== null ? intdiv((int)$r['avg_min'], 60) . ' j ' . ((int)$r['avg_min'] % 60) . ' m' : '-' ?></td><td data-label="Hari cuti"><?= $lvBy[$i] ?? 0 ?></td></tr>
<?php endforeach; ?></tbody></table></div></div>
<?php endif; ?>

<?php else:
    $used = oas_leave_used($pdo, $uid, $year); $left = max(0, OAS_LEAVE_QUOTA - $used);
    $mine = $pdo->prepare('SELECT l.*, d.name decider FROM leave_requests l LEFT JOIN users d ON d.id = l.decided_by WHERE l.user_id = ? ORDER BY l.start_date DESC, l.id DESC LIMIT 30'); $mine->execute([$uid]); $mine = $mine->fetchAll();
    $pend = $mgmt ? $pdo->query("SELECT l.*, u.name uname FROM leave_requests l JOIN users u ON u.id = l.user_id WHERE l.status = 'pending' AND l.user_id <> " . (int)$uid . " ORDER BY l.start_date")->fetchAll() : [];
    $recent = $mgmt ? $pdo->query("SELECT l.*, u.name uname, d.name decider FROM leave_requests l JOIN users u ON u.id = l.user_id LEFT JOIN users d ON d.id = l.decided_by WHERE l.status IN ('approved','rejected') ORDER BY l.decided_at DESC, l.id DESC LIMIT 15")->fetchAll() : [];
    $rng = fn($r) => date('d M', strtotime($r['start_date'])) . ($r['start_date'] === $r['end_date'] ? '' : ' – ' . date('d M', strtotime($r['end_date']))) . ' ' . date('Y', strtotime($r['end_date']));
?>
<div class="oas-kpis" style="margin-bottom:16px">
    <div class="oas-kpi"><span>Jatah cuti <?= $year ?></span><b><?= OAS_LEAVE_QUOTA ?></b><small>hari kerja per tahun</small></div>
    <div class="oas-kpi"><span>Terpakai / diajukan</span><b><?= $used ?></b><small>disetujui + menunggu</small></div>
    <div class="oas-kpi <?= $left <= 2 ? 'warn' : '' ?>"><span>Sisa</span><b><?= $left ?></b><small>hari</small></div>
</div>
<?php if ($mgmt): ?>
<h2 class="oas-h2">Menunggu keputusan (<?= count($pend) ?>)</h2>
<?php if (!$pend): ?><div class="card muted" style="padding:20px">Tidak ada pengajuan yang menunggu.</div><?php endif; ?>
<div class="oas-tasks">
<?php foreach ($pend as $r): ?>
    <article class="card oas-task"><div class="oas-task-head"><h3><?= e($r['uname']) ?></h3><span class="status-pill warning"><?= e(OAS_LEAVE_KINDS[$r['kind']]) ?></span></div>
        <p class="oas-meta"><?= e($rng($r)) ?> · <b><?= (int)$r['days'] ?></b> hari kerja · diajukan <?= e(time_ago($r['created_at'])) ?></p>
        <?php if ($r['reason']): ?><p class="oas-task-desc"><?= nl2br(e($r['reason'])) ?></p><?php endif; ?>
        <form method="post" class="oas-form"><?= csrf_field() ?><input type="hidden" name="action" value="leave_decide"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>">
            <div class="wide"><label>Catatan (wajib jika menolak)</label><input name="note" maxlength="300"></div>
            <div class="wide oas-task-actions"><button class="btn-sm primary" name="status" value="approved">Setujui</button><button class="btn-sm danger" name="status" value="rejected" onclick="return confirm('Tolak pengajuan ini?')">Tolak</button></div></form></article>
<?php endforeach; ?>
</div>
<?php endif; ?>

<details class="card oas-create" <?= !$mine ? 'open' : '' ?> style="margin-top:16px"><summary><b>+ Ajukan cuti / izin</b></summary>
    <form method="post" class="oas-form"><?= csrf_field() ?><input type="hidden" name="action" value="leave_request"><input type="hidden" name="back" value="<?= e($self) ?>">
        <div><label for="lk">Jenis</label><select id="lk" name="kind"><?php foreach (OAS_LEAVE_KINDS as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div><label for="ls">Mulai</label><input id="ls" type="date" name="start_date" required value="<?= e(date('Y-m-d', strtotime('+1 day'))) ?>"></div>
        <div><label for="le">Selesai</label><input id="le" type="date" name="end_date" required value="<?= e(date('Y-m-d', strtotime('+1 day'))) ?>"></div>
        <div class="wide"><label for="lr">Alasan (wajib untuk sakit/lainnya)</label><textarea id="lr" name="reason" rows="2" maxlength="300"></textarea></div>
        <div class="wide"><button class="btn-sm primary">Kirim pengajuan</button> <small class="muted">Hanya hari kerja (Sen–Jum) yang dihitung. Cuti tahunan memotong jatah.</small></div></form></details>

<h2 class="oas-h2" style="margin-top:20px">Pengajuan saya</h2>
<div class="card" style="padding:0;overflow:hidden"><?php if (!$mine): ?><div style="padding:24px" class="muted">Belum ada pengajuan.</div><?php else: ?>
<div class="table-wrap"><table class="eis-stack oas-table"><thead><tr><th>Tanggal</th><th>Jenis</th><th>Hari</th><th>Status</th><th>Catatan</th><th></th></tr></thead><tbody>
<?php foreach ($mine as $r): $canCancel = $r['status'] === 'pending' || ($r['status'] === 'approved' && $r['start_date'] > date('Y-m-d')); ?>
    <tr><td data-label="Tanggal"><?= e($rng($r)) ?></td><td data-label="Jenis"><?= e(OAS_LEAVE_KINDS[$r['kind']]) ?></td><td data-label="Hari"><?= (int)$r['days'] ?></td><td data-label="Status"><?= badge($r['status']) ?></td>
        <td data-label="Catatan"><?= e($r['decision_note'] ?: ($r['decider'] ? 'oleh ' . $r['decider'] : '-')) ?></td>
        <td><?php if ($canCancel): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="leave_cancel"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>"><button class="btn-sm" onclick="return confirm('Batalkan pengajuan ini?')">Batalkan</button></form><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div><?php endif; ?></div>

<?php if ($mgmt && $recent): ?>
<h2 class="oas-h2" style="margin-top:24px">Keputusan terbaru</h2>
<div class="card" style="padding:0;overflow:hidden"><div class="table-wrap"><table class="eis-stack oas-table"><thead><tr><th>Pegawai</th><th>Tanggal</th><th>Jenis</th><th>Hari</th><th>Keputusan</th><th>Oleh</th></tr></thead><tbody>
<?php foreach ($recent as $r): ?><tr><td data-label="Pegawai"><?= e($r['uname']) ?></td><td data-label="Tanggal"><?= e($rng($r)) ?></td><td data-label="Jenis"><?= e(OAS_LEAVE_KINDS[$r['kind']]) ?></td><td data-label="Hari"><?= (int)$r['days'] ?></td><td data-label="Keputusan"><?= badge($r['status']) ?></td><td data-label="Oleh"><?= e($r['decider'] ?: '-') ?></td></tr><?php endforeach; ?>
</tbody></table></div></div>
<?php endif; ?>
<?php endif; ?>
