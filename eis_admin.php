<?php
require_once __DIR__ . '/db_eis.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/eis_etl.php';
require_once __DIR__ . '/eis_engine.php';
$user = need_role($pdo, ['admin']);
$eis = $pdoEis ?? null;
if (!$eis) { go('eis_dashboard.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $mode = in_array($_POST['mode'] ?? '', ['all', 'etl', 'kpi', 'es'], true) ? $_POST['mode'] : 'all';
    @set_time_limit(300);
    $res = eis_run_pipeline($eis, ['mode' => $mode, 'full' => !empty($_POST['full']), 'force' => !empty($_POST['force']), 'trigger' => 'manual']);
    eis_log_access($eis, (int)$user['id'], null, null, 'pipeline_' . $mode);
    if (!empty($res['error'])) { flash('error', $res['error']); }
    else { flash('success', 'Pipeline selesai (' . $mode . ').'); }
    go('eis_admin.php');
}

$jobs = $eis->query("SELECT j.*, r.status AS last_status, r.started_at AS last_start, r.finished_at AS last_end, r.rows_read, r.rows_written, r.rows_rejected, r.error_message
    FROM eis_etl_jobs j LEFT JOIN eis_etl_runs r ON r.id = (SELECT MAX(id) FROM eis_etl_runs WHERE job_id = j.id) ORDER BY j.run_order, j.id")->fetchAll();
$dq = $eis->query("SELECT d.rule_code, d.description, d.severity, d.tolerance, x.violations, x.status, x.checked_at FROM eis_dq_rules d
    LEFT JOIN eis_dq_results x ON x.id = (SELECT MAX(id) FROM eis_dq_results WHERE rule_id = d.id) WHERE d.is_active = 1 ORDER BY d.id")->fetchAll();
$runs = $eis->query("SELECT r.*, j.job_code FROM eis_etl_runs r JOIN eis_etl_jobs j ON j.id = r.job_id ORDER BY r.id DESC LIMIT 25")->fetchAll();
$tables = $eis->query("SELECT table_name t, table_rows n FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND (table_name LIKE 'dim\\_%' OR table_name LIKE 'fact\\_%' OR table_name = 'eis_kpi_snapshots') ORDER BY table_name")->fetchAll();
$pill = ['success' => 'success', 'pass' => 'success', 'partial' => 'warning', 'running' => 'warning', 'failed' => 'danger', 'fail' => 'danger'];
$pageTitle = 'Pipeline data EIS';
include __DIR__ . '/layout_top.php';
?>
<header class="page-header"><div><div class="eyebrow">EIS / ADMIN</div><h1>Pipeline data & kualitas data</h1><p class="muted">Pemuatan inkremental dari TPS/OAS/KMS/ES ke data mart, perhitungan KPI, dan pemeriksaan kualitas data. Jadwal produksi: <code>php eis_cron.php all</code>.</p></div></header>

<section class="panel-card"><div class="panel-heading"><div><h2>Jalankan sekarang</h2><p>Proses memakai kunci tunggal; bila pipeline lain sedang berjalan, permintaan ditolak.</p></div></div>
<form method="post" class="eis-form-inline"><?= csrf_field() ?>
<div><label for="mode">Cakupan</label><select id="mode" name="mode"><option value="all">Semua (ETL + KPI + peringatan)</option><option value="etl">ETL + kualitas data</option><option value="kpi">KPI + peringatan + ringkasan</option><option value="es">Snapshot pakar + peringatan</option></select></div>
<div style="flex:0 0 auto"><label><input type="checkbox" name="full" value="1" style="width:auto"> Muat ulang penuh</label></div>
<div style="flex:0 0 auto"><label><input type="checkbox" name="force" value="1" style="width:auto"> Hitung ulang periode lama</label></div>
<button class="btn primary" type="submit" style="margin:0" onclick="this.textContent='Memproses…'">Jalankan</button></form></section>

<section class="mis-layout-main">
<article class="panel-card"><div class="panel-heading"><div><h2>Status job</h2></div></div><div class="table-wrap"><table class="data-table"><thead><tr><th>Job</th><th>Tipe</th><th>Terakhir</th><th>Status</th><th class="num">Baca</th><th class="num">Tulis</th></tr></thead><tbody>
<?php foreach ($jobs as $j): ?><tr><td><strong><?= e($j['job_code']) ?></strong><span class="table-secondary"><?= e($j['description']) ?></span><?php if ($j['error_message']): ?><span class="table-secondary" style="color:#c6003b"><?= e(mb_strimwidth($j['error_message'], 0, 160, '…')) ?></span><?php endif; ?></td>
<td><?= e($j['load_type']) ?></td><td><?= e(fmt_dt($j['last_end'] ?? $j['last_start'])) ?></td><td><?php if ($j['last_status']): ?><span class="status-pill <?= e($pill[$j['last_status']] ?? 'neutral') ?>"><?= e($j['last_status']) ?></span><?php else: ?>—<?php endif; ?></td>
<td class="num"><?= number_format((int)$j['rows_read'], 0, ',', '.') ?></td><td class="num"><?= number_format((int)$j['rows_written'], 0, ',', '.') ?></td></tr><?php endforeach; ?></tbody></table></div></article>
<article class="panel-card"><div class="panel-heading"><div><h2>Ukuran tabel</h2><p>Perkiraan jumlah baris.</p></div></div><div class="mis-simple-list"><?php foreach ($tables as $t): ?><div><strong><?= e($t['t']) ?></strong><b style="color:var(--ink);font-size:12px"><?= number_format((int)$t['n'], 0, ',', '.') ?></b></div><?php endforeach; ?></div></article>
</section>

<article class="panel-card"><div class="panel-heading"><div><h2>Kualitas data</h2><p>Aturan SQL: pelanggaran ≤ toleransi dianggap lulus. Kegagalan memunculkan peringatan.</p></div></div><div class="table-wrap"><table class="data-table"><thead><tr><th>Aturan</th><th>Tingkat</th><th class="num">Pelanggaran</th><th class="num">Toleransi</th><th>Status</th><th>Dicek</th></tr></thead><tbody>
<?php foreach ($dq as $d): ?><tr><td><strong><?= e($d['rule_code']) ?></strong><span class="table-secondary"><?= e($d['description']) ?></span></td><td><span class="sev <?= e(eis_severity_tone($d['severity'])) ?>"><?= e($d['severity']) ?></span></td>
<td class="num"><?= $d['violations'] === null ? '—' : number_format((float)$d['violations'], 0, ',', '.') ?></td><td class="num"><?= number_format((float)$d['tolerance'], 0, ',', '.') ?></td><td><?php if ($d['status']): ?><span class="status-pill <?= e($pill[$d['status']]) ?>"><?= $d['status'] === 'pass' ? 'lulus' : 'gagal' ?></span><?php else: ?>—<?php endif; ?></td><td><?= e(fmt_dt($d['checked_at'])) ?></td></tr><?php endforeach; ?></tbody></table></div></article>

<article class="panel-card"><div class="panel-heading"><div><h2>Riwayat eksekusi</h2><p>25 terakhir.</p></div></div><div class="table-wrap"><table class="data-table"><thead><tr><th>#</th><th>Job</th><th>Mulai</th><th>Selesai</th><th>Pemicu</th><th>Status</th><th class="num">Tulis</th></tr></thead><tbody>
<?php foreach ($runs as $r): ?><tr><td><?= (int)$r['id'] ?></td><td><?= e($r['job_code']) ?></td><td><?= e(fmt_dt($r['started_at'])) ?></td><td><?= e(fmt_dt($r['finished_at'])) ?></td><td><?= e($r['triggered_by']) ?></td><td><span class="status-pill <?= e($pill[$r['status']] ?? 'neutral') ?>"><?= e($r['status']) ?></span></td><td class="num"><?= number_format((int)$r['rows_written'], 0, ',', '.') ?></td></tr><?php endforeach; ?></tbody></table></div></article>
<?php include __DIR__ . '/layout_bottom.php'; ?>
