<?php
declare(strict_types=1);
/**
 * Laporan bulanan MIS: pembuat data (snapshot JSON), arsip, dan akses.
 * Dipakai oleh mis_monthly.php, mis_report_requests.php, dan mis_cron.php.
 */
require_once __DIR__ . '/mis_functions.php';

const MIS_REPORT_MONTHS_BACK = 24;

/** Normalisasi input "YYYY-MM" (atau tanggal) menjadi tanggal 1 bulan itu; bulan depan/invalid → bulan lalu. */
function mis_report_month(?string $v): string
{
    $v = trim((string)$v);
    if (preg_match('~^(\d{4})-(\d{2})(-\d{2})?$~', $v, $m) && checkdate((int)$m[2], 1, (int)$m[1])) {
        $d = sprintf('%04d-%02d-01', $m[1], $m[2]);
        $first = date('Y-m-01', strtotime('-' . MIS_REPORT_MONTHS_BACK . ' months'));
        if ($d >= $first && $d <= date('Y-m-01')) { return $d; }
    }
    return date('Y-m-01', strtotime('first day of last month'));
}

function mis_report_month_label(string $month): string
{
    static $names = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    return $names[(int)date('n', strtotime($month))] . ' ' . date('Y', strtotime($month));
}

/** Daftar bulan yang dapat dipilih (terbaru dulu). Bulan berjalan ikut tersedia sebagai laporan sementara. */
function mis_report_month_options(): array
{
    $out = [];
    for ($i = 0; $i <= MIS_REPORT_MONTHS_BACK; $i++) {
        $m = date('Y-m-01', strtotime("first day of -$i months"));
        $out[$m] = mis_report_month_label($m) . ($i === 0 ? ' (berjalan)' : '');
    }
    return $out;
}

function mis_report_month_end(string $month): string { return date('Y-m-t', strtotime($month)); }

/** Kumpulan metrik utama satu bulan (untuk bulan ini dan pembanding bulan sebelumnya). */
function mis_report_kpi(PDO $pdo, string $month): array
{
    [$from, $to] = mis_bounds($month, mis_report_month_end($month));
    $s = $pdo->prepare('SELECT COUNT(*) c, COALESCE(SUM(o.total_price),0) rev, COALESCE(SUM(o.shipping_cost),0) ship, COALESCE(SUM(o.discount_amount),0) disc
        FROM orders o WHERE o.created_at BETWEEN ? AND ? AND ' . mis_sales_condition('o'));
    $s->execute([$from, $to]); $r = $s->fetch();
    $u = $pdo->prepare('SELECT COALESCE(SUM(oi.quantity),0) FROM orders o JOIN order_items oi ON oi.order_id = o.id WHERE o.created_at BETWEEN ? AND ? AND ' . mis_sales_condition('o'));
    $u->execute([$from, $to]);
    $cu = $pdo->prepare('SELECT COUNT(DISTINCT o.user_id) FROM orders o WHERE o.created_at BETWEEN ? AND ? AND ' . mis_sales_condition('o'));
    $cu->execute([$from, $to]);
    $orders = (int)$r['c']; $rev = (float)$r['rev'];
    return ['orders' => $orders, 'revenue' => $rev, 'units' => (int)$u->fetchColumn(), 'aov' => $orders ? $rev / $orders : 0.0,
        'shipping' => (float)$r['ship'], 'discount' => (float)$r['disc'], 'buyers' => (int)$cu->fetchColumn()];
}

/** Bangun seluruh data laporan bulanan (array siap simpan sebagai JSON). */
function mis_report_build(PDO $pdo, string $month): array
{
    $month = mis_report_month($month);
    $end = mis_report_month_end($month);
    [$from, $to] = mis_bounds($month, $end);
    $prevMonth = date('Y-m-01', strtotime($month . ' -1 month'));

    $kpi = mis_report_kpi($pdo, $month);
    $prev = mis_report_kpi($pdo, $prevMonth);

    // pembeli baru: transaksi lunas pertama jatuh pada bulan ini
    $nb = $pdo->prepare('SELECT COUNT(*) FROM (SELECT o.user_id, MIN(o.created_at) first_at FROM orders o WHERE ' . mis_sales_condition('o') . ' GROUP BY o.user_id HAVING first_at BETWEEN ? AND ?) x');
    $nb->execute([$from, $to]);
    $kpi['new_buyers'] = (int)$nb->fetchColumn();

    $daily = array_map(fn($d) => ['d' => $d['sales_date'], 'orders' => $d['orders_count'], 'units' => $d['units_sold'], 'revenue' => $d['revenue']], mis_fetch_daily_sales($pdo, $month, $end));
    $top = array_map(fn($p) => ['name' => $p['product_name'], 'units' => (int)$p['units_sold'], 'revenue' => (float)$p['revenue']], mis_fetch_top_products($pdo, $month, $end, 'revenue', 10));

    // status pesanan yang dibuat pada bulan ini
    $st = $pdo->prepare('SELECT status, COUNT(*) c FROM orders WHERE created_at BETWEEN ? AND ? GROUP BY status');
    $st->execute([$from, $to]);
    $status = ['pending' => 0, 'processing' => 0, 'shipped' => 0, 'completed' => 0, 'cancelled' => 0];
    foreach ($st->fetchAll() as $r) { $status[$r['status']] = (int)$r['c']; }
    $created = array_sum($status);

    // metode pembayaran (pembayaran berhasil pada bulan ini)
    $pm = $pdo->prepare("SELECT payment_method m, COUNT(*) c, COALESCE(SUM(amount),0) amt FROM payments WHERE status = 'success' AND paid_at BETWEEN ? AND ? GROUP BY payment_method ORDER BY amt DESC");
    $pm->execute([$from, $to]);
    $payments = array_map(fn($r) => ['method' => $r['m'], 'count' => (int)$r['c'], 'amount' => (float)$r['amt']], $pm->fetchAll());

    // kinerja pengiriman (pesanan dibuat bulan ini yang sudah dikirim)
    $sh = $pdo->prepare("SELECT COUNT(*) n, AVG(TIMESTAMPDIFF(HOUR, o.created_at, s.shipped_at)) ship_h,
            AVG(CASE WHEN s.delivered_at IS NOT NULL THEN TIMESTAMPDIFF(HOUR, s.shipped_at, s.delivered_at) END) deliver_h,
            SUM(TIMESTAMPDIFF(HOUR, o.created_at, s.shipped_at) > 48) late
        FROM orders o JOIN shipments s ON s.order_id = o.id WHERE o.created_at BETWEEN ? AND ? AND s.shipped_at IS NOT NULL");
    $sh->execute([$from, $to]); $f = $sh->fetch();
    $fulfil = ['shipped' => (int)$f['n'], 'avg_ship_hours' => $f['ship_h'] !== null ? round((float)$f['ship_h'], 1) : null,
        'avg_deliver_hours' => $f['deliver_h'] !== null ? round((float)$f['deliver_h'], 1) : null, 'late_over_48h' => (int)$f['late']];

    // persediaan: kondisi saat laporan dibuat + pergerakan bulan itu
    $low = $pdo->query('SELECT p.name, v.sku, v.color, v.size, v.stock FROM product_variations v JOIN products p ON p.id = v.product_id WHERE v.stock <= 5 ORDER BY v.stock, p.name LIMIT 10')->fetchAll();
    $lowN = (int)$pdo->query('SELECT COUNT(*) FROM product_variations WHERE stock <= 5 AND stock > 0')->fetchColumn();
    $outN = (int)$pdo->query('SELECT COUNT(*) FROM product_variations WHERE stock = 0')->fetchColumn();
    $mv = $pdo->prepare("SELECT movement_type t, COALESCE(SUM(ABS(quantity)),0) q FROM inventory_movements WHERE created_at BETWEEN ? AND ? AND movement_type IN ('restock','purchase','damage','loss','return') GROUP BY movement_type");
    $mv->execute([$from, $to]);
    $moves = []; foreach ($mv->fetchAll() as $r) { $moves[$r['t']] = (int)$r['q']; }

    // operasional kantor
    $one = function (string $sql, array $p = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($p); return (int)$s->fetchColumn(); };
    $ops = [
        'tasks_created' => $one('SELECT COUNT(*) FROM tasks WHERE created_at BETWEEN ? AND ?', [$from, $to]),
        'tasks_completed' => $one("SELECT COUNT(*) FROM tasks WHERE status='completed' AND completed_at BETWEEN ? AND ?", [$from, $to]),
        'tasks_overdue_open' => $one("SELECT COUNT(*) FROM tasks WHERE status IN ('pending','in_progress') AND due_date < ?", [$to]),
        'docs_approved' => $one("SELECT COUNT(*) FROM approvals WHERE status='approved' AND decided_at BETWEEN ? AND ?", [$from, $to]),
        'docs_rejected' => $one("SELECT COUNT(*) FROM approvals WHERE status='rejected' AND decided_at BETWEEN ? AND ?", [$from, $to]),
    ];

    return [
        'version' => 1, 'month' => $month, 'label' => mis_report_month_label($month), 'generated_at' => date('c'),
        'partial' => $month === date('Y-m-01'),
        'kpi' => $kpi, 'prev' => $prev, 'prev_label' => mis_report_month_label($prevMonth),
        'daily' => $daily, 'top_products' => $top,
        'orders' => ['created' => $created, 'status' => $status, 'cancel_rate' => $created ? round($status['cancelled'] / $created * 100, 1) : 0.0],
        'payments' => $payments, 'fulfilment' => $fulfil,
        'inventory' => ['low_count' => $lowN, 'out_count' => $outN, 'low_items' => $low, 'moves' => $moves],
        'ops' => $ops,
    ];
}

/** Simpan snapshot ke arsip. Mengembalikan id laporan. */
function mis_report_save(PDO $pdo, array $data, string $source, ?int $userId, ?string $note = null): int
{
    $pdo->prepare('INSERT INTO monthly_reports(period_month, source, data, generated_by, note) VALUES(?,?,?,?,?)')
        ->execute([$data['month'], $source, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $userId, $note]);
    return (int)$pdo->lastInsertId();
}

function mis_report_load(PDO $pdo, int $id): ?array
{
    $s = $pdo->prepare('SELECT * FROM monthly_reports WHERE id = ?');
    $s->execute([$id]);
    $r = $s->fetch();
    if (!$r) { return null; }
    $r['report'] = json_decode((string)$r['data'], true) ?: [];
    return $r;
}

/** Boleh melihat snapshot? manager/admin, atau pemohon yang permintaannya disetujui dan tertaut ke snapshot ini. */
function mis_report_can_view(PDO $pdo, int $reportId, array $user): bool
{
    if (has_any(['manager', 'admin'])) { return true; }
    $s = $pdo->prepare("SELECT 1 FROM report_requests WHERE report_id = ? AND requester_id = ? AND status = 'approved' LIMIT 1");
    $s->execute([$reportId, $user['id']]);
    return (bool)$s->fetchColumn();
}

function mis_delta(float $now, float $before): array
{
    if ($before == 0.0) { return [$now > 0 ? null : 0.0, $now > 0 ? 'up' : 'flat']; }
    $p = ($now - $before) / $before * 100;
    return [round($p, 1), $p > 0.05 ? 'up' : ($p < -0.05 ? 'down' : 'flat')];
}

function mis_report_csv_rows(array $r): array
{
    $k = $r['kpi']; $p = $r['prev']; $rows = [];
    $rows[] = ['LAPORAN BULANAN NEO APPAREL', $r['label']];
    $rows[] = ['Dibuat', $r['generated_at']];
    $rows[] = [];
    $rows[] = ['RINGKASAN', 'Bulan ini', 'Bulan lalu (' . $r['prev_label'] . ')'];
    foreach ([['Pendapatan (Rp)', 'revenue'], ['Pesanan lunas', 'orders'], ['Unit terjual', 'units'], ['Rata-rata nilai pesanan (Rp)', 'aov'], ['Pembeli aktif', 'buyers']] as [$l, $key]) { $rows[] = [$l, round((float)$k[$key]), round((float)$p[$key])]; }
    $rows[] = ['Pembeli baru', $k['new_buyers']];
    $rows[] = [];
    $rows[] = ['PENJUALAN HARIAN'];
    $rows[] = ['Tanggal', 'Pesanan', 'Unit', 'Pendapatan (Rp)'];
    foreach ($r['daily'] as $d) { $rows[] = [$d['d'], $d['orders'], $d['units'], round((float)$d['revenue'])]; }
    $rows[] = [];
    $rows[] = ['PRODUK TERLARIS (PENDAPATAN)'];
    $rows[] = ['Produk', 'Unit', 'Pendapatan (Rp)'];
    foreach ($r['top_products'] as $t) { $rows[] = [$t['name'], $t['units'], round((float)$t['revenue'])]; }
    $rows[] = [];
    $rows[] = ['STATUS PESANAN DIBUAT BULAN INI'];
    foreach ($r['orders']['status'] as $s => $c) { $rows[] = [status_label($s), $c]; }
    $rows[] = ['Tingkat pembatalan (%)', $r['orders']['cancel_rate']];
    $rows[] = [];
    $rows[] = ['PEMBAYARAN BERHASIL'];
    $rows[] = ['Metode', 'Transaksi', 'Jumlah (Rp)'];
    foreach ($r['payments'] as $m) { $rows[] = [str_replace('_', ' ', $m['method']), $m['count'], round((float)$m['amount'])]; }
    $rows[] = [];
    $f = $r['fulfilment'];
    $rows[] = ['PENGIRIMAN'];
    $rows[] = ['Pesanan terkirim', $f['shipped']]; $rows[] = ['Rata-rata jam sampai dikirim', $f['avg_ship_hours'] ?? '-']; $rows[] = ['Rata-rata jam transit', $f['avg_deliver_hours'] ?? '-']; $rows[] = ['Dikirim > 48 jam', $f['late_over_48h']];
    $rows[] = [];
    $rows[] = ['PERSEDIAAN'];
    $rows[] = ['Variasi stok menipis (1-5)', $r['inventory']['low_count']]; $rows[] = ['Variasi habis', $r['inventory']['out_count']];
    $rows[] = ['Produk', 'SKU', 'Warna/Ukuran', 'Stok'];
    foreach ($r['inventory']['low_items'] as $i) { $rows[] = [$i['name'], $i['sku'], ($i['color'] ?: '-') . ' / ' . ($i['size'] ?: '-'), $i['stock']]; }
    return $rows;
}
