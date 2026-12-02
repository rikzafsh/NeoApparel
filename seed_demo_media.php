<?php
/**
 * Pembuat foto demo (ilustrasi buatan GD) untuk produk dan ulasan, agar galeri/lightbox/moderasi bisa dicoba
 * tanpa foto asli. Foto diproses lewat pipeline yang sama dengan unggahan nyata.
 *
 *   php seed_demo_media.php            # foto produk (2 foto per warna + 1 foto umum per produk)
 *   php seed_demo_media.php --reviews  # tambah foto pada beberapa ulasan (campuran pending/approved)
 *   php seed_demo_media.php --reset    # hapus baris product_images/review_images (file dibersihkan oleh media_gc.php)
 *
 * Hanya CLI. Aman dijalankan ulang: produk yang sudah punya foto dilewati.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

$opts = array_slice($argv, 1);
$FONT = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';

function demo_hex2rgb(string $hex): array { $h = ltrim($hex, '#'); return [hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2))]; }
function demo_shade(array $c, float $f): array { return array_map(static fn($x) => (int)max(0, min(255, $f < 0 ? $x * (1 + $f) : $x + (255 - $x) * $f)), $c); }

/** Gambar siluet pakaian sederhana di kanvas 1200x1500; $variant: front | detail | styled. */
function demo_garment(string $cat, string $hex, string $label, string $variant): GdImage
{
    global $FONT;
    $W = 1200; $H = 1500;
    $im = imagecreatetruecolor($W, $H);
    $bgA = $variant === 'styled' ? [231, 224, 245] : [244, 242, 250];
    $bgB = $variant === 'styled' ? [196, 220, 232] : [226, 222, 240];
    for ($y = 0; $y < $H; $y++) { $t = $y / $H; $c = imagecolorallocate($im, (int)($bgA[0] + ($bgB[0] - $bgA[0]) * $t), (int)($bgA[1] + ($bgB[1] - $bgA[1]) * $t), (int)($bgA[2] + ($bgB[2] - $bgA[2]) * $t)); imageline($im, 0, $y, $W, $y, $c); }
    $base = demo_hex2rgb($hex); $dark = demo_shade($base, -0.28); $light = demo_shade($base, 0.18);
    $cb = imagecolorallocate($im, ...$base); $cd = imagecolorallocate($im, ...$dark); $cl = imagecolorallocate($im, ...$light);
    $shadow = imagecolorallocatealpha($im, 30, 20, 80, 100);
    $sc = $variant === 'detail' ? 1.45 : 1.0; $ox = $variant === 'detail' ? -270 : 0; $oy = $variant === 'detail' ? -330 : 0;
    $poly = static function (GdImage $im, array $pts, int $col) use ($sc, $ox, $oy) {
        $flat = []; foreach ($pts as [$x, $y]) { $flat[] = (int)(($x - 600) * $sc + 600 + $ox); $flat[] = (int)(($y - 750) * $sc + 750 + $oy); }
        imagefilledpolygon($im, $flat, $col);
    };
    $ell = static function (GdImage $im, int $cx, int $cy, int $w, int $h, int $col) use ($sc, $ox, $oy) {
        imagefilledellipse($im, (int)(($cx - 600) * $sc + 600 + $ox), (int)(($cy - 750) * $sc + 750 + $oy), (int)($w * $sc), (int)($h * $sc), $col);
    };
    $poly($im, [[300, 1300], [900, 1300], [940, 1330], [260, 1330]], $shadow);
    if ($cat === 'Trousers') {
        $poly($im, [[380, 380], [820, 380], [860, 1280], [640, 1280], [600, 700], [560, 1280], [340, 1280]], $cb);
        $poly($im, [[600, 700], [640, 1280], [610, 1280], [598, 760]], $cd);
        $poly($im, [[380, 380], [820, 380], [818, 440], [382, 440]], $cd);
        $ell($im, 600, 420, 18, 18, $cl);
    } else {
        $sleeve = $cat === 'Jacket' || $cat === 'Hoodie' ? 1250 : 840;
        $poly($im, [[360, 460], [500, 420], [700, 420], [840, 460], [1010, $cat === 'T-Shirt' ? 780 : 1100], [900, $cat === 'T-Shirt' ? 850 : 1130], [840, 700], [840, 1250], [360, 1250], [360, 700], [300, $cat === 'T-Shirt' ? 850 : 1130], [190, $cat === 'T-Shirt' ? 780 : 1100]], $cb);
        $poly($im, [[360, 700], [360, 1250], [400, 1250], [400, 720]], $cd);
        $poly($im, [[840, 700], [840, 1250], [800, 1250], [800, 720]], $cd);
        if ($cat === 'Hoodie') { $ell($im, 600, 450, 300, 200, $cd); $ell($im, 600, 470, 240, 150, $cl); $poly($im, [[470, 980], [730, 980], [760, 1180], [440, 1180]], $cd); }
        elseif ($cat === 'Jacket') { $poly($im, [[594, 440], [606, 440], [606, 1250], [594, 1250]], $cd); $ell($im, 600, 440, 200, 90, $cd); }
        elseif ($cat === 'Shirt') { $poly($im, [[594, 440], [606, 440], [606, 1250], [594, 1250]], $cd); $poly($im, [[520, 410], [600, 520], [680, 410], [700, 440], [600, 580], [500, 440]], $cl); foreach ([560, 680, 800, 920, 1040, 1160] as $by) { $ell($im, 600, $by, 14, 14, $cl); } }
        else { $ell($im, 600, 445, 170, 80, $cl); $ell($im, 600, 438, 140, 52, imagecolorallocate($im, ...(array)(demo_hex2rgb('#e9e6f6')))); }
    }
    if ($variant !== 'detail' && is_file($FONT)) {
        $tc = imagecolorallocate($im, 90, 80, 150);
        imagettftext($im, 30, 0, 60, 1440, $tc, $FONT, mb_strimwidth($label, 0, 44, '…'));
        imagettftext($im, 20, 0, 60, 80, $tc, $FONT, strtoupper($variant === 'styled' ? 'Lifestyle' : 'Foto studio') . ' · DEMO');
    }
    return $im;
}

function demo_save(GdImage $im): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'neo');
    imagejpeg($im, $tmp, 90);
    return $tmp;
}

if (in_array('--reset', $opts, true)) {
    $pdo->exec('DELETE FROM review_images'); $pdo->exec('DELETE FROM product_images');
    echo "Baris product_images dan review_images dihapus.\n"; exit(0);
}

if (in_array('--reviews', $opts, true)) {
    $rows = $pdo->query("SELECT r.id, r.product_id, p.name, (SELECT c.name FROM product_categories pc JOIN categories c ON c.id = pc.category_id WHERE pc.product_id = p.id LIMIT 1) cat,
            (SELECT color FROM product_variations v WHERE v.product_id = p.id LIMIT 1) color
        FROM product_reviews r JOIN products p ON p.id = r.product_id WHERE r.status = 'published' AND r.review IS NOT NULL
          AND NOT EXISTS (SELECT 1 FROM review_images i WHERE i.review_id = r.id) ORDER BY r.id LIMIT 14")->fetchAll();
    $n = 0; $ym = date('Ym');
    $ins = $pdo->prepare('INSERT INTO review_images (review_id, file_key, width, height, bytes, dominant_color, status, moderated_by, moderated_at) VALUES (?,?,?,?,?,?,?,?,?)');
    foreach ($rows as $i => $r) {
        $count = 1 + ($i % 3);
        for ($k = 0; $k < $count; $k++) {
            $im = demo_garment((string)($r['cat'] ?? 'T-Shirt'), color_hex($r['color']), 'Foto pembeli ' . $r['name'], $k === 1 ? 'detail' : 'styled');
            $tmp = demo_save($im); imagedestroy($im);
            $img = img_process(['name' => 'ulasan.jpg', 'tmp_name' => $tmp, 'size' => filesize($tmp), 'error' => 0], 'review', $ym, ['from_path' => true]);
            @unlink($tmp);
            $status = ($i % 5 === 4) ? 'pending' : 'approved';
            $ins->execute([$r['id'], $img['key'], $img['width'], $img['height'], $img['bytes'], $img['dominant'], $status, $status === 'approved' ? 1 : null, $status === 'approved' ? date('Y-m-d H:i:s') : null]);
            $n++;
        }
    }
    echo "Foto ulasan dibuat: $n\n"; exit(0);
}

$prods = $pdo->query("SELECT p.id, p.name, (SELECT c.name FROM product_categories pc JOIN categories c ON c.id = pc.category_id WHERE pc.product_id = p.id LIMIT 1) cat FROM products p ORDER BY p.id")->fetchAll();
$ins = $pdo->prepare('INSERT INTO product_images (product_id, color, file_key, width, height, bytes, dominant_color, alt_text, sort_order, is_primary) VALUES (?,?,?,?,?,?,?,?,?,?)');
$made = 0;
foreach ($prods as $p) {
    if ((int)$pdo->query('SELECT COUNT(*) FROM product_images WHERE product_id = ' . (int)$p['id'])->fetchColumn() > 0) { continue; }
    $order = 0;
    $plan = [];
    foreach (product_colors($pdo, (int)$p['id']) as $c) { $plan[] = [$c, 'front']; $plan[] = [$c, 'detail']; }
    $plan[] = [null, 'styled'];
    foreach ($plan as [$color, $variant]) {
        $im = demo_garment((string)($p['cat'] ?? 'T-Shirt'), $color ? color_hex($color) : '#7a8fb5', $p['name'] . ($color ? ' · ' . $color : ''), $variant);
        $tmp = demo_save($im); imagedestroy($im);
        $img = img_process(['name' => 'demo.jpg', 'tmp_name' => $tmp, 'size' => filesize($tmp), 'error' => 0], 'product', (string)$p['id'], ['from_path' => true]);
        @unlink($tmp);
        $alt = $p['name'] . ($color ? ' warna ' . $color : '') . ($variant === 'detail' ? ' (detail bahan)' : ($variant === 'styled' ? ' (gaya)' : ''));
        $ins->execute([$p['id'], $color, $img['key'], $img['width'], $img['height'], $img['bytes'], $img['dominant'], $alt, $order, $order === 0 ? 1 : 0]);
        $order++; $made++;
    }
}
echo "Foto produk demo dibuat: $made\n";
