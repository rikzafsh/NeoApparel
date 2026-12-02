<?php
/**
 * Menjalankan pipeline EIS dari CLI.
 *   php eis_cron.php [mode] [--full] [--force] [--quiet]
 *
 *   mode: all (bawaan)  ETL -> kualitas data -> snapshot KPI -> peringatan -> ringkasan
 *         etl           hanya ETL + kualitas data
 *         kpi           hanya snapshot KPI + peringatan + ringkasan (tanpa ETL)
 *         es            hanya foto temuan Expert System + peringatan (ringan, untuk tiap 30 menit)
 *   --full   muat ulang seluruh fakta dari sumber (pemasangan pertama / pemulihan)
 *   --force  hitung ulang juga periode KPI yang sudah final
 *
 * Contoh cron:
 *   55 1 * * *   php /path/neo_apparel/eis_cron.php all     >> /var/log/neo_eis.log 2>&1
 *   *\/30 * * * * php /path/neo_apparel/eis_cron.php es     >> /var/log/neo_eis.log 2>&1
 * Windows Task Scheduler: php.exe C:\xampp\htdocs\neo_apparel\eis_cron.php all
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Hanya dapat dijalankan dari CLI.'); }
chdir(__DIR__);
require_once __DIR__ . '/eis_engine.php';

$args = array_slice($argv, 1);
$flags = array_values(array_filter($args, static fn($a) => str_starts_with($a, '--')));
$pos = array_values(array_filter($args, static fn($a) => !str_starts_with($a, '--')));
$mode = strtolower($pos[0] ?? 'all');
if (!in_array($mode, ['all', 'etl', 'kpi', 'es'], true)) { fwrite(STDERR, "Mode tidak dikenal: $mode (all|etl|kpi|es)\n"); exit(2); }
$quiet = in_array('--quiet', $flags, true);

$eis = eis_pdo();
if (!$eis) { fwrite(STDERR, date('c') . ' GAGAL: koneksi database EIS: ' . eis_last_error() . "\n"); exit(1); }

try {
    $r = eis_run_pipeline($eis, ['mode' => $mode, 'full' => in_array('--full', $flags, true), 'force' => in_array('--force', $flags, true), 'trigger' => 'cron']);
} catch (Throwable $e) {
    fwrite(STDERR, date('c') . ' GAGAL: ' . $e->getMessage() . "\n");
    exit(1);
}
if (isset($r['error'])) { fwrite(STDERR, date('c') . ' GAGAL: ' . $r['error'] . "\n"); exit(1); }

$line = [date('c'), 'OK', $mode];
if (!empty($r['etl'])) {
    $line[] = 'etl=' . array_sum(array_column($r['etl'], 'rows')) . ' baris/' . count($r['etl']) . ' job';
}
if (!empty($r['dq'])) {
    $fail = array_filter($r['dq'], static fn($d) => $d['status'] === 'fail');
    $line[] = 'dq=' . (count($r['dq']) - count($fail)) . '/' . count($r['dq']) . ' lulus';
}
if (!empty($r['kpi'])) { $line[] = "kpi={$r['kpi']['snapshots']} snapshot+{$r['kpi']['slices']} irisan (lewati {$r['kpi']['skipped']})"; }
if (!empty($r['alerts'])) { $line[] = 'alert=' . json_encode($r['alerts']); }
echo implode(' ', $line), "\n";
if (!$quiet) {
    foreach ($r['dq'] ?? [] as $d) { if ($d['status'] === 'fail') { echo "  DQ GAGAL {$d['rule']}: {$d['description']} (pelanggaran {$d['violations']})\n"; } }
    foreach ($r['kpi']['errors'] ?? [] as $e) { echo "  KPI galat: $e\n"; }
}
exit(!empty($r['kpi']['errors']) ? 1 : 0);
