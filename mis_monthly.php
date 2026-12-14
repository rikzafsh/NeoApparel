<?php
declare(strict_types=1);
require_once __DIR__ . '/mis_report_functions.php';
$user = need_role($pdo, ['staff', 'seller', 'manager', 'admin']);
$uid = (int)$user['id'];
$mgmt = has_any(['manager', 'admin']);

/* ---- aksi POST: simpan snapshot / hapus (manager/admin) ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    if (!$mgmt) { http_response_code(403); render_error_page(403, 'Akses ditolak', 'Hanya manager atau admin yang dapat mengelola arsip laporan.'); }
    $act = (string)($_POST['action'] ?? '');
    if ($act === 'save') {
        $m = mis_report_month($_POST['m'] ?? '');
        $id = mis_report_save($pdo, mis_report_build($pdo, $m), 'manual', $uid, mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255) ?: null);
        audit($pdo, $uid, 'REPORT_SAVE', 'monthly_reports', $id, null, ['month' => $m]);
        flash('success', 'Laporan ' . mis_report_month_label($m) . ' disimpan ke arsip.');
        go('mis_monthly.php?snap=' . $id);
    }
    if ($act === 'delete' && has_any(['admin'])) {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare('DELETE FROM monthly_reports WHERE id = ?')->execute([$id]);
        audit($pdo, $uid, 'REPORT_DELETE', 'monthly_reports', $id, null, null);
        flash('success', 'Snapshot dihapus dari arsip.');
        go('mis_monthly.php?tab=archive');
    }
    go('mis_monthly.php');
}

$snapId = (int)($_GET['snap'] ?? 0);
$tab = ($_GET['tab'] ?? '') === 'archive' && $mgmt ? 'archive' : 'report';
$snap = null;
if ($snapId) {
    $snap = mis_report_load($pdo, $snapId);
    if (!$snap || !mis_report_can_view($pdo, $snapId, $user)) { http_response_code(404); render_error_page(404, 'Laporan tidak ditemukan', 'Laporan tidak ada atau Anda tidak memiliki akses.'); }
    $R = $snap['report'];
    $month = $snap['period_month'];
} else {
    if (!$mgmt) { go('mis_report_requests.php'); }
    $month = mis_report_month($_GET['m'] ?? '');
    $R = $tab === 'report' ? mis_report_build($pdo, $month) : [];
}

/* ---- unduh CSV ---- */
if (isset($_GET['csv']) && $R) {
    if ($mgmt) { audit($pdo, $uid, 'export_csv', 'monthly_report', $snapId ?: null, null, ['month' => $month]); }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="laporan_bulanan_' . date('Y-m', strtotime($month)) . '.csv"');
    header('X-Content-Type-Options: nosniff');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    foreach (mis_report_csv_rows($R) as $row) { fputcsv($out, array_map(fn($c) => is_string($c) ? mis_csv_safe($c) : $c, $row), ';'); }
    fclose($out);
    exit;
}

$pageTitle = 'Laporan bulanan';
include __DIR__ . '/layout_top.php';
$options = mis_report_month_options();
$self = $snap ? 'mis_monthly.php?snap=' . $snapId : 'mis_monthly.php?m=' . date('Y-m', strtotime($month));
?>
<header class="page-header no-print"><div><div class="eyebrow">MIS / LAPORAN BULANAN</div><h1>Laporan bulanan</h1><p class="muted">Ringkasan lengkap satu bulan: penjualan, produk, pembayaran, pengiriman, persediaan, dan operasional kantor.</p></div>
    <?php if ($R): ?><div class="page-actions"><button class="btn secondary" onclick="window.print()">Cetak / Simpan PDF</button><a class="btn secondary" href="<?= e($self . '&csv=1') ?>">Unduh CSV</a></div><?php endif; ?></header>

<?php if ($mgmt && !$snap): ?>
<nav class="tabs-nav no-print"><a class="<?= $tab === 'report' ? 'on' : '' ?>" href="mis_monthly.php">Laporan</a><a class="<?= $tab === 'archive' ? 'on' : '' ?>" href="mis_monthly.php?tab=archive">Arsip snapshot</a><a href="mis_report_requests.php">Permintaan laporan</a></nav>
<?php endif; ?>

<?php if ($tab === 'archive' && !$snap):
    $rows = $pdo->query("SELECT r.id, r.period_month, r.source, r.note, r.created_at, u.name uname FROM monthly_reports r LEFT JOIN users u ON u.id = r.generated_by ORDER BY r.period_month DESC, r.id DESC LIMIT 200")->fetchAll();
    $srcLabel = ['manual' => 'Manual', 'request' => 'Permintaan', 'auto' => 'Otomatis'];
?>
<div class="panel-card"><div class="panel-heading"><div><h2>Arsip snapshot laporan</h2><p>Snapshot adalah salinan laporan pada saat dibuat, sehingga angkanya tidak berubah walau data berubah kemudian.</p></div></div>
<?php if (!$rows): ?><p class="muted">Belum ada snapshot. Buka sebuah laporan lalu pilih <b>Simpan ke arsip</b>.</p><?php else: ?>
<div class="table-wrap"><table class="data-table eis-stack"><thead><tr><th>Bulan</th><th>Sumber</th><th>Dibuat</th><th>Oleh</th><th>Catatan</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><td data-label="Bulan"><b><?= e(mis_report_month_label($r['period_month'])) ?></b></td><td data-label="Sumber"><?= e($srcLabel[$r['source']]) ?></td><td data-label="Dibuat"><?= e(fmt_dt($r['created_at'])) ?></td><td data-label="Oleh"><?= e($r['uname'] ?: 'Sistem') ?></td><td data-label="Catatan"><?= e($r['note'] ?: '-') ?></td>
    <td><a class="btn-sm primary" href="mis_monthly.php?snap=<?= (int)$r['id'] ?>">Buka</a>
    <?php if (has_any(['admin'])): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn-sm danger" onclick="return confirm('Hapus snapshot ini?')">Hapus</button></form><?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?></div>
<?php else:
    $k = $R['kpi']; $p = $R['prev'];
    $cards = [['Pendapatan', rupiah($k['revenue']), 'revenue', 'purple', 'Rp'], ['Pesanan lunas', mis_number($k['orders']), 'orders', 'blue', '▤'], ['Unit terjual', mis_number($k['units']), 'units', 'green', '◎'], ['Rata-rata nilai pesanan', rupiah($k['aov']), 'aov', 'orange', '≈'], ['Pembeli aktif', mis_number($k['buyers']), 'buyers', 'blue', '☺']];
    [$dRev] = mis_delta((float)$k['revenue'], (float)$p['revenue']);
    $top1 = $R['top_products'][0] ?? null;
    $bestDay = null; foreach ($R['daily'] as $d) { if (!$bestDay || $d['revenue'] > $bestDay['revenue']) { $bestDay = $d; } }
    $f = $R['fulfilment'];
?>
<?php if ($snap): ?><div class="alert info no-print" style="margin-bottom:12px">Ini <b>snapshot arsip</b> yang dibuat <?= e(fmt_dt($snap['created_at'])) ?> — angka tidak berubah walau data diperbarui. <?php if ($mgmt): ?><a class="text-link" href="mis_monthly.php?m=<?= e(date('Y-m', strtotime($month))) ?>">Lihat data terkini →</a><?php endif; ?></div>
<?php elseif ($mgmt): ?>
<section class="mis-filter-card no-print"><form method="get" class="mis-filter-form"><div><label for="m">Bulan laporan</label><select id="m" name="m"><?php foreach ($options as $v => $l): ?><option value="<?= e(date('Y-m', strtotime($v))) ?>" <?= $v === $month ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div><button class="btn primary">Tampilkan</button>
    <div class="mis-presets"><a class="chip" href="mis_monthly.php?m=<?= date('Y-m') ?>">Bulan ini</a><a class="chip" href="mis_monthly.php?m=<?= date('Y-m', strtotime('first day of last month')) ?>">Bulan lalu</a><a class="chip" href="mis_monthly.php?m=<?= date('Y-m', strtotime('first day of -2 months')) ?>">2 bulan lalu</a></div></form>
    <form method="post" class="oas-row-form" style="margin-top:10px"><?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="m" value="<?= e(date('Y-m', strtotime($month))) ?>"><input name="note" maxlength="255" placeholder="Catatan snapshot (opsional)"><button class="btn secondary">Simpan ke arsip</button></form></section>
<?php endif; ?>

<section class="panel-card oas-report-head"><div class="print-only" style="margin-bottom:8px"><b>NEO APPAREL</b></div><h2 style="font-size:22px">Laporan Bulanan — <?= e($R['label']) ?></h2>
    <p class="muted">Dibuat <?= e(fmt_dt(date('Y-m-d H:i:s', strtotime($R['generated_at'])))) ?><?= !empty($R['partial']) ? ' · <b>bulan berjalan, angka masih berubah</b>' : '' ?> · pendapatan dihitung dari pesanan lunas yang tidak dibatalkan.</p>
    <p class="oas-summary"><?php
        $parts = [];
        $parts[] = 'Pada ' . e($R['label']) . ' toko mencatat pendapatan <b>' . rupiah($k['revenue']) . '</b> dari <b>' . mis_number($k['orders']) . '</b> pesanan lunas';
        if ($dRev === null) { $parts[0] .= ' (bulan sebelumnya belum ada penjualan).'; }
        else { $parts[0] .= ', ' . ($dRev >= 0 ? 'naik ' : 'turun ') . '<b>' . number_format(abs($dRev), 1, ',', '.') . '%</b> dibanding ' . e($R['prev_label']) . '.'; }
        if ($top1) { $parts[] = 'Produk dengan pendapatan tertinggi: <b>' . e($top1['name']) . '</b> (' . rupiah($top1['revenue']) . ').'; }
        if ($bestDay && $bestDay['revenue'] > 0) { $parts[] = 'Hari terbaik ' . date('d M', strtotime($bestDay['d'])) . ' dengan ' . rupiah($bestDay['revenue']) . '.'; }
        $parts[] = 'Tingkat pembatalan ' . mis_percent((float)$R['orders']['cancel_rate']) . '; ' . ($f['avg_ship_hours'] !== null ? 'rata-rata pesanan dikirim dalam ' . number_format((float)$f['avg_ship_hours'], 1, ',', '.') . ' jam' : 'belum ada pengiriman') . '.';
        if ($R['inventory']['out_count'] + $R['inventory']['low_count'] > 0) { $parts[] = 'Perhatian: ' . $R['inventory']['out_count'] . ' variasi habis dan ' . $R['inventory']['low_count'] . ' variasi stoknya menipis.'; }
        echo implode(' ', $parts);
    ?></p></section>

<section class="mis-stat-grid">
<?php foreach ($cards as [$lbl, $val, $key, $tone, $ico]): [$dp, $dir] = mis_delta((float)$k[$key], (float)$p[$key]); ?>
    <article class="stat-card"><span class="stat-icon <?= $tone ?>"><?= $ico ?></span><div><small><?= e($lbl) ?></small><strong><?= e($val) ?></strong>
        <em class="oas-delta <?= $dir ?>"><?= $dp === null ? 'baru' : ($dir === 'up' ? '▲ ' : ($dir === 'down' ? '▼ ' : '• ')) . number_format(abs($dp), 1, ',', '.') . '%' ?> vs <?= e($R['prev_label']) ?></em></div></article>
<?php endforeach; ?>
    <article class="stat-card"><span class="stat-icon green">+</span><div><small>Pembeli baru</small><strong><?= mis_number($k['new_buyers']) ?></strong><em>Pembelian lunas pertamanya bulan ini</em></div></article>
</section>

<section class="panel-card"><div class="panel-heading"><div><h2>Tren penjualan harian</h2></div></div><div class="mis-chart-wrap"><?php
    echo mis_svg_sales_chart(array_map(fn($d) => ['sales_date' => $d['d'], 'orders_count' => $d['orders'], 'units_sold' => $d['units'], 'revenue' => $d['revenue']], $R['daily']));
?></div></section>

<div class="oas-two">
<section class="panel-card"><div class="panel-heading"><div><h2>10 produk teratas</h2><p>Berdasarkan pendapatan</p></div></div>
<?php if (!$R['top_products']): ?><p class="muted">Belum ada penjualan.</p><?php else: $mx = max(1, ...array_map(fn($t) => (float)$t['revenue'], $R['top_products'])); ?>
<div class="table-wrap"><table class="data-table"><thead><tr><th>#</th><th>Produk</th><th>Unit</th><th>Pendapatan</th></tr></thead><tbody>
<?php foreach ($R['top_products'] as $i => $t): ?><tr><td><?= $i + 1 ?></td><td><?= e($t['name']) ?><div class="oas-bar"><i style="width:<?= round($t['revenue'] / $mx * 100) ?>%"></i></div></td><td><?= mis_number($t['units']) ?></td><td><?= rupiah($t['revenue']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>

<section class="panel-card"><div class="panel-heading"><div><h2>Pesanan &amp; pembayaran</h2><p><?= mis_number($R['orders']['created']) ?> pesanan dibuat pada bulan ini</p></div></div>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Status</th><th>Jumlah</th></tr></thead><tbody><?php foreach ($R['orders']['status'] as $s => $c): ?><tr><td><?= badge($s) ?></td><td><?= mis_number($c) ?></td></tr><?php endforeach; ?><tr><td><b>Tingkat pembatalan</b></td><td><b><?= mis_percent((float)$R['orders']['cancel_rate']) ?></b></td></tr></tbody></table></div>
<?php if ($R['payments']): ?><div class="table-wrap" style="margin-top:14px"><table class="data-table"><thead><tr><th>Metode bayar</th><th>Transaksi</th><th>Jumlah</th></tr></thead><tbody><?php foreach ($R['payments'] as $m): ?><tr><td><?= e(ucwords(str_replace('_', ' ', $m['method']))) ?></td><td><?= mis_number($m['count']) ?></td><td><?= rupiah($m['amount']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
</div>

<div class="oas-two">
<section class="panel-card"><div class="panel-heading"><div><h2>Pengiriman</h2></div></div><div class="table-wrap"><table class="data-table"><tbody>
    <tr><td>Pesanan terkirim</td><td><b><?= mis_number($f['shipped']) ?></b></td></tr>
    <tr><td>Rata-rata waktu sampai dikirim</td><td><b><?= $f['avg_ship_hours'] !== null ? number_format((float)$f['avg_ship_hours'], 1, ',', '.') . ' jam' : '-' ?></b></td></tr>
    <tr><td>Rata-rata waktu transit</td><td><b><?= $f['avg_deliver_hours'] !== null ? number_format((float)$f['avg_deliver_hours'], 1, ',', '.') . ' jam' : '-' ?></b></td></tr>
    <tr><td>Dikirim lebih dari 48 jam</td><td><b><?= mis_number($f['late_over_48h']) ?></b></td></tr></tbody></table></div></section>
<section class="panel-card"><div class="panel-heading"><div><h2>Operasional kantor</h2></div></div><div class="table-wrap"><table class="data-table"><tbody>
    <tr><td>Tugas dibuat</td><td><b><?= mis_number($R['ops']['tasks_created']) ?></b></td></tr><tr><td>Tugas selesai</td><td><b><?= mis_number($R['ops']['tasks_completed']) ?></b></td></tr>
    <tr><td>Tugas terlambat (masih terbuka)</td><td><b><?= mis_number($R['ops']['tasks_overdue_open']) ?></b></td></tr>
    <tr><td>Dokumen disetujui / ditolak</td><td><b><?= mis_number($R['ops']['docs_approved']) ?> / <?= mis_number($R['ops']['docs_rejected']) ?></b></td></tr></tbody></table></div></section>
</div>

<section class="panel-card"><div class="panel-heading"><div><h2>Persediaan</h2><p><?= mis_number($R['inventory']['out_count']) ?> variasi habis · <?= mis_number($R['inventory']['low_count']) ?> variasi menipis (kondisi saat laporan dibuat)<?php if ($R['inventory']['moves']): ?> · pergerakan bulan ini: <?php $mv = []; foreach ($R['inventory']['moves'] as $t => $q) { $mv[] = ['purchase' => 'pembelian', 'restock' => 'barang masuk', 'return' => 'pengembalian', 'damage' => 'rusak', 'loss' => 'hilang'][$t] . ' ' . $q; } echo e(implode(', ', $mv)); endif; ?></p></div></div>
<?php if ($R['inventory']['low_items']): ?><div class="table-wrap"><table class="data-table"><thead><tr><th>Produk</th><th>SKU</th><th>Variasi</th><th>Stok</th></tr></thead><tbody><?php foreach ($R['inventory']['low_items'] as $i): ?><tr><td><?= e($i['name']) ?></td><td><?= e($i['sku']) ?></td><td><?= e($i['color'] ?: '-') ?> / <?= e($i['size'] ?: '-') ?></td><td><b><?= (int)$i['stock'] ?></b></td></tr><?php endforeach; ?></tbody></table></div><?php else: ?><p class="muted">Tidak ada stok menipis.</p><?php endif; ?></section>
<?php endif; ?>
<?php include __DIR__ . '/layout_bottom.php'; ?>
