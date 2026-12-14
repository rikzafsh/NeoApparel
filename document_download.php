<?php
/** Unduh dokumen internal dengan pemeriksaan akses (pemilik, approver, atau manager/admin). */
require_once 'db.php';
require_once 'functions.php';
require_once 'oas_functions.php';
require_once 'oas_ext_functions.php';

$u = need_role($pdo, ['staff', 'manager', 'admin']);
$id = (int)($_GET['id'] ?? 0);
$s = $pdo->prepare('SELECT * FROM documents WHERE id = ?');
$s->execute([$id]);
$doc = $s->fetch();
if (!$doc || !oas_doc_can_view($pdo, $doc, $u)) { http_response_code(404); render_error_page(404, 'Dokumen tidak ditemukan', 'Dokumen tidak ada atau Anda tidak memiliki akses.'); }
$ver = (int)($_GET['v'] ?? 0);
if ($ver > 0) {
    $vr = oas_doc_version_row($pdo, $doc, $ver);
    if (!$vr) { http_response_code(404); render_error_page(404, 'Versi tidak ditemukan', 'Versi dokumen yang diminta tidak ada.'); }
    $doc = $vr;
}
$file = oas_doc_file($doc);
if (!$file) { http_response_code(404); render_error_page(404, 'Berkas tidak tersedia', 'Berkas dokumen ini sudah tidak ada di server.'); }

$mime = (new finfo(FILEINFO_MIME_TYPE))->file($file) ?: 'application/octet-stream';
if (!isset(OAS_DOC_TYPES[$mime]) && !in_array($mime, ['application/zip', 'application/octet-stream'], true)) { $mime = 'application/octet-stream'; }
if (in_array($mime, ['application/zip', 'application/octet-stream'], true) && !empty($doc['mime_type']) && isset(OAS_DOC_TYPES[$doc['mime_type']])) { $mime = $doc['mime_type']; }
$inline = in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'text/plain'], true) && !isset($_GET['dl']);
$name = preg_replace('~[^\w.\- ]+~u', '_', (string)($doc['file_name'] ?: basename($file)));

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($file));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
header('Cache-Control: private, max-age=0, must-revalidate');
readfile($file);
audit($pdo, (int)$u['id'], 'DOWNLOAD', 'documents', $id, null, $ver > 0 ? ['version' => $ver] : null);
exit;
