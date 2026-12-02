<?php
/**
 * Pembersih berkas foto yatim (CLI).
 *   php media_gc.php            -> simulasi (tidak menghapus)
 *   php media_gc.php --apply    -> hapus berkas yang tidak dirujuk basis data
 * Aman dijadwalkan lewat cron (mis. mingguan). Berkas yang lebih muda dari 1 jam dilewati
 * agar unggahan yang sedang diproses tidak terhapus.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

$apply = in_array('--apply', $argv ?? [], true);
$keys = [];
foreach ($pdo->query('SELECT file_key FROM product_images UNION SELECT file_key FROM review_images')->fetchAll(PDO::FETCH_COLUMN) as $k) { $keys[$k] = true; }

$orphans = []; $bytes = 0; $kept = 0;
foreach (['products', 'reviews'] as $dir) {
    $base = img_root() . '/' . $dir;
    if (!is_dir($base)) { continue; }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile() || !preg_match('~_(sm|md|lg)\.webp$~', $f->getFilename())) { continue; }
        $rel = substr($f->getPathname(), strlen(img_root()) + 1);
        $key = preg_replace('~_(sm|md|lg)\.webp$~', '', $rel);
        if (isset($keys[$key])) { $kept++; continue; }
        if (time() - $f->getMTime() < 3600) { continue; }
        $orphans[] = $f->getPathname(); $bytes += $f->getSize();
    }
}
printf("Berkas terpakai: %d | yatim: %d (%.1f KB)\n", $kept, count($orphans), $bytes / 1024);
foreach ($orphans as $p) {
    if ($apply) { @unlink($p); }
    echo ($apply ? 'hapus ' : 'yatim ') . substr($p, strlen(img_root()) + 1) . "\n";
}
if (!$apply && $orphans) { echo "Jalankan dengan --apply untuk menghapus.\n"; }
