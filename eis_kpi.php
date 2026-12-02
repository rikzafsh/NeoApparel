<?php
require_once __DIR__ . '/db_eis.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/eis_widgets.php';
$user = need_role($pdo, ['staff', 'manager', 'admin']);
$eis = $pdoEis ?? null;
if (!$eis) { go('eis_dashboard.php'); }

$st = $eis->prepare('SELECT k.*, p.name AS perspective_name FROM eis_kpi_definitions k JOIN eis_perspectives p ON p.id = k.perspective_id WHERE k.code = ? AND k.is_active = 1');
$st->execute([(string)($_GET['code'] ?? '')]);
$k = $st->fetch();
if (!$k) { render_error_page(404, 'KPI tidak ditemukan', 'Kode KPI yang diminta tidak tersedia.'); }

$type = isset(EIS_PERIOD_TYPES[$_GET['pt'] ?? '']) ? $_GET['pt'] : 'month';
$anchor = isset($_GET['ps']) && eis_valid_date((string)$_GET['ps']) ? $_GET['ps'] : (eis_latest_period($eis, $type) ?? date('Y-m-d'));
[$start, $end] = eis_period_bounds($type, $anchor);
$canNote = has_any(['manager', 'admin']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    if (!$canNote) { http_response_code(403); render_error_page(403, 'Akses ditolak', 'Hanya manager/admin yang dapat menambah catatan.'); }
    $note = trim((string)($_POST['note'] ?? ''));
    $date = (string)($_POST['annotation_date'] ?? '');
    $vis = ($_POST['visibility'] ?? '') === 'all_staff' ? 'all_staff' : 'management';
    if ($note === '' || mb_strlen($note) > 500 || !eis_valid_date($date)) { flash('error', 'Catatan wajib diisi (maks. 500 karakter) dengan tanggal valid.'); }
    else {
        $eis->prepare('INSERT INTO eis_annotations (kpi_id, annotation_date, note, visibility, created_by_user_id) VALUES (?,?,?,?,?)')->execute([$k['id'], $date, $note, $vis, $user['id']]);
        eis_log_access($eis, (int)$user['id'], null, (int)$k['id'], 'annotate');
        flash('success', 'Catatan ditambahkan.');
    }
    go('eis_kpi.php?' . http_build_query(['code' => $k['code'], 'pt' => $type, 'ps' => $start]));
}

eis_log_access($eis, (int)$user['id'], null, (int)$k['id']);
$ss = $eis->prepare("SELECT * FROM eis_kpi_snapshots WHERE kpi_id = ? AND period_type = ? AND period_start = ? AND slice_type = 'all' AND slice_key = ''");
$ss->execute([$k['id'], $type, $start]);
$s = $ss->fetch() ?: null;

$tr = $eis->prepare("SELECT * FROM eis_kpi_snapshots WHERE kpi_id = ? AND period_type = ? AND slice_type = 'all' AND slice_key = '' AND period_start <= ? ORDER BY period_start DESC LIMIT 12");
$tr->execute([$k['id'], $type, $start]);
$trend = array_reverse($tr->fetchAll());
$pts = [];
foreach ($trend as $r) { if ($r['actual_value'] !== null) { $pts[] = [eis_short_label($type, $r['period_start']), (float)$r['actual_value'], $r['target_value'] !== null ? (float)$r['target_value'] : null]; } }

$ms = eis_period_bounds('month', $start)[0];
$sl = $eis->prepare("SELECT slice_type, slice_key, actual_value FROM eis_kpi_snapshots WHERE kpi_id = ? AND period_type = 'month' AND period_start = ? AND slice_type <> 'all' AND actual_value IS NOT NULL ORDER BY slice_type, actual_value DESC");
$sl->execute([$k['id'], $ms]);
$slices = [];
foreach ($sl->fetchAll() as $r) { $slices[$r['slice_type']][] = ['k' => $r['slice_key'], 'v' => $r['actual_value']]; }

$an = $eis->prepare("SELECT a.*, u.name FROM eis_annotations a LEFT JOIN `" . str_replace('`', '', (string)neo_config('db_name')) . "`.users u ON u.id = a.created_by_user_id
    WHERE (a.kpi_id = ? OR a.kpi_id IS NULL) AND a.annotation_date BETWEEN ? AND ? " . ($canNote ? '' : "AND a.visibility = 'all_staff'") . ' ORDER BY a.annotation_date DESC LIMIT 20');
$an->execute([$k['id'], date('Y-m-d', strtotime("$start -60 days")), date('Y-m-d', strtotime("$end +30 days"))]);
$notes = $an->fetchAll();

$ob = $eis->prepare('SELECT o.code, o.title FROM eis_objective_kpis ok JOIN eis_objectives o ON o.id = ok.objective_id WHERE ok.kpi_id = ?');
$ob->execute([$k['id']]);
$objs = $ob->fetchAll();

$self = static fn(array $o = []) => 'eis_kpi.php?' . http_build_query(array_merge(['code' => $k['code'], 'pt' => $type, 'ps' => $start], $o));
$status = $s['status'] ?? 'none';
$sliceNames = ['category' => 'Kategori', 'province' => 'Provinsi', 'supplier' => 'Supplier', 'channel' => 'Kanal', 'payment_method' => 'Metode bayar'];
$pageTitle = $k['name'];
include __DIR__ . '/layout_top.php';
?>
<a class="back-link" href="eis_dashboard.php">← Dashboard eksekutif</a>
<header class="page-header"><div><div class="eyebrow"><?= e($k['perspective_name']) ?> / <?= e($k['code']) ?></div><h1><?= eis_rag($status) ?> <?= e($k['name']) ?></h1><p class="muted"><?= e($k['description'] ?? '') ?></p></div>
<div class="eis-period-nav"><a href="<?= e($self(['ps' => eis_period_shift($type, $start, -1)])) ?>">‹</a><strong><?= e(eis_period_label($type, $start)) ?></strong><a href="<?= e($self(['ps' => eis_period_shift($type, $start, 1)])) ?>" class="<?= $start >= (eis_latest_period($eis, $type) ?? $start) ? 'off' : '' ?>">›</a></div></header>
<nav class="eis-tabs"><?php foreach (['week' => 'Minggu', 'month' => 'Bulan', 'quarter' => 'Kuartal', 'year' => 'Tahun'] as $t => $l): ?><a class="<?= $t === $type ? 'active' : '' ?>" href="<?= e('eis_kpi.php?' . http_build_query(['code' => $k['code'], 'pt' => $t])) ?>"><?= e($l) ?></a><?php endforeach; ?></nav>

<section class="mis-stat-grid">
  <article class="stat-card"><div><small>Aktual<?= eis_period_running($end) ? ' (berjalan)' : '' ?></small><strong><?= e(eis_fmt_value($s && $s['actual_value'] !== null ? (float)$s['actual_value'] : null, $k['unit'])) ?></strong><em><?= $s && $s['delta_pct'] !== null ? eis_delta_html((float)$s['delta_pct'], $k['direction']) . ' vs periode sebelumnya' : 'Belum ada pembanding' ?></em></div></article>
  <article class="stat-card"><div><small>Target</small><strong><?= e(eis_fmt_value($s && $s['target_value'] !== null ? (float)$s['target_value'] : null, $k['unit'])) ?></strong><em><?= $s && $s['attainment_pct'] !== null ? 'Capaian ' . number_format((float)$s['attainment_pct'], 1, ',', '.') . '%' : 'Tanpa target' ?></em></div></article>
  <article class="stat-card"><div><small>Periode sebelumnya</small><strong><?= e(eis_fmt_value($s && $s['prev_value'] !== null ? (float)$s['prev_value'] : null, $k['unit'])) ?></strong><em>Pembanding sepadan</em></div></article>
  <article class="stat-card"><div><small>Tahun lalu</small><strong><?= e(eis_fmt_value($s && $s['yoy_value'] !== null ? (float)$s['yoy_value'] : null, $k['unit'])) ?></strong><em>Periode sama, tahun sebelumnya</em></div></article>
</section>

<?= eis_widget_frame('Tren ' . $k['name'], '<div class="mis-chart-wrap">' . eis_svg_line($pts, $k['unit'], $k['name']) . '</div>', null, null, '12 periode terakhir') ?>

<?php if ($slices): ?><section class="mis-grid-2"><?php foreach ($slices as $type2 => $rows): ?>
  <?= eis_widget_frame('Menurut ' . ($sliceNames[$type2] ?? $type2), eis_hbars(array_slice($rows, 0, 10), $k['unit']), null, null, 'Drill-down ' . eis_period_label('month', $ms)) ?>
<?php endforeach; ?></section><?php endif; ?>

<section class="mis-grid-2">
  <article class="panel-card"><div class="panel-heading"><div><h2>Catatan & konteks</h2><p>Peristiwa yang menjelaskan angka (promo, stok kosong, dll.).</p></div></div>
    <?php foreach ($notes as $n): ?><div class="eis-alert"><div><b><?= e($n['note']) ?></b><small><?= e(date('d M Y', strtotime($n['annotation_date']))) ?> · <?= e($n['name'] ?? '—') ?> · <?= $n['visibility'] === 'management' ? 'manajemen' : 'semua staf' ?><?= $n['kpi_id'] === null ? ' · umum' : '' ?></small></div></div><?php endforeach; ?>
    <?php if (!$notes): ?><div class="mis-empty-inline">Belum ada catatan.</div><?php endif; ?>
    <?php if ($canNote): ?><form method="post" class="eis-form" style="margin-top:12px"><?= csrf_field() ?><div class="eis-form-inline"><div style="flex:2"><label for="note">Catatan baru</label><input id="note" name="note" maxlength="500" required></div><div><label for="ad">Tanggal</label><input id="ad" type="date" name="annotation_date" value="<?= e(min($end, date('Y-m-d'))) ?>" required></div><div><label for="vis">Terlihat oleh</label><select id="vis" name="visibility"><option value="management">Manajemen</option><option value="all_staff">Semua staf</option></select></div><button class="btn primary" type="submit" style="margin:0">Simpan</button></div></form><?php endif; ?></article>
  <article class="panel-card"><div class="panel-heading"><div><h2>Definisi KPI</h2></div></div>
    <dl class="eis-kv"><dt>Sumber</dt><dd><?= e($k['source_module']) ?></dd><dt>Arah baik</dt><dd><?= $k['direction'] === 'higher_better' ? 'Semakin tinggi semakin baik' : 'Semakin rendah semakin baik' ?></dd><dt>Agregasi</dt><dd><?= e($k['aggregation']) ?></dd><dt>Ambang</dt><dd>Hijau ≥ <?= (float)$k['green_at_pct'] ?>% · Kuning ≥ <?= (float)$k['amber_at_pct'] ?>%</dd><dt>Pemilik</dt><dd><?= e(label_role($k['owner_role'])) ?></dd><dt>Penyegaran</dt><dd><?= e($k['refresh_frequency']) ?></dd>
    <?php if ($objs): ?><dt>Sasaran terkait</dt><dd><?php foreach ($objs as $o): ?><?= e($o['code']) ?> — <?= e($o['title']) ?><br><?php endforeach; ?></dd><?php endif; ?></dl>
    <?php if (has_role('admin') && $k['compute_method'] !== 'manual'): ?><h3 style="font-size:12px;margin:14px 0 6px">Rumus (admin)</h3><pre class="eis-code"><?= e($k['compute_method'] === 'derived' ? $k['derived_from'] : $k['compute_sql']) ?></pre><?php endif; ?></article>
</section>
<?php include __DIR__ . '/layout_bottom.php'; ?>
