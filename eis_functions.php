<?php
declare(strict_types=1);
/**
 * EIS (Executive Information System) - fungsi bersama.
 * Dipakai oleh halaman eis_*.php, eis_etl.php, eis_engine.php, dan navbar.
 * EIS hanya MEMBACA database sumber (TPS/OAS/DSS/ES/KMS); semua tulis ke db_neo_apparel_eis.
 */
if (defined('NEO_EIS_FUNCTIONS_LOADED')) { return; }
define('NEO_EIS_FUNCTIONS_LOADED', true);
require_once __DIR__ . '/config.php';

/* ------------------------------------------------------------------ koneksi */

/** Pesan galat koneksi terakhir (untuk halaman error). */
function eis_last_error(?string $set = null): ?string
{
    static $err = null;
    if ($set !== null) { $err = $set; }
    return $err;
}

/**
 * Koneksi PDO ke database EIS (singleton). Mengembalikan null bila gagal.
 * Zona waktu sesi diset sama dengan aplikasi (lihat neo_connect di db.php) agar date_key tidak bergeser.
 */
function eis_pdo(): ?PDO
{
    static $pdo = null, $tried = false;
    if ($tried) { return $pdo; }
    $tried = true;
    try {
        if (!function_exists('neo_connect')) { require_once __DIR__ . '/db.php'; }
        $pdo = neo_connect((string)neo_config('db_eis_name'));
    } catch (Throwable $e) {
        eis_last_error($e->getMessage());
        $pdo = null;
    }
    return $pdo;
}

/** Nama database sumber (sudah divalidasi sebagai identifier aman). */
function eis_db_names(): array
{
    $names = ['src' => (string)neo_config('db_name'), 'kms' => (string)neo_config('db_kms_name')];
    foreach ($names as $n) {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $n)) { throw new RuntimeException('Nama database tidak valid: ' . $n); }
    }
    return $names;
}

/** Ganti token {SRC} dan {KMS} pada SQL dengan nama database terkonfigurasi. */
function eis_sql(string $sql): string
{
    $n = eis_db_names();
    return strtr($sql, ['{SRC}' => '`' . $n['src'] . '`', '{KMS}' => '`' . $n['kms'] . '`']);
}

/** Jumlah peringatan EIS terbuka berprioritas high/critical (untuk badge navbar). Tidak pernah melempar galat. */
function eis_open_alert_count(): int
{
    static $n = null;
    if ($n !== null) { return $n; }
    try {
        $p = eis_pdo();
        $n = $p ? (int)$p->query("SELECT COUNT(*) FROM eis_alerts WHERE status = 'open' AND severity IN ('high','critical')")->fetchColumn() : 0;
    } catch (Throwable $e) { $n = 0; }
    return $n;
}

/* ------------------------------------------------------------------ periode */

const EIS_PERIOD_TYPES = ['day' => 'Harian', 'week' => 'Mingguan', 'month' => 'Bulanan', 'quarter' => 'Kuartalan', 'year' => 'Tahunan'];
const EIS_MONTHS_ID = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

/** Label capaian: dibatasi tampilan >200% agar angka ekstrem tidak menyesatkan. */
function eis_att_label(?float $pct): string
{
    if ($pct === null) { return '—'; }
    return $pct > 200 ? '>200%' : number_format($pct, 0, ',', '.') . '%';
}

/** Ambil parameter GET sebagai string (array/injeksi tipe diabaikan menjadi ''). */
function eis_get(string $k): string { $v = $_GET[$k] ?? ''; return is_string($v) ? $v : ''; }

function eis_valid_date(string $d): bool
{
    $x = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
    return $x && $x->format('Y-m-d') === $d;
}

/** [mulai, akhir] (Y-m-d) periode yang memuat $anchor. Minggu dimulai hari Senin. */
function eis_period_bounds(string $type, string $anchor): array
{
    $d = new DateTimeImmutable($anchor);
    switch ($type) {
        case 'day':
            return [$d->format('Y-m-d'), $d->format('Y-m-d')];
        case 'week':
            $s = $d->modify('monday this week');
            return [$s->format('Y-m-d'), $s->modify('+6 days')->format('Y-m-d')];
        case 'quarter':
            $q = intdiv((int)$d->format('n') - 1, 3);
            $s = new DateTimeImmutable($d->format('Y') . '-' . sprintf('%02d', $q * 3 + 1) . '-01');
            return [$s->format('Y-m-d'), $s->modify('+3 months -1 day')->format('Y-m-d')];
        case 'year':
            return [$d->format('Y') . '-01-01', $d->format('Y') . '-12-31'];
        case 'month':
        default:
            $s = new DateTimeImmutable($d->format('Y-m-01'));
            return [$s->format('Y-m-d'), $s->format('Y-m-t')];
    }
}

/** Awal periode yang bergeser $n periode (negatif = mundur). */
function eis_period_shift(string $type, string $start, int $n): string
{
    $d = new DateTimeImmutable($start);
    $mod = match ($type) {
        'day' => "$n days", 'week' => ($n * 7) . ' days', 'quarter' => ($n * 3) . ' months', 'year' => "$n years", default => "$n months",
    };
    return eis_period_bounds($type, $d->modify($mod)->format('Y-m-d'))[0];
}

function eis_period_label(string $type, string $start): string
{
    $d = new DateTimeImmutable($start);
    $m = EIS_MONTHS_ID[(int)$d->format('n')];
    return match ($type) {
        'day' => $d->format('j') . ' ' . substr($m, 0, 3) . ' ' . $d->format('Y'),
        'week' => 'Minggu ' . $d->format('W') . ' · ' . $d->format('j') . ' ' . substr($m, 0, 3) . ' ' . $d->format('Y'),
        'quarter' => 'K' . (intdiv((int)$d->format('n') - 1, 3) + 1) . ' ' . $d->format('Y'),
        'year' => $d->format('Y'),
        default => $m . ' ' . $d->format('Y'),
    };
}

function eis_date_key(string $date): int { return (int)str_replace('-', '', $date); }

/** Apakah periode belum selesai (berjalan)? */
function eis_period_running(string $end): bool { return $end >= date('Y-m-d'); }

/* ------------------------------------------------------------------ format */

function eis_fmt_value(?float $v, string $unit, bool $compact = true): string
{
    if ($v === null) { return '—'; }
    switch ($unit) {
        case 'rupiah':
            $a = abs($v);
            if ($compact && $a >= 1_000_000_000) { return 'Rp ' . number_format($v / 1_000_000_000, 2, ',', '.') . ' M'; }
            if ($compact && $a >= 1_000_000) { return 'Rp ' . number_format($v / 1_000_000, 1, ',', '.') . ' jt'; }
            return 'Rp ' . number_format($v, 0, ',', '.');
        case 'percent': return number_format($v, 1, ',', '.') . '%';
        case 'days': return number_format($v, 1, ',', '.') . ' hari';
        case 'hours': return number_format($v, 1, ',', '.') . ' jam';
        case 'rating': return number_format($v, 2, ',', '.') . ' ★';
        case 'ratio': return number_format($v, 2, ',', '.');
        default: return number_format($v, 0, ',', '.');
    }
}

function eis_status_label(string $s): string
{
    return ['green' => 'Sesuai target', 'amber' => 'Perlu perhatian', 'red' => 'Di bawah target', 'none' => 'Tanpa target'][$s] ?? $s;
}

function eis_rag(string $status): string
{
    return '<span class="rag ' . e($status) . '" title="' . e(eis_status_label($status)) . '"></span>';
}

/**
 * Perubahan vs periode sebelumnya sebagai HTML. Warna mengikuti arah KPI:
 * naik pada KPI "lower_better" ditandai buruk.
 */
function eis_delta_html(?float $deltaPct, string $direction): string
{
    if ($deltaPct === null) { return '<span class="eis-delta flat">— belum ada pembanding</span>'; }
    if (abs($deltaPct) < 0.05) { return '<span class="eis-delta flat">→ 0,0% vs sebelumnya</span>'; }
    $up = $deltaPct > 0;
    $good = ($direction === 'higher_better') === $up;
    return '<span class="eis-delta ' . ($good ? 'good' : 'bad') . '">' . ($up ? '▲' : '▼') . ' '
        . number_format(abs($deltaPct), 1, ',', '.') . '% vs sebelumnya</span>';
}

function eis_severity_tone(string $s): string { return ['critical' => 'critical', 'high' => 'high', 'warning' => 'medium', 'info' => 'info'][$s] ?? 'info'; }

/* ------------------------------------------------------------------ status KPI */

/**
 * Pencapaian (%) dan status warna. higher_better: aktual/target; lower_better: target/aktual
 * (aktual 0 = 100%). Tanpa target atau aktual = 'none'.
 * @return array{0:?float,1:string}
 */
function eis_attainment(string $direction, ?float $actual, ?float $target, float $greenAt = 100.0, float $amberAt = 90.0): array
{
    if ($actual === null || $target === null) { return [null, 'none']; }
    if ($direction === 'lower_better') {
        $pct = $actual <= 0 ? 100.0 : ($target <= 0 ? 0.0 : $target / $actual * 100);
    } else {
        if ($target <= 0) { return [null, 'none']; }
        $pct = $actual / $target * 100;
    }
    $pct = round(min($pct, 999.99), 2);
    return [$pct, $pct >= $greenAt ? 'green' : ($pct >= $amberAt ? 'amber' : 'red')];
}

/* ------------------------------------------------------------------ akses data */

function eis_kpis(PDO $eis, bool $onlyActive = true): array
{
    $sql = 'SELECT k.*, p.code AS perspective_code, p.name AS perspective_name, p.sort_order AS perspective_order
            FROM eis_kpi_definitions k JOIN eis_perspectives p ON p.id = k.perspective_id'
         . ($onlyActive ? ' WHERE k.is_active = 1' : '') . ' ORDER BY p.sort_order, k.sort_order, k.id';
    $out = [];
    foreach ($eis->query($sql)->fetchAll() as $r) { $out[$r['code']] = $r; }
    return $out;
}

/** Snapshot KPI (satu baris) atau null. */
function eis_snapshot(PDO $eis, int $kpiId, string $type, string $start, string $slice = 'all', string $key = ''): ?array
{
    static $st = null;
    $st ??= $eis->prepare('SELECT * FROM eis_kpi_snapshots WHERE kpi_id = ? AND period_type = ? AND period_start = ? AND slice_type = ? AND slice_key = ?');
    $st->execute([$kpiId, $type, $start, $slice, $key]);
    return $st->fetch() ?: null;
}

/** Semua snapshot total perusahaan untuk satu periode, diindeks per kpi_id. */
function eis_snapshots_for_period(PDO $eis, string $type, string $start): array
{
    $st = $eis->prepare("SELECT * FROM eis_kpi_snapshots WHERE period_type = ? AND period_start = ? AND slice_type = 'all' AND slice_key = ''");
    $st->execute([$type, $start]);
    $out = [];
    foreach ($st->fetchAll() as $r) { $out[(int)$r['kpi_id']] = $r; }
    return $out;
}

/** Periode terbaru yang punya snapshot untuk tipe tertentu (atau null). */
function eis_latest_period(PDO $eis, string $type): ?string
{
    $st = $eis->prepare("SELECT MAX(period_start) FROM eis_kpi_snapshots WHERE period_type = ? AND slice_type = 'all'");
    $st->execute([$type]);
    $v = $st->fetchColumn();
    return $v ?: null;
}

/** Dashboard yang boleh dilihat peran-peran pengguna. */
function eis_user_dashboards(PDO $eis, array $roles): array
{
    if (!$roles) { return []; }
    $in = implode(',', array_fill(0, count($roles), '?'));
    $st = $eis->prepare("SELECT DISTINCT d.* FROM eis_dashboards d JOIN eis_dashboard_roles r ON r.dashboard_id = d.id
                         WHERE d.is_active = 1 AND r.role_name IN ($in) ORDER BY d.sort_order, d.id");
    $st->execute(array_values($roles));
    return $st->fetchAll();
}

function eis_log_access(PDO $eis, int $userId, ?int $dashboardId, ?int $kpiId, string $action = 'view'): void
{
    try {
        $eis->prepare('INSERT INTO eis_access_logs (user_id, dashboard_id, kpi_id, action, ip_address) VALUES (?,?,?,?,?)')
            ->execute([$userId, $dashboardId, $kpiId, $action, function_exists('client_ip') ? client_ip() : null]);
    } catch (Throwable $e) { /* log akses tidak boleh mematikan halaman */ }
}

/* ------------------------------------------------------------------ grafik SVG */

/**
 * Grafik garis. $rows = [[label, nilai, nilai2|null], ...]. nilai2 digambar putus-putus (mis. rata-rata 7 hari).
 * Memakai kelas CSS grafik MIS (mis-line-svg, mis-chart-*).
 */
function eis_svg_line(array $rows, string $unit = 'count', string $label = 'Grafik tren'): string
{
    if (count($rows) < 2) { return '<div class="mis-empty-chart">Belum cukup data untuk menampilkan tren.</div>'; }
    $w = 960; $h = 280; $l = 74; $r = 18; $t = 20; $b = 40;
    $pw = $w - $l - $r; $ph = $h - $t - $b;
    $vals = [];
    foreach ($rows as $row) { $vals[] = (float)$row[1]; if (isset($row[2]) && $row[2] !== null) { $vals[] = (float)$row[2]; } }
    $max = max(1.0, max($vals)); $min = min(0.0, min($vals));
    $step = $max / 4; $mag = 10 ** floor(log10(max($step, 1e-9))); $step = ceil($step / $mag) * $mag; $top = $step * 4;
    $n = count($rows);
    $x = static fn(int $i): float => $l + ($i / ($n - 1)) * $pw;
    $y = static fn(float $v): float => $t + $ph - (($v - $min) / max(1e-9, $top - $min)) * $ph;
    $svg = '<svg class="mis-line-svg" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . e($label) . '">';
    for ($i = 0; $i <= 4; $i++) {
        $v = $min + ($top - $min) * $i / 4; $yy = $y($v);
        $svg .= '<line class="mis-chart-grid" x1="' . $l . '" x2="' . ($w - $r) . '" y1="' . round($yy, 1) . '" y2="' . round($yy, 1) . '"/>';
        $svg .= '<text class="mis-chart-y-label" x="' . ($l - 8) . '" y="' . round($yy + 3, 1) . '" text-anchor="end">' . e(eis_fmt_value($v, $unit)) . '</text>';
    }
    $labelEvery = max(1, (int)ceil($n / 7));
    foreach ($rows as $i => $row) {
        if ($i % $labelEvery === 0 || $i === $n - 1) {
            $svg .= '<text class="mis-chart-x-label" x="' . round($x($i), 1) . '" y="' . ($h - 14) . '" text-anchor="middle">' . e((string)$row[0]) . '</text>';
        }
    }
    $path = ''; $path2 = '';
    foreach ($rows as $i => $row) {
        $path .= ($i ? 'L' : 'M') . round($x($i), 1) . ' ' . round($y((float)$row[1]), 1);
        if (isset($row[2]) && $row[2] !== null) { $path2 .= ($path2 === '' ? 'M' : 'L') . round($x($i), 1) . ' ' . round($y((float)$row[2]), 1); }
    }
    $svg .= '<path class="mis-chart-line" d="' . $path . '"/>';
    if ($path2 !== '') { $svg .= '<path class="eis-chart-line2" d="' . $path2 . '"/>'; }
    if ($n <= 40) {
        foreach ($rows as $i => $row) {
            $svg .= '<circle class="mis-chart-point" cx="' . round($x($i), 1) . '" cy="' . round($y((float)$row[1]), 1) . '" r="3"><title>'
                . e($row[0] . ': ' . eis_fmt_value((float)$row[1], $unit, false)) . '</title></circle>';
        }
    }
    return $svg . '</svg>';
}

/** Donat sederhana. $parts = [label => nilai]. */
function eis_svg_donut(array $parts, string $unit = 'count'): string
{
    $total = array_sum($parts);
    if ($total <= 0) { return '<div class="mis-empty-inline">Belum ada data.</div>'; }
    $palette = ['#5b3df5', '#1fbfa8', '#f59e0b', '#ef4444', '#3b82f6', '#8b5cf6', '#14b8a6'];
    $r = 42; $c = 2 * M_PI * $r; $off = 0.0; $i = 0; $arcs = ''; $legend = '';
    foreach ($parts as $label => $v) {
        $len = $v / $total * $c; $col = $palette[$i % count($palette)];
        $arcs .= '<circle cx="60" cy="60" r="' . $r . '" fill="none" stroke="' . $col . '" stroke-width="16" stroke-dasharray="'
            . round($len, 2) . ' ' . round($c - $len, 2) . '" stroke-dashoffset="' . round(-$off, 2) . '" transform="rotate(-90 60 60)"/>';
        $legend .= '<li><i style="background:' . $col . '"></i><span>' . e((string)$label) . '</span><b>' . round($v / $total * 100) . '%</b></li>';
        $off += $len; $i++;
    }
    return '<div class="eis-donut"><svg viewBox="0 0 120 120" role="img" aria-label="Komposisi">' . $arcs
        . '<text x="60" y="64" text-anchor="middle" class="eis-donut-total">' . e(eis_fmt_value((float)$total, $unit)) . '</text></svg><ul>' . $legend . '</ul></div>';
}

/** Cincin pencapaian (0-100%). */
function eis_svg_ring(?float $pct, string $status): string
{
    $p = $pct === null ? 0 : max(0, min(100, $pct));
    $r = 34; $c = 2 * M_PI * $r;
    return '<svg class="eis-ring ' . e($status) . '" viewBox="0 0 80 80" role="img" aria-label="Pencapaian ' . ($pct === null ? 'tidak tersedia' : round($pct) . ' persen') . '">'
        . '<circle cx="40" cy="40" r="' . $r . '" class="trk"/><circle cx="40" cy="40" r="' . $r . '" class="val" stroke-dasharray="'
        . round($c * $p / 100, 2) . ' ' . round($c, 2) . '" transform="rotate(-90 40 40)"/>'
        . '<text x="40" y="45" text-anchor="middle">' . ($pct === null ? '—' : round($pct) . '%') . '</text></svg>';
}
