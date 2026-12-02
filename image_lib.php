<?php
declare(strict_types=1);
/**
 * Pustaka gambar Neo Apparel: validasi ketat, normalisasi orientasi, penghapusan EXIF/GPS (re-encode),
 * dan pembuatan tiga varian WebP (sm/md/lg) untuk srcset. Dipakai oleh galeri produk dan foto ulasan.
 *
 * Konsep "file_key": jalur relatif di uploads/ tanpa varian dan ekstensi, mis. "products/12/a1b2c3d4e5f60718".
 * File fisik: uploads/<file_key>_sm.webp | _md.webp | _lg.webp.
 * Nilai lama tanpa "/" (mis. "prod_ab12.jpg") dianggap file lama (legacy) satu ukuran di uploads/.
 */

const IMG_VARIANTS = ['sm' => 320, 'md' => 800, 'lg' => 1600];
const IMG_QUALITY = ['sm' => 76, 'md' => 80, 'lg' => 82];
const IMG_MAX_PIXELS = 40000000;          // batas piksel sebelum didekode (cegah decompression bomb)
const IMG_MAX_RAW_BYTES = 12 * 1024 * 1024; // batas per file mentah (sisi klien biasanya sudah mengompres)
const IMG_PRESETS = [
    'product' => ['dir' => 'products', 'min' => 300],
    'review'  => ['dir' => 'reviews', 'min' => 120],
];

function img_root(): string { return __DIR__ . '/uploads'; }

/** Pesan galat unggahan PHP dalam bahasa Indonesia. */
function img_upload_error_text(int $code): string
{
    return match ($code) {
        UPLOAD_ERR_INI_SIZE => 'Berkas melebihi batas server (' . ini_get('upload_max_filesize') . '). Kecilkan ukuran foto atau naikkan upload_max_filesize di php.ini.',
        UPLOAD_ERR_FORM_SIZE => 'Berkas terlalu besar.',
        UPLOAD_ERR_PARTIAL => 'Unggahan terputus, silakan coba lagi.',
        UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'Server tidak dapat menyimpan berkas sementara.',
        default => 'Unggahan gambar gagal (kode ' . $code . ').',
    };
}

/** Ubah struktur $_FILES (tunggal maupun multiple) menjadi daftar berkas; berkas kosong dilewati. */
function img_normalize_files(?array $f): array
{
    if (!$f || !isset($f['error'])) { return []; }
    $out = [];
    if (is_array($f['error'])) {
        foreach ($f['error'] as $i => $err) {
            if ($err === UPLOAD_ERR_NO_FILE) { continue; }
            $out[] = ['name' => (string)($f['name'][$i] ?? ''), 'tmp_name' => (string)($f['tmp_name'][$i] ?? ''), 'size' => (int)($f['size'][$i] ?? 0), 'error' => (int)$err];
        }
        return $out;
    }
    if ($f['error'] === UPLOAD_ERR_NO_FILE) { return []; }
    return [['name' => (string)$f['name'], 'tmp_name' => (string)$f['tmp_name'], 'size' => (int)$f['size'], 'error' => (int)$f['error']]];
}

function img_key_valid(string $key): bool
{
    return (bool)preg_match('~^(products/\d{1,10}|reviews/\d{6})/[a-f0-9]{16}$~', $key);
}
function img_is_legacy(string $key): bool { return !str_contains($key, '/'); }

function img_path(string $key, string $size = 'md'): string
{
    if (img_is_legacy($key)) { return img_root() . '/' . basename($key); }
    return img_root() . '/' . $key . '_' . (isset(IMG_VARIANTS[$size]) ? $size : 'md') . '.webp';
}
function img_url(string $key, string $size = 'md'): string
{
    if (img_is_legacy($key)) { return 'uploads/' . rawurlencode(basename($key)); }
    return 'uploads/' . $key . '_' . (isset(IMG_VARIANTS[$size]) ? $size : 'md') . '.webp';
}
function img_exists(?string $key): bool
{
    if (!$key) { return false; }
    if (!img_is_legacy($key) && !img_key_valid($key)) { return false; }
    return is_file(img_path($key, 'md'));
}
function img_delete(?string $key): void
{
    if (!$key) { return; }
    if (img_is_legacy($key)) { return; } // file lama tidak dihapus otomatis (bisa dipakai variasi lain)
    if (!img_key_valid($key)) { return; }
    foreach (array_keys(IMG_VARIANTS) as $s) { $p = img_path($key, $s); if (is_file($p)) { @unlink($p); } }
}

function img_mem_bytes(): int
{
    $v = trim((string)ini_get('memory_limit'));
    if ($v === '' || $v === '-1') { return PHP_INT_MAX; }
    $n = (int)$v;
    return match (strtolower(substr($v, -1))) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n };
}

/** Terapkan orientasi EXIF (JPEG) lalu kembalikan gambar yang sudah tegak. */
function img_apply_orientation(GdImage $im, string $path, int $type): GdImage
{
    if ($type !== IMAGETYPE_JPEG || !function_exists('exif_read_data')) { return $im; }
    $exif = @exif_read_data($path);
    $o = (int)($exif['Orientation'] ?? 1);
    if (in_array($o, [2, 4, 5, 7], true)) { imageflip($im, in_array($o, [2, 5], true) ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL); }
    $angle = match ($o) { 3, 4 => 180, 6, 5 => 270, 8, 7 => 90, default => 0 };
    if ($angle) { $r = imagerotate($im, $angle, 0); if ($r) { return $r; } }
    return $im;
}

function img_resample(GdImage $src, int $tw, int $th): GdImage
{
    $dst = imagecreatetruecolor($tw, $th);
    imagealphablending($dst, false); imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 255, 255, 255, 127));
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $tw, $th, imagesx($src), imagesy($src));
    return $dst;
}

function img_dominant(GdImage $im): string
{
    $px = imagecreatetruecolor(1, 1);
    imagecopyresampled($px, $im, 0, 0, 0, 0, 1, 1, imagesx($im), imagesy($im));
    $c = imagecolorat($px, 0, 0);
    return sprintf('#%02x%02x%02x', ($c >> 16) & 255, ($c >> 8) & 255, $c & 255);
}

/**
 * Validasi + proses satu berkas unggahan.
 * @param string $preset 'product' | 'review'
 * @param string $scope  id produk (product) atau YYYYMM (review)
 * @param array  $opts   from_path=true untuk berkas lokal tepercaya (skrip seed), bukan hasil upload HTTP
 * @return array{key:string,width:int,height:int,bytes:int,dominant:string}
 * @throws RuntimeException pesan siap tampil ke pengguna
 */
function img_process(array $file, string $preset, string $scope, array $opts = []): array
{
    $cfg = IMG_PRESETS[$preset] ?? throw new RuntimeException('Jenis unggahan tidak dikenal.');
    $name = (string)($file['name'] ?? 'gambar');
    $label = '"' . mb_strimwidth(basename($name), 0, 40, '…') . '"';
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) { throw new RuntimeException($label . ': ' . img_upload_error_text((int)($file['error'] ?? 4))); }
    $tmp = (string)$file['tmp_name'];
    if (empty($opts['from_path']) && !is_uploaded_file($tmp)) { throw new RuntimeException($label . ': berkas tidak valid.'); }
    $size = (int)filesize($tmp);
    if ($size <= 0) { throw new RuntimeException($label . ': berkas kosong.'); }
    if ($size > IMG_MAX_RAW_BYTES) { throw new RuntimeException($label . ': ukuran maksimal ' . (IMG_MAX_RAW_BYTES / 1048576) . ' MB.'); }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    $allowed = ['image/jpeg' => IMAGETYPE_JPEG, 'image/png' => IMAGETYPE_PNG, 'image/webp' => IMAGETYPE_WEBP];
    if (!isset($allowed[$mime])) { throw new RuntimeException($label . ': format harus JPG, PNG, atau WEBP.'); }
    $info = @getimagesize($tmp);
    if (!$info || $info[2] !== $allowed[$mime]) { throw new RuntimeException($label . ': berkas bukan gambar yang valid.'); }
    [$w, $h, $type] = [(int)$info[0], (int)$info[1], (int)$info[2]];
    if ($w < 1 || $h < 1) { throw new RuntimeException($label . ': dimensi gambar tidak valid.'); }
    if ($w * $h > IMG_MAX_PIXELS) { throw new RuntimeException($label . ': resolusi terlalu besar (maks. ' . number_format(IMG_MAX_PIXELS / 1000000, 0) . ' megapiksel).'); }
    if (min($w, $h) < $cfg['min']) { throw new RuntimeException($label . ': gambar terlalu kecil (sisi terpendek minimal ' . $cfg['min'] . ' px).'); }
    if ($w * $h * 5 + memory_get_usage() > img_mem_bytes() * 0.85) { throw new RuntimeException($label . ': resolusi terlalu besar untuk diproses server.'); }

    $raw = @file_get_contents($tmp);
    $im = $raw === false ? false : @imagecreatefromstring($raw);
    unset($raw);
    if (!$im) { throw new RuntimeException($label . ': gambar tidak dapat dibaca (rusak atau animasi tidak didukung).'); }
    imagepalettetotruecolor($im);
    $im = img_apply_orientation($im, $tmp, $type);
    $sw = imagesx($im); $sh = imagesy($im);

    $dirKey = $cfg['dir'] . '/' . $scope;
    $dir = img_root() . '/' . $dirKey;
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) { throw new RuntimeException('Folder unggahan tidak dapat dibuat.'); }
    $key = $dirKey . '/' . bin2hex(random_bytes(8));
    $written = [];
    try {
        $outW = $sw; $outH = $sh;
        foreach (IMG_VARIANTS as $v => $maxSide) {
            $scale = min(1.0, $maxSide / max($sw, $sh));
            $tw = max(1, (int)round($sw * $scale)); $th = max(1, (int)round($sh * $scale));
            $vi = ($tw === $sw && $th === $sh) ? $im : img_resample($im, $tw, $th);
            if ($v === 'lg') { $outW = $tw; $outH = $th; }
            $final = img_path($key, $v);
            $tmpOut = $final . '.tmp';
            imagealphablending($vi, false); imagesavealpha($vi, true);
            if (!imagewebp($vi, $tmpOut, IMG_QUALITY[$v]) || !@rename($tmpOut, $final)) { @unlink($tmpOut); throw new RuntimeException('Gagal menyimpan gambar.'); }
            $written[] = $final;
            if ($vi !== $im) { imagedestroy($vi); }
        }
    } catch (Throwable $e) {
        foreach ($written as $p) { @unlink($p); }
        throw $e instanceof RuntimeException ? $e : new RuntimeException('Gagal memproses gambar.');
    }
    $dom = img_dominant($im);
    imagedestroy($im);
    return ['key' => $key, 'width' => $outW, 'height' => $outH, 'bytes' => (int)filesize(img_path($key, 'lg')), 'dominant' => $dom];
}

/** Deskripsi srcset dari varian yang benar-benar berbeda lebarnya. */
function img_srcset(string $key, int $width): string
{
    if (img_is_legacy($key) || $width <= 0) { return ''; }
    $parts = []; $seen = [];
    foreach (IMG_VARIANTS as $v => $maxSide) {
        $w = min($width, $maxSide);
        if (isset($seen[$w])) { continue; }
        $seen[$w] = 1;
        $parts[] = img_url($key, $v) . ' ' . $w . 'w';
    }
    return implode(', ', $parts);
}

/**
 * Tag <img> responsif. $img: file_key/key, width, height, dominant_color/dominant.
 * Opsi: size (md), sizes, class, eager (bool), alt.
 */
function img_tag(array $img, string $alt, array $o = []): string
{
    $key = (string)($img['file_key'] ?? $img['key'] ?? '');
    if ($key === '') { return ''; }
    $w = (int)($img['width'] ?? 0); $h = (int)($img['height'] ?? 0);
    $dom = (string)($img['dominant_color'] ?? $img['dominant'] ?? '');
    $attrs = ' src="' . e(img_url($key, $o['size'] ?? 'md')) . '" alt="' . e($alt) . '"';
    $srcset = img_srcset($key, $w);
    if ($srcset !== '') { $attrs .= ' srcset="' . e($srcset) . '" sizes="' . e($o['sizes'] ?? '(max-width: 700px) 92vw, 480px') . '"'; }
    if ($w > 0 && $h > 0) { $attrs .= ' width="' . $w . '" height="' . $h . '"'; }
    if (!empty($o['class'])) { $attrs .= ' class="' . e($o['class']) . '"'; }
    if (preg_match('/^#[0-9a-f]{6}$/i', $dom)) { $attrs .= ' style="background:' . $dom . '"'; }
    $attrs .= !empty($o['eager']) ? ' fetchpriority="high"' : ' loading="lazy"';
    return '<img' . $attrs . ' decoding="async">';
}

/**
 * Fragmen SQL: foto efektif sebuah variasi = foto warna yang cocok, lalu foto umum, lalu foto lama variasi.
 * Hasilnya file_key (string) yang dapat dipakai product_visual().
 */
function sql_variation_image(string $v = 'v'): string
{
    return "COALESCE((SELECT pi.file_key FROM product_images pi WHERE pi.product_id = $v.product_id AND (pi.color = $v.color OR pi.color IS NULL)
        ORDER BY (pi.color IS NULL), pi.is_primary DESC, pi.sort_order, pi.id LIMIT 1), $v.image)";
}

/** Daftar warna produk (untuk memilih target foto). */
function product_colors(PDO $pdo, int $pid): array
{
    $s = $pdo->prepare("SELECT DISTINCT color FROM product_variations WHERE product_id = ? AND color IS NOT NULL AND color <> '' ORDER BY color");
    $s->execute([$pid]);
    return $s->fetchAll(PDO::FETCH_COLUMN);
}

/** Galeri produk terurut: utama dulu, lalu urutan manual. */
function product_gallery(PDO $pdo, int $pid): array
{
    $s = $pdo->prepare('SELECT id, color, file_key, width, height, dominant_color, alt_text, sort_order, is_primary FROM product_images WHERE product_id = ? ORDER BY is_primary DESC, sort_order, id');
    $s->execute([$pid]);
    return $s->fetchAll();
}
