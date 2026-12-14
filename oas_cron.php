<?php
/**
 * Pekerjaan terjadwal OAS (CLI): batalkan pesanan belum dibayar > 24 jam dan kembalikan stok.
 *   php oas_cron.php [jam]      dijadwalkan tiap 5 menit lewat cron (lihat README)
 * Juga mengirim pengingat persetujuan/eskalasi, acara kalender, dan tenggat tugas.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/es_engine.php';
require_once __DIR__ . '/oas_functions.php';
require_once __DIR__ . '/oas_ext_functions.php';
require_once __DIR__ . '/oas_more_functions.php';
require_once __DIR__ . '/mail_functions.php';
$hours = max(1, (int)($argv[1] ?? 24));
$n = oas_expire_orders($pdo, $hours);
if ($n > 0) { audit($pdo, null, 'ORDERS_EXPIRE', 'orders', null, null, ['cancelled' => $n, 'hours' => $hours]); }
echo date('c') . " — $n pesanan kedaluwarsa dibatalkan\n";
$r = oas_run_reminders($pdo);
echo date('c') . ' — pengingat: persetujuan ' . $r['approval_reminded'] . ', eskalasi ' . $r['approval_escalated'] . ', acara ' . $r['event_reminded'] . ', tugas ' . $r['task_reminded'] . "\n";
$r2 = oas_run_reminders_v27($pdo);
echo date('c') . ' — retensi dokumen diingatkan: ' . $r2['retention'] . "\n";
[$sent, $failed] = mail_flush($pdo);
echo date('c') . " — email: $sent terkirim, $failed gagal permanen\n";
