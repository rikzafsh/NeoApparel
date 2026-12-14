<?php
/**
 * Laporan bulanan otomatis (CLI): membuat snapshot bulan lalu bila belum ada, lalu memberi tahu manager/admin.
 *   php mis_cron.php [YYYY-MM]      contoh cron (tgl 1 pukul 06.10): 10 6 1 * * php /path/mis_cron.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/mis_report_functions.php';
$month = mis_report_month($argv[1] ?? date('Y-m-01', strtotime('first day of last month')));
$has = $pdo->prepare("SELECT COUNT(*) FROM monthly_reports WHERE period_month = ? AND source = 'auto'");
$has->execute([$month]);
if ((int)$has->fetchColumn() > 0) { echo mis_report_month_label($month) . ": snapshot otomatis sudah ada\n"; exit(0); }
$id = mis_report_save($pdo, mis_report_build($pdo, $month), 'auto', null, 'Dibuat otomatis');
audit($pdo, null, 'REPORT_AUTO', 'monthly_reports', $id, null, ['month' => $month]);
$n = notify_roles($pdo, ['manager', 'admin'], 'report', 'Laporan bulanan otomatis', 'Laporan ' . mis_report_month_label($month) . ' telah dibuat dan siap ditinjau.', 'report', $id);
echo mis_report_month_label($month) . ": snapshot #$id dibuat, $n pengguna diberi tahu\n";
