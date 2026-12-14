<?php
/**
 * Pekerjaan terjadwal OAS (CLI): batalkan pesanan belum dibayar > 24 jam dan kembalikan stok.
 *   php oas_cron.php [jam]      contoh cron: 15 * * * * php /path/oas_cron.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/es_engine.php';
require_once __DIR__ . '/oas_functions.php';
$hours = max(1, (int)($argv[1] ?? 24));
$n = oas_expire_orders($pdo, $hours);
audit($pdo, null, 'ORDERS_EXPIRE', 'orders', null, null, ['cancelled' => $n, 'hours' => $hours]);
echo date('c') . " — $n pesanan kedaluwarsa dibatalkan\n";
