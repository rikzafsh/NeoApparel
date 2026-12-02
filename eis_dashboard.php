<?php
require_once __DIR__ . '/db_eis.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/eis_widgets.php';
$user = need_role($pdo, ['staff', 'manager', 'admin']);
$eis = $pdoEis ?? null;

if (!$eis) {
    $pageTitle = 'Dashboard Eksekutif';
    include __DIR__ . '/layout_top.php';
    echo '<header class="page-header"><div><div class="eyebrow">EIS</div><h1>Dashboard Eksekutif</h1></div></header>'
        . '<div class="alert error">Basis data EIS belum tersedia. Impor <code>sql/install_eis.sql</code>, lalu jalankan <code>php eis_cron.php all --full</code>.</div>';
    include __DIR__ . '/layout_bottom.php';
    exit;
}

$roles = $_SESSION['roles'] ?? [];
$dashboards = eis_user_dashboards($eis, $roles);
$byCode = [];
foreach ($dashboards as $d) { $byCode[$d['code']] = $d; }
$cur = $byCode[$_GET['d'] ?? ''] ?? null;
if (!$cur) {
    foreach ($dashboards as $d) { if ($d['is_default']) { $cur = $d; break; } }
    $cur = $cur ?? ($dashboards[0] ?? null);
}

$type = isset(EIS_PERIOD_TYPES[$_GET['pt'] ?? '']) ? $_GET['pt'] : 'month';
$latest = eis_latest_period($eis, $type);
$start = isset($_GET['ps']) && eis_valid_date((string)$_GET['ps']) ? eis_period_bounds($type, $_GET['ps'])[0] : ($latest ?? eis_period_bounds($type, date('Y-m-d'))[0]);
[$start, $end] = eis_period_bounds($type, $start);
$running = eis_period_running($end);
$prevStart = eis_period_shift($type, $start, -1);
$nextStart = eis_period_shift($type, $start, 1);
$hasNext = $latest !== null && $nextStart <= $latest;

$kpis = eis_kpis($eis);
$byId = [];
foreach ($kpis as $k) { $byId[(int)$k['id']] = $k; }
$snaps = eis_snapshots_for_period($eis, $type, $start);
$ctx = ['eis' => $eis, 'pdo' => $pdo, 'kpis' => $kpis, 'byId' => $byId, 'snaps' => $snaps, 'type' => $type, 'start' => $start, 'end' => $end, 'running' => $running];

if ($cur) { eis_log_access($eis, (int)$user['id'], (int)$cur['id'], null); }
$widgets = [];
if ($cur) {
    $st = $eis->prepare('SELECT * FROM eis_dashboard_widgets WHERE dashboard_id = ? ORDER BY row_no, col_no, sort_order, id');
    $st->execute([$cur['id']]);
    $widgets = $st->fetchAll();
}
$freshness = $eis->query("SELECT MAX(finished_at) FROM eis_etl_runs WHERE status = 'success'")->fetchColumn();

$q = static fn(array $over = []) => 'eis_dashboard.php?' . http_build_query(array_merge(['d' => $cur['code'] ?? '', 'pt' => $type, 'ps' => $start], $over));
$pageTitle = 'Dashboard Eksekutif';
include __DIR__ . '/layout_top.php';
?>
<header class="page-header"><div><div class="eyebrow">EIS / <?= e($cur['code'] ?? 'DASHBOARD') ?></div><h1><?= e($cur['title'] ?? 'Dashboard Eksekutif') ?></h1><p class="muted"><?= e($cur['description'] ?? 'Indikator kinerja utama Neo Apparel.') ?></p></div>
<div class="page-actions"><?php if (has_any(['manager', 'admin'])): ?><a class="btn ghost" href="eis_alerts.php">Peringatan</a><a class="btn ghost" href="eis_strategy.php">Strategi</a><?php endif; ?><?php if (has_role('admin')): ?><a class="btn ghost" href="eis_admin.php">Pipeline data</a><?php endif; ?></div></header>

<?php if (count($dashboards) > 1): ?><nav class="eis-tabs"><?php foreach ($dashboards as $d): ?><a href="<?= e($q(['d' => $d['code']])) ?>" class="<?= $cur && $d['id'] === $cur['id'] ? 'active' : '' ?>"><?= e($d['title']) ?></a><?php endforeach; ?></nav><?php endif; ?>

<section class="eis-period-bar">
  <div class="eis-period-nav"><a href="<?= e($q(['ps' => $prevStart])) ?>" aria-label="Periode sebelumnya">‹</a><strong><?= e(eis_period_label($type, $start)) ?></strong><a href="<?= e($q(['ps' => $nextStart])) ?>" class="<?= $hasNext ? '' : 'off' ?>" aria-label="Periode berikutnya">›</a>
    <?php if ($running): ?><span class="eis-pill run">berjalan</span><?php endif; ?></div>
  <div class="eis-tabs" style="margin:0"><?php foreach (['week' => 'Minggu', 'month' => 'Bulan', 'quarter' => 'Kuartal', 'year' => 'Tahun'] as $t => $lbl): ?><a href="<?= e($q(['pt' => $t, 'ps' => ''])) ?>" class="<?= $t === $type ? 'active' : '' ?>"><?= e($lbl) ?></a><?php endforeach; ?></div>
  <small class="muted">Data diperbarui: <?= e(fmt_dt($freshness ?: null)) ?></small>
</section>

<?php if (!$snaps): ?>
  <div class="eis-note">Belum ada data KPI untuk periode ini. Jalankan <code>php eis_cron.php all</code> atau buka halaman Pipeline data.</div>
<?php endif; ?>
<?php if (!$cur): ?>
  <div class="alert error">Tidak ada dashboard yang dapat diakses oleh peran Anda.</div>
<?php else: ?>
<section class="eis-grid">
<?php foreach ($widgets as $w):
    $html = eis_widget_render($w, $ctx);
    if ($html === '') { continue; }
    $span = max(2, min(12, (int)$w['col_span'])); ?>
  <div style="grid-column:span <?= $span ?>;display:flex;flex-direction:column"><?= str_replace('class="panel-card"', 'class="panel-card" style="flex:1;margin:0"', $html) ?></div>
<?php endforeach; ?>
</section>
<?php endif; ?>
<?php include __DIR__ . '/layout_bottom.php'; ?>
