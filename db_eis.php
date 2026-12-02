<?php
declare(strict_types=1);
/** Koneksi database EIS ($pdoEis). Pola sama dengan db_kms.php: gagal = halaman error yang jelas. */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/eis_functions.php';
if (isset($pdoEis) && $pdoEis instanceof PDO) { return; }

$pdoEis = eis_pdo();
if (!$pdoEis) {
    neo_db_fail('Koneksi database EIS gagal. Impor sql/install_eis.sql lalu sql/14_etl_eis_full_load.sql atau jalankan php eis_cron.php all --full.',
        new RuntimeException((string)(eis_last_error() ?? 'tidak diketahui')));
}
$GLOBALS['pdoEis'] = $pdoEis;
