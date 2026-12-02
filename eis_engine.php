<?php
declare(strict_types=1);
/**
 * EIS - mesin KPI, peringatan, dan ringkasan eksekutif.
 *
 * Alur (eis_run_pipeline): ETL -> sinkron target -> kualitas data -> snapshot KPI -> peringatan -> ringkasan.
 * compute_sql pada eis_kpi_definitions dieksekusi di sini. Placeholder (:d1 :d2 :p1 :p2 :days) diganti dengan
 * nilai literal yang kita bangun sendiri dan divalidasi; tidak ada masukan pengguna yang masuk ke SQL itu,
 * dan hanya satu perintah SELECT yang diterima.
 */
require_once __DIR__ . '/eis_functions.php';
require_once __DIR__ . '/eis_etl.php';

/** Periode yang sudah berakhir lebih dari ini (hari) dianggap final dan tidak dihitung ulang (kecuali force). */
const EIS_CLOSED_AFTER_DAYS = 7;

/* ------------------------------------------------------------------ hitung KPI */

/** Tanggal data tertua (awal fakta pesanan); periode sebelum ini tidak punya data. */
function eis_data_start(PDO $eis): ?string
{
    static $v = false;
    if ($v === false) { $v = $eis->query('SELECT MIN(d.full_date) FROM fact_orders f JOIN dim_date d ON d.date_key = f.date_key')->fetchColumn() ?: null; }
    return $v;
}

function eis_bind_placeholders(string $sql, string $start, string $end): string
{
    if (!eis_valid_date($start) || !eis_valid_date($end)) { throw new InvalidArgumentException('Tanggal periode tidak valid'); }
    $days = (int)((strtotime($end) - strtotime($start)) / 86400) + 1;
    return strtr($sql, [
        ':d1' => (string)eis_date_key($start), ':d2' => (string)eis_date_key($end),
        ':p1' => "'" . $start . "'", ':p2' => "'" . $end . "'", ':days' => (string)max(1, $days),
    ]);
}

function eis_run_select(PDO $eis, string $sql): ?float
{
    $sql = trim($sql);
    if (!preg_match('/^SELECT\b/i', $sql) || str_contains($sql, ';')) { throw new RuntimeException('compute_sql harus satu perintah SELECT'); }
    $v = $eis->query($sql)->fetchColumn();
    return $v === false || $v === null ? null : (float)$v;
}

/** Nilai satu KPI untuk satu periode (null = tidak ada data). */
function eis_compute_kpi(PDO $eis, array $kpi, string $start, string $end, ?array $allKpis = null): ?float
{
    if ($kpi['compute_method'] === 'derived') {
        // Format yang didukung: "<KPI_A>/TARGET(<KPI_B>)*100" = capaian KPI_A terhadap target KPI_B.
        if (!preg_match('/^([A-Z_]+)\/TARGET\(([A-Z_]+)\)\*100$/', (string)$kpi['derived_from'], $m)) { return null; }
        $allKpis ??= eis_kpis($eis, false);
        if (!isset($allKpis[$m[1]], $allKpis[$m[2]])) { return null; }
        $num = eis_compute_kpi($eis, $allKpis[$m[1]], $start, $end, $allKpis);
        $den = eis_target_for($eis, $allKpis[$m[2]], 'custom', $start, $end);
        return ($num === null || $den === null || $den <= 0) ? null : $num / $den * 100;
    }
    if ($kpi['compute_method'] !== 'sql' || empty($kpi['compute_sql'])) { return null; }
    return eis_run_select($eis, eis_bind_placeholders((string)$kpi['compute_sql'], $start, $end));
}

/* ------------------------------------------------------------------ target */

/**
 * Target KPI untuk rentang [start,end].
 *  1. baris eis_kpi_targets pada (tipe, awal) yang sama;
 *  2. KPI bertipe 'sum': dari target bulanan, proporsional per hari;
 *  3. selain itu default_target.
 * Untuk KPI 'sum' pada periode yang masih berjalan, target = target sampai hari ini (laju), agar
 * pencapaian di tengah bulan tidak otomatis merah.
 */
function eis_target_for(PDO $eis, array $kpi, string $type, string $start, string $end): ?float
{
    $today = date('Y-m-d');
    $isSum = $kpi['aggregation'] === 'sum';
    $effEnd = ($isSum && $end > $today) ? $today : $end;
    if ($effEnd < $start) { return null; }

    if ($type !== 'custom') {
        $st = $eis->prepare('SELECT target_value FROM eis_kpi_targets WHERE kpi_id = ? AND period_type = ? AND period_start = ?');
        $st->execute([$kpi['id'], $type, $start]);
        $t = $st->fetchColumn();
        if ($t !== false) {
            $full = (float)$t;
            if (!$isSum || $effEnd >= $end) { return $full; }
            $total = (int)((strtotime($end) - strtotime($start)) / 86400) + 1;
            $elapsed = (int)((strtotime($effEnd) - strtotime($start)) / 86400) + 1;
            return $full * $elapsed / $total;
        }
    }
    if ($isSum) {
        $st = $eis->prepare("SELECT period_start, target_value FROM eis_kpi_targets WHERE kpi_id = ? AND period_type = 'month'
                             AND period_start BETWEEN ? AND ?");
        $st->execute([$kpi['id'], eis_period_bounds('month', $start)[0], $effEnd]);
        $sum = 0.0; $found = false;
        foreach ($st->fetchAll() as $row) {
            [$ms, $me] = eis_period_bounds('month', $row['period_start']);
            $a = max($ms, $start); $b = min($me, $effEnd);
            if ($b < $a) { continue; }
            $mDays = (int)((strtotime($me) - strtotime($ms)) / 86400) + 1;
            $ov = (int)((strtotime($b) - strtotime($a)) / 86400) + 1;
            $sum += (float)$row['target_value'] * $ov / $mDays; $found = true;
        }
        if ($found) { return $sum; }
    }
    return $kpi['default_target'] !== null ? (float)$kpi['default_target'] : null;
}

/** Salin target omzet bulanan dari sales_targets (TPS) ke eis_kpi_targets untuk KPI REV. */
function eis_sync_targets(PDO $eis): int
{
    $rev = $eis->query("SELECT id FROM eis_kpi_definitions WHERE code = 'REV'")->fetchColumn();
    if (!$rev) { return 0; }
    try {
        return (int)$eis->exec(eis_sql("INSERT INTO eis_kpi_targets (kpi_id, period_type, period_start, target_value, source)
            SELECT " . (int)$rev . ", 'month', target_month, target_amount, 'sales_targets' FROM {SRC}.sales_targets
            ON DUPLICATE KEY UPDATE target_value = IF(source = 'sales_targets', VALUES(target_value), target_value)"));
    } catch (PDOException $e) {
        if ($e->getCode() === '42S02') { return 0; } // tabel sales_targets belum ada pada instalasi lama
        throw $e;
    }
}

/* ------------------------------------------------------------------ irisan (drill-down) */

/** SQL irisan per KPI: kode => [irisan => SELECT k, v ...] dengan token {d1} {d2}. */
function eis_slice_defs(): array
{
    $lastInv = '(SELECT MAX(date_key) FROM fact_inventory_daily WHERE date_key <= {d2})';
    $lastEs = '(SELECT MAX(date_key) FROM fact_es_snapshot WHERE date_key <= {d2})';
    $orderBy = static fn(string $expr, string $join, string $key) =>
        "SELECT $key AS k, $expr AS v FROM fact_orders f $join WHERE f.is_revenue = 1 AND f.date_key BETWEEN {d1} AND {d2} GROUP BY $key";
    return [
        'REV' => [
            'province' => $orderBy('SUM(f.net_revenue)', 'JOIN dim_geography g ON g.geo_key = f.geo_key', 'g.province'),
            'payment_method' => $orderBy('SUM(f.net_revenue)', 'JOIN dim_payment_method pm ON pm.payment_method_key = f.payment_method_key', 'pm.method_label'),
            // Irisan kategori memakai penjualan barang (tanpa ongkir), sehingga totalnya sedikit di bawah omzet bersih.
            'category' => 'SELECT p.category_name AS k, SUM(s.line_net) AS v FROM fact_sales_item s JOIN dim_product p ON p.product_key = s.product_key WHERE s.is_revenue = 1 AND s.date_key BETWEEN {d1} AND {d2} GROUP BY p.category_name',
        ],
        'ORDERS' => [
            'province' => $orderBy('COUNT(*)', 'JOIN dim_geography g ON g.geo_key = f.geo_key', 'g.province'),
            'payment_method' => $orderBy('COUNT(*)', 'JOIN dim_payment_method pm ON pm.payment_method_key = f.payment_method_key', 'pm.method_label'),
        ],
        'GP' => [
            'category' => 'SELECT p.category_name AS k, SUM(s.gross_profit) AS v FROM fact_sales_item s JOIN dim_product p ON p.product_key = s.product_key WHERE s.is_revenue = 1 AND s.gross_profit IS NOT NULL AND s.date_key BETWEEN {d1} AND {d2} GROUP BY p.category_name',
            'product' => 'SELECT p.product_name AS k, SUM(s.gross_profit) AS v FROM fact_sales_item s JOIN dim_product p ON p.product_key = s.product_key WHERE s.is_revenue = 1 AND s.gross_profit IS NOT NULL AND s.date_key BETWEEN {d1} AND {d2} GROUP BY p.product_name',
        ],
        'GPM' => [
            'category' => 'SELECT p.category_name AS k, 100*SUM(s.gross_profit)/NULLIF(SUM(s.line_net),0) AS v FROM fact_sales_item s JOIN dim_product p ON p.product_key = s.product_key WHERE s.is_revenue = 1 AND s.gross_profit IS NOT NULL AND s.date_key BETWEEN {d1} AND {d2} GROUP BY p.category_name',
            'product' => 'SELECT p.product_name AS k, 100*SUM(s.gross_profit)/NULLIF(SUM(s.line_net),0) AS v FROM fact_sales_item s JOIN dim_product p ON p.product_key = s.product_key WHERE s.is_revenue = 1 AND s.gross_profit IS NOT NULL AND s.date_key BETWEEN {d1} AND {d2} GROUP BY p.product_name',
        ],
        'INV_VALUE' => [
            'category' => "SELECT p.category_name AS k, SUM(i.stock_value_cost) AS v FROM fact_inventory_daily i JOIN dim_product p ON p.product_key = i.product_key WHERE i.date_key = $lastInv GROUP BY p.category_name",
        ],
        'STOCKOUT_RATE' => [
            'category' => 'SELECT p.category_name AS k, 100*SUM(i.is_stockout)/COUNT(*) AS v FROM fact_inventory_daily i JOIN dim_product p ON p.product_key = i.product_key WHERE p.is_active = 1 AND i.date_key BETWEEN {d1} AND {d2} GROUP BY p.category_name',
        ],
        'AVG_RATING' => [
            'category' => 'SELECT p.category_name AS k, AVG(r.rating) AS v FROM fact_reviews r JOIN dim_product p ON p.product_key = (SELECT MIN(x.product_key) FROM dim_product x WHERE x.product_id = r.product_id) WHERE r.date_key BETWEEN {d1} AND {d2} GROUP BY p.category_name',
        ],
        'CANCEL_RATE' => [
            'payment_method' => 'SELECT pm.method_label AS k, 100*SUM(f.is_cancelled)/COUNT(*) AS v FROM fact_orders f JOIN dim_payment_method pm ON pm.payment_method_key = f.payment_method_key WHERE f.date_key BETWEEN {d1} AND {d2} GROUP BY pm.method_label',
        ],
        'SUP_ONTIME' => [
            'supplier' => 'SELECT s.supplier_name AS k, 100*SUM(f.is_on_time)/NULLIF(COUNT(f.is_on_time),0) AS v FROM fact_procurement f JOIN dim_supplier s ON s.supplier_key = f.supplier_key WHERE f.received_date_key BETWEEN {d1} AND {d2} GROUP BY s.supplier_name',
        ],
        'SUP_ACCEPT' => [
            'supplier' => 'SELECT s.supplier_name AS k, 100*SUM(f.qty_accepted)/NULLIF(SUM(f.qty_received),0) AS v FROM fact_procurement f JOIN dim_supplier s ON s.supplier_key = f.supplier_key WHERE f.received_date_key BETWEEN {d1} AND {d2} GROUP BY s.supplier_name',
        ],
        'PO_LEADTIME' => [
            'supplier' => 'SELECT s.supplier_name AS k, AVG(f.lead_time_days) AS v FROM fact_procurement f JOIN dim_supplier s ON s.supplier_key = f.supplier_key WHERE f.received_date_key BETWEEN {d1} AND {d2} GROUP BY s.supplier_name',
        ],
        'ES_HIGH_OPEN' => [
            'domain' => "SELECT domain AS k, SUM(open_count) AS v FROM fact_es_snapshot WHERE severity IN ('high','critical') AND date_key = $lastEs GROUP BY domain",
        ],
    ];
}

function eis_compute_slices(PDO $eis, array $kpi, string $start, string $end, ?string $periodEnd = null): int
{
    $defs = eis_slice_defs()[$kpi['code']] ?? [];
    if (!$defs) { return 0; }
    $eis->prepare("DELETE FROM eis_kpi_snapshots WHERE kpi_id = ? AND period_type = 'month' AND period_start = ? AND slice_type <> 'all'")
        ->execute([$kpi['id'], $start]);
    $ins = $eis->prepare("INSERT INTO eis_kpi_snapshots (kpi_id, period_type, period_start, period_end, slice_type, slice_key, actual_value, status)
                          VALUES (?, 'month', ?, ?, ?, ?, ?, 'none')");
    $n = 0;
    foreach ($defs as $slice => $sql) {
        $sql = strtr($sql, ['{d1}' => (string)eis_date_key($start), '{d2}' => (string)eis_date_key($end)]);
        foreach ($eis->query($sql)->fetchAll(PDO::FETCH_NUM) as [$k, $v]) {
            if ($k === null || $v === null) { continue; }
            $ins->execute([$kpi['id'], $start, $periodEnd ?? $end, $slice, mb_substr((string)$k, 0, 100), round((float)$v, 4)]);
            $n++;
        }
    }
    return $n;
}

/* ------------------------------------------------------------------ snapshot */

/** Daftar [tipe, awal] yang perlu dihitung. */
function eis_engine_periods(PDO $eis): array
{
    $today = date('Y-m-d');
    $start = eis_data_start($eis) ?? $today;
    $out = [];
    for ($i = 13; $i >= 0; $i--) { $out[] = ['day', date('Y-m-d', strtotime("$today -$i days"))]; }
    $w = eis_period_bounds('week', $today)[0];
    for ($i = 7; $i >= 0; $i--) { $out[] = ['week', eis_period_shift('week', $w, -$i)]; }
    foreach (['month', 'quarter', 'year'] as $type) {
        $cur = eis_period_bounds($type, $start)[0]; $last = eis_period_bounds($type, $today)[0];
        while ($cur <= $last) { $out[] = [$type, $cur]; $cur = eis_period_shift($type, $cur, 1); }
    }
    return $out;
}

/**
 * Menghitung dan menyimpan snapshot KPI. Periode yang sudah final dilewati kecuali $force.
 * @return array{snapshots:int,slices:int,skipped:int,errors:array}
 */
function eis_engine_run(PDO $eis, bool $force = false, ?array $onlyKpis = null): array
{
    $kpis = eis_kpis($eis);
    if ($onlyKpis) { $kpis = array_intersect_key($kpis, array_flip(array_map('strtoupper', $onlyKpis))); }
    $dataStart = eis_data_start($eis);
    $today = date('Y-m-d');
    $res = ['snapshots' => 0, 'slices' => 0, 'skipped' => 0, 'errors' => []];
    if (!$dataStart) { $res['errors'][] = 'Fakta pesanan kosong: jalankan ETL dulu.'; return $res; }

    $exists = $eis->prepare("SELECT 1 FROM eis_kpi_snapshots WHERE kpi_id = ? AND period_type = ? AND period_start = ? AND slice_type = 'all' AND slice_key = ''");
    $up = $eis->prepare("INSERT INTO eis_kpi_snapshots
        (kpi_id, period_type, period_start, period_end, slice_type, slice_key, actual_value, target_value, attainment_pct, status, prev_value, delta_pct, yoy_value, run_id, computed_at)
        VALUES (?,?,?,?,'all','',?,?,?,?,?,?,?,?,NOW())
        ON DUPLICATE KEY UPDATE period_end = VALUES(period_end), actual_value = VALUES(actual_value), target_value = VALUES(target_value),
            attainment_pct = VALUES(attainment_pct), status = VALUES(status), prev_value = VALUES(prev_value), delta_pct = VALUES(delta_pct),
            yoy_value = VALUES(yoy_value), run_id = VALUES(run_id), computed_at = NOW()");
    $allKpis = eis_kpis($eis, false);
    $runId = $GLOBALS['eis_current_run_id'] ?? null;

    foreach (eis_engine_periods($eis) as [$type, $start]) {
        [, $end] = eis_period_bounds($type, $start);
        if ($end < $dataStart) { continue; }
        $final = $end < date('Y-m-d', strtotime("$today -" . EIS_CLOSED_AFTER_DAYS . ' days'));
        [$ps, $pe] = eis_period_bounds($type, eis_period_shift($type, $start, -1));
        $yoyAnchor = (new DateTimeImmutable($start))->modify('-1 year')->format('Y-m-d');
        [$ys, $ye] = eis_period_bounds($type, $yoyAnchor);
        // Periode berjalan: KPI kumulatif dibandingkan dengan jendela hari yang sama (like-for-like), bukan periode penuh.
        $elapsedDays = eis_period_running($end) ? (int)((strtotime($today) - strtotime($start)) / 86400) : null;
        $clip = static fn(string $s, string $e): string => $elapsedDays === null ? $e : min($e, date('Y-m-d', strtotime("$s +$elapsedDays days")));

        foreach ($kpis as $code => $k) {
            if ($final && !$force) {
                $exists->execute([$k['id'], $type, $start]);
                if ($exists->fetchColumn()) { $res['skipped']++; continue; }
            }
            try {
                // Periode berjalan dihitung sampai hari ini (tidak ada data di masa depan; jendela "N hari terakhir" tetap benar).
                $cEnd = min($end, $today);
                $actual = eis_compute_kpi($eis, $k, $start, $cEnd, $allKpis);
                $target = eis_target_for($eis, $k, $type, $start, $end);
                [$att, $status] = eis_attainment($k['direction'], $actual, $target, (float)$k['green_at_pct'], (float)$k['amber_at_pct']);
                $cumulative = $k['aggregation'] === 'sum' || $k['compute_method'] === 'derived';
                $pe2 = $cumulative ? $clip($ps, $pe) : $pe;
                $ye2 = $cumulative ? $clip($ys, $ye) : $ye;
                $prev = $pe2 >= $dataStart ? eis_compute_kpi($eis, $k, $ps, $pe2, $allKpis) : null;
                $yoy = $ye2 >= $dataStart ? eis_compute_kpi($eis, $k, $ys, $ye2, $allKpis) : null;
                $delta = ($actual !== null && $prev !== null && abs($prev) > 1e-9) ? round(($actual - $prev) / abs($prev) * 100, 2) : null;
                $up->execute([$k['id'], $type, $start, $end, $actual, $target, $att, $status, $prev, $delta, $yoy, $runId]);
                $res['snapshots']++;
                if ($type === 'month') { $res['slices'] += eis_compute_slices($eis, $k, $start, $cEnd, $end); }
            } catch (Throwable $e) {
                $res['errors'][] = "$code $type $start: " . $e->getMessage();
            }
        }
    }
    return $res;
}

/* ------------------------------------------------------------------ peringatan */

function eis_alert_upsert(PDO $eis, string $fingerprint, string $sourceType, ?int $sourceRef, ?int $kpiId, string $severity, string $title, string $message): bool
{
    $st = $eis->prepare("INSERT INTO eis_alerts (fingerprint, source_type, source_ref, kpi_id, severity, title, message)
        VALUES (?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE severity = VALUES(severity), title = VALUES(title), message = VALUES(message),
            resolved_at = IF(status = 'resolved', NULL, resolved_at),
            status = IF(status = 'resolved', 'open', status)");
    $st->execute([$fingerprint, $sourceType, $sourceRef, $kpiId, $severity, mb_substr($title, 0, 255), $message]);
    return $st->rowCount() === 1;
}

/** Tutup peringatan otomatis (sumber, fingerprint) yang tidak lagi aktif. */
function eis_alerts_close_stale(PDO $eis, string $sourceType, array $activeFingerprints, string $note): int
{
    $st = $eis->prepare("SELECT id, fingerprint FROM eis_alerts WHERE source_type = ? AND status IN ('open','acknowledged')");
    $st->execute([$sourceType]);
    $n = 0;
    $close = $eis->prepare("UPDATE eis_alerts SET status = 'resolved', resolved_at = NOW(), resolution_note = ? WHERE id = ?");
    foreach ($st->fetchAll() as $a) {
        if (!in_array($a['fingerprint'], $activeFingerprints, true)) { $close->execute([$note, $a['id']]); $n++; }
    }
    return $n;
}

/**
 * Mengevaluasi peringatan dari tiga sumber: KPI merah pada bulan berjalan, temuan Expert System
 * high/critical, dan aturan kualitas data yang gagal. Idempoten lewat fingerprint.
 */
function eis_alerts_evaluate(PDO $eis, array $dqResults = []): array
{
    $out = ['kpi' => 0, 'es' => 0, 'dq' => 0, 'closed' => 0];
    $today = date('Y-m-d');
    [$ms, $me] = eis_period_bounds('month', $today);
    $total = (int)((strtotime($me) - strtotime($ms)) / 86400) + 1;
    $elapsed = (int)((strtotime($today) - strtotime($ms)) / 86400) + 1;
    $snaps = eis_snapshots_for_period($eis, 'month', $ms);

    // 1) KPI merah. KPI kumulatif (sum/turunan) tidak dinilai pada 20% pertama bulan karena belum representatif.
    $active = [];
    foreach (eis_kpis($eis) as $k) {
        $s = $snaps[(int)$k['id']] ?? null;
        if (!$s || $s['status'] !== 'red') { continue; }
        if (($k['aggregation'] === 'sum' || $k['compute_method'] === 'derived') && $elapsed / $total < 0.2) { continue; }
        $fp = sha1('kpi|' . $k['id'] . '|month|' . $ms);
        $active[] = $fp;
        $att = (float)$s['attainment_pct'];
        $unit = $k['unit'];
        eis_alert_upsert($eis, $fp, 'kpi', (int)$s['id'], (int)$k['id'], $att < 70 ? 'high' : 'warning',
            $k['name'] . ' di bawah target',
            'Aktual ' . eis_fmt_value((float)$s['actual_value'], $unit, false) . ' vs target ' . eis_fmt_value($s['target_value'] !== null ? (float)$s['target_value'] : null, $unit, false)
            . ' (' . number_format($att, 0, ',', '.') . '% dari target) pada ' . eis_period_label('month', $ms) . '.');
        $out['kpi']++;
    }
    $out['closed'] += eis_alerts_close_stale($eis, 'kpi', $active, 'KPI kembali memenuhi target atau periode berganti');

    // 2) Temuan Expert System high/critical yang masih terbuka.
    $active = [];
    try {
        $rows = $eis->query(eis_sql("SELECT id, domain, severity, title, message FROM {SRC}.es_inferences
            WHERE status IN ('open','acknowledged','in_progress') AND severity IN ('high','critical')"))->fetchAll();
        foreach ($rows as $r) {
            $fp = sha1('es|' . $r['id']);
            $active[] = $fp;
            eis_alert_upsert($eis, $fp, 'es_inference', (int)$r['id'], null, $r['severity'] === 'critical' ? 'critical' : 'high',
                '[' . $r['domain'] . '] ' . $r['title'], (string)$r['message']);
            $out['es']++;
        }
        $out['closed'] += eis_alerts_close_stale($eis, 'es_inference', $active, 'Temuan Expert System sudah tidak terbuka');
    } catch (Throwable $e) { /* Expert System belum dipasang: lewati */ }

    // 3) Kualitas data.
    if ($dqResults) {
        $active = [];
        foreach ($dqResults as $r) {
            if ($r['status'] !== 'fail') { continue; }
            $fp = sha1('dq|' . $r['rule_id']);
            $active[] = $fp;
            eis_alert_upsert($eis, $fp, 'data_quality', (int)$r['rule_id'], null, $r['severity'], 'Kualitas data: ' . $r['description'],
                'Aturan ' . $r['rule'] . ' melanggar ' . ($r['violations'] < 0 ? 'galat eksekusi' : rtrim(rtrim(number_format((float)$r['violations'], 2, '.', ''), '0'), '.')) . ' (toleransi dilampaui).');
            $out['dq']++;
        }
        $out['closed'] += eis_alerts_close_stale($eis, 'data_quality', $active, 'Aturan kualitas data kembali lulus');
    }
    return $out;
}

/* ------------------------------------------------------------------ ringkasan eksekutif */

/** Menyusun (atau memperbarui) ringkasan sistem untuk periode berjalan. */
function eis_briefing_generate(PDO $eis, string $type = 'week', ?string $anchor = null): ?int
{
    $anchor ??= date('Y-m-d');
    [$start, $end] = eis_period_bounds($type, $anchor);
    $kpis = eis_kpis($eis);
    $snaps = eis_snapshots_for_period($eis, $type, $start);
    if (!$snaps) { return null; }
    $g = static fn(string $code) => isset($kpis[$code], $snaps[(int)$kpis[$code]['id']]) ? $snaps[(int)$kpis[$code]['id']] : null;
    $fmt = static function (string $code) use ($kpis, $g): string {
        $s = $g($code);
        return $s ? eis_fmt_value($s['actual_value'] !== null ? (float)$s['actual_value'] : null, $kpis[$code]['unit']) : '—';
    };
    $chg = static function (string $code) use ($g): string {
        $s = $g($code);
        if (!$s || $s['delta_pct'] === null) { return 'belum ada pembanding'; }
        $d = (float)$s['delta_pct'];
        return ($d >= 0 ? 'naik ' : 'turun ') . number_format(abs($d), 1, ',', '.') . '% dari periode sebelumnya';
    };

    $highlights = []; $risks = [];
    if ($g('REV')) { $highlights[] = ['kpi' => 'REV', 'tone' => ($g('REV')['delta_pct'] ?? 0) >= 0 ? 'good' : 'bad', 'text' => 'Omzet bersih ' . $fmt('REV') . ', ' . $chg('REV') . '.']; }
    if ($g('ORDERS')) { $highlights[] = ['kpi' => 'ORDERS', 'tone' => 'info', 'text' => $fmt('ORDERS') . ' pesanan lunas dengan nilai rata-rata ' . $fmt('AOV') . '.']; }
    if ($g('GPM')) { $highlights[] = ['kpi' => 'GPM', 'tone' => 'info', 'text' => 'Margin kotor ' . $fmt('GPM') . ' (estimasi HPP).']; }
    if ($g('SLA_SHIP') && $g('SLA_SHIP')['actual_value'] !== null) { $highlights[] = ['kpi' => 'SLA_SHIP', 'tone' => $g('SLA_SHIP')['status'] === 'red' ? 'bad' : 'good', 'text' => 'Pengiriman dalam 48 jam: ' . $fmt('SLA_SHIP') . '.']; }

    $red = [];
    foreach ($kpis as $code => $k) {
        $s = $snaps[(int)$k['id']] ?? null;
        if ($s && $s['status'] === 'red') { $red[] = $k['name'] . ' (' . eis_fmt_value($s['actual_value'] !== null ? (float)$s['actual_value'] : null, $k['unit'], false) . ')'; }
    }
    if ($red) { $risks[] = 'KPI di bawah target: ' . implode('; ', $red) . '.'; }
    $openAlerts = (int)$eis->query("SELECT COUNT(*) FROM eis_alerts WHERE status = 'open' AND severity IN ('high','critical')")->fetchColumn();
    if ($openAlerts) { $risks[] = $openAlerts . ' peringatan prioritas tinggi masih terbuka.'; }
    $dq = (int)$eis->query("SELECT COUNT(*) FROM eis_alerts WHERE status IN ('open','acknowledged') AND source_type = 'data_quality'")->fetchColumn();
    if ($dq) { $risks[] = $dq . ' masalah kualitas data perlu ditinjau sebelum angka dijadikan dasar keputusan.'; }

    $label = eis_period_label($type, $start) . (eis_period_running($end) ? ' (sampai hari ini)' : '');
    $summary = 'Ringkasan ' . $label . ': omzet bersih ' . $fmt('REV') . ' dari ' . $fmt('ORDERS') . ' pesanan lunas, margin kotor ' . $fmt('GPM')
        . ($g('REV_ACH') && $g('REV_ACH')['actual_value'] !== null ? ', pencapaian target omzet ' . $fmt('REV_ACH') : '')
        . '. ' . ($risks ? 'Perlu perhatian: ' . count($risks) . ' hal (lihat daftar risiko).' : 'Tidak ada risiko utama yang terdeteksi.');

    $st = $eis->prepare("INSERT INTO eis_briefings (period_type, period_start, period_end, title, summary_text, highlights, risks, generated_by, status, published_at)
        VALUES (?,?,?,?,?,?,?,'system','published',NOW())
        ON DUPLICATE KEY UPDATE period_end = VALUES(period_end), title = VALUES(title), summary_text = VALUES(summary_text),
            highlights = VALUES(highlights), risks = VALUES(risks), published_at = NOW()");
    $st->execute([$type, $start, $end, 'Ringkasan ' . $label, $summary,
        json_encode($highlights, JSON_UNESCAPED_UNICODE), json_encode($risks, JSON_UNESCAPED_UNICODE)]);
    $id = $eis->prepare("SELECT id FROM eis_briefings WHERE period_type = ? AND period_start = ? AND generated_by = 'system'");
    $id->execute([$type, $start]);
    return (int)$id->fetchColumn();
}

/* ------------------------------------------------------------------ pipeline */

/**
 * Menjalankan seluruh pipeline EIS dengan kunci agar tidak tumpang tindih.
 * @param array{mode?:string,full?:bool,force?:bool,trigger?:string} $opt mode: all | etl | kpi | es
 * @return array hasil per tahap
 */
function eis_run_pipeline(PDO $eis, array $opt = []): array
{
    $mode = $opt['mode'] ?? 'all';
    $trigger = $opt['trigger'] ?? 'manual';
    $full = !empty($opt['full']);
    $force = !empty($opt['force']) || $full;

    $lock = $eis->query("SELECT GET_LOCK('eis_pipeline', 0)")->fetchColumn();
    if ((int)$lock !== 1) { return ['error' => 'Pipeline EIS sedang berjalan di proses lain.']; }
    $res = [];
    try {
        $ctx = ['full' => false, 'trigger' => $trigger, 'started_wm' => date('Y-m-d H:i:s', time() - 60)];

        if ($mode === 'es') {
            $res['etl'] = eis_etl_run($eis, ['trigger' => $trigger, 'only' => ['FACT_ES_SNAPSHOT']]);
            $res['alerts'] = eis_alerts_evaluate($eis);
            return $res;
        }
        if ($mode === 'all' || $mode === 'etl') {
            $res['etl'] = eis_etl_run($eis, ['full' => $full, 'trigger' => $trigger]);
            foreach ($res['etl'] as $r) { if ($r['status'] === 'failed') { $res['error'] = "ETL gagal pada {$r['job']}: {$r['error']}"; return $res; } }
        }
        $dq = [];
        if ($mode === 'all' || $mode === 'etl') {
            $step = eis_etl_step($eis, 'DQ_CHECK', $ctx, function (PDO $eis, array $c) use (&$dq): int { $dq = eis_dq_run($eis, $c['run_id']); return count($dq); });
            $res['dq'] = $dq; $res['dq_step'] = $step;
        }
        if ($mode === 'all' || $mode === 'kpi') {
            $res['targets'] = eis_sync_targets($eis);
            $kpiStats = [];
            $res['kpi_step'] = eis_etl_step($eis, 'KPI_SNAPSHOT', $ctx, function (PDO $eis, array $c) use (&$kpiStats, $force): int {
                $GLOBALS['eis_current_run_id'] = $c['run_id'];
                $kpiStats = eis_engine_run($eis, $force);
                return $kpiStats['snapshots'] + $kpiStats['slices'];
            });
            $res['kpi'] = $kpiStats;
            $alertStats = [];
            $res['alert_step'] = eis_etl_step($eis, 'ALERT_EVAL', $ctx, function (PDO $eis, array $c) use (&$alertStats, $dq): int {
                $alertStats = eis_alerts_evaluate($eis, $dq); return $alertStats['kpi'] + $alertStats['es'] + $alertStats['dq'];
            });
            $res['alerts'] = $alertStats;
            $res['briefing_step'] = eis_etl_step($eis, 'BRIEFING', $ctx, function (PDO $eis, array $c): int {
                return (int)(bool)eis_briefing_generate($eis, 'week') + (int)(bool)eis_briefing_generate($eis, 'month');
            });
        }
        return $res;
    } finally {
        $eis->query("SELECT RELEASE_LOCK('eis_pipeline')");
    }
}
