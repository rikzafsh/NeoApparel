<?php
/**
 * OAS (Office Automation System) — logika domain.
 * Dipakai oleh office.php, order_detail.php, document_download.php, notifications.php, oas_cron.php.
 */

const OAS_COURIERS = ['JNE', 'J&T Express', 'SiCepat', 'AnterAja', 'Pos Indonesia', 'GoSend / Grab (instan)', 'Kurir internal'];
const OAS_STOCK_LOW = 5;
const OAS_DOC_MAX_BYTES = 10 * 1024 * 1024;
const OAS_DOC_TYPES = [
    'application/pdf' => 'pdf',
    'application/msword' => 'doc',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    'application/vnd.ms-excel' => 'xls',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    'application/vnd.ms-powerpoint' => 'ppt',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
    'text/plain' => 'txt',
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
];

function oas_is_mgmt(): bool { return has_any(['manager', 'admin']); }

/* ------------------------------------------------------------------ */
/* PESANAN                                                             */
/* ------------------------------------------------------------------ */

/** Status berikutnya yang diizinkan dari status saat ini (bergantung pembayaran dan peran). */
function oas_order_next(array $o): array
{
    $mgmt = oas_is_mgmt();
    $paid = $o['payment_status'] === 'paid';
    $next = [];
    switch ($o['status']) {
        case 'pending':
            if ($paid) { $next[] = 'processing'; }
            $next[] = 'cancelled';
            break;
        case 'processing':
            if ($paid) { $next[] = 'shipped'; }
            if ($mgmt) { $next[] = 'cancelled'; }
            break;
        case 'shipped':
            $next[] = 'completed';
            break;
    }
    return $next;
}

/** Catat pergerakan stok dengan kunci baris; $delta bisa negatif. Mengembalikan [before, after]. */
function oas_stock_move(PDO $pdo, int $variationId, string $type, int $delta, string $note, int $userId, ?string $refType = null, ?int $refId = null): array
{
    $lock = $pdo->prepare('SELECT stock FROM product_variations WHERE id = ? FOR UPDATE');
    $lock->execute([$variationId]);
    $row = $lock->fetch();
    if (!$row) { throw new RuntimeException('Variasi produk tidak ditemukan.'); }
    $before = (int)$row['stock'];
    $after = $before + $delta;
    if ($after < 0) { throw new RuntimeException('Stok tidak boleh negatif (stok saat ini ' . $before . ').'); }
    $pdo->prepare('UPDATE product_variations SET stock = ? WHERE id = ?')->execute([$after, $variationId]);
    $pdo->prepare('INSERT INTO inventory_movements(variation_id,movement_type,quantity,stock_before,stock_after,reference_type,reference_id,notes,created_by) VALUES(?,?,?,?,?,?,?,?,?)')
        ->execute([$variationId, $type, $delta, $before, $after, $refType, $refId, $note !== '' ? $note : null, $userId]);
    return [$before, $after];
}

/**
 * Ubah status pesanan lewat state machine. $in: reason, courier, service, tracking, ship_note.
 * Melempar RuntimeException berisi pesan yang aman ditampilkan.
 */
function oas_order_change(PDO $pdo, int $orderId, string $to, array $user, array $in = []): string
{
    $uid = (int)$user['id'];
    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare('SELECT * FROM orders WHERE id = ? FOR UPDATE');
        $s->execute([$orderId]);
        $o = $s->fetch();
        if (!$o) { throw new RuntimeException('Pesanan tidak ditemukan.'); }
        if (!in_array($to, oas_order_next($o), true)) {
            throw new RuntimeException('Perubahan status ' . status_label($o['status']) . ' → ' . status_label($to) . ' tidak diizinkan untuk pesanan ini.');
        }
        $old = ['status' => $o['status'], 'payment' => $o['payment_status']];
        $new = ['status' => $to];
        $shipStatus = ['processing' => 'processing', 'shipped' => 'shipped', 'completed' => 'delivered', 'cancelled' => 'cancelled'][$to];
        $buyerMsg = "Pesanan {$o['order_number']} sekarang berstatus " . mb_strtolower(status_label($to)) . '.';

        if ($to === 'shipped') {
            $courier = trim((string)($in['courier'] ?? ''));
            $service = trim((string)($in['service'] ?? ''));
            $track = strtoupper(trim((string)($in['tracking'] ?? '')));
            if (!in_array($courier, OAS_COURIERS, true)) { throw new RuntimeException('Pilih kurir pengiriman.'); }
            if (!preg_match('~^[A-Z0-9][A-Z0-9\-]{5,39}$~', $track)) { throw new RuntimeException('Nomor resi tidak valid (6–40 karakter huruf/angka/tanda hubung).'); }
            $x = $pdo->prepare('SELECT id FROM shipments WHERE order_id = ? ORDER BY id DESC LIMIT 1');
            $x->execute([$orderId]);
            $sid = $x->fetchColumn();
            $note = trim((string)($in['ship_note'] ?? '')) ?: null;
            if ($sid) {
                $pdo->prepare("UPDATE shipments SET courier=?, service=?, tracking_number=?, status='shipped', shipped_at=COALESCE(shipped_at,NOW()), notes=? WHERE id=?")->execute([$courier, $service ?: null, $track, $note, $sid]);
            } else {
                $pdo->prepare("INSERT INTO shipments(order_id,courier,service,tracking_number,shipping_cost,status,shipped_at,notes) VALUES(?,?,?,?,?,'shipped',NOW(),?)")->execute([$orderId, $courier, $service ?: null, $track, $o['shipping_cost'], $note]);
            }
            $new += ['courier' => $courier, 'tracking' => $track];
            $buyerMsg = "Pesanan {$o['order_number']} dikirim via {$courier}" . ($service ? " ($service)" : '') . ". Nomor resi: {$track}.";
        }
        if ($to === 'completed') {
            $pdo->prepare("UPDATE shipments SET status='delivered', delivered_at=COALESCE(delivered_at,NOW()) WHERE order_id=?")->execute([$orderId]);
            $buyerMsg = "Pesanan {$o['order_number']} telah selesai. Terima kasih, jangan lupa beri ulasan!";
        }
        $reason = trim((string)($in['reason'] ?? ''));
        if ($to === 'cancelled') {
            if ($reason === '') { throw new RuntimeException('Alasan pembatalan wajib diisi.'); }
            $reason = mb_substr($reason, 0, 255);
            $it = $pdo->prepare('SELECT variation_id, quantity FROM order_items WHERE order_id = ?');
            $it->execute([$orderId]);
            foreach ($it->fetchAll() as $row) {
                if ($row['variation_id']) { oas_stock_move($pdo, (int)$row['variation_id'], 'return', (int)$row['quantity'], 'Restock: pesanan ' . $o['order_number'] . ' dibatalkan', $uid, 'order', $orderId); }
            }
            if ($o['payment_status'] === 'paid') {
                $pdo->prepare("UPDATE orders SET payment_status='refunded' WHERE id=?")->execute([$orderId]);
                $pdo->prepare("UPDATE payments SET status='refunded' WHERE order_id=? AND status='success'")->execute([$orderId]);
                $new['payment'] = 'refunded';
            }
            $new['reason'] = $reason;
            $buyerMsg = "Pesanan {$o['order_number']} dibatalkan. Alasan: {$reason}." . ($o['payment_status'] === 'paid' ? ' Dana Anda akan dikembalikan.' : '');
        }
        $pdo->prepare('UPDATE orders SET status=?, shipping_status=?, cancel_reason=? WHERE id=?')->execute([$to, $shipStatus, $to === 'cancelled' ? $reason : $o['cancel_reason'], $orderId]);
        audit($pdo, $uid, 'STATUS_CHANGE', 'orders', $orderId, $old, $new);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e instanceof RuntimeException ? $e : new RuntimeException('Gagal mengubah status: ' . $e->getMessage());
    }
    notify($pdo, (int)$o['user_id'], 'order', 'Status pesanan berubah', $buyerMsg, 'order', $orderId);
    $vi = $pdo->prepare('SELECT variation_id FROM order_items WHERE order_id = ?');
    $vi->execute([$orderId]);
    if (function_exists('es_fire_event')) {
        es_fire_event($pdo, 'order.status', ['order' => [$orderId], 'variation' => array_map('intval', array_column($vi->fetchAll(), 'variation_id'))], $uid);
    }
    return "Pesanan {$o['order_number']}: " . status_label($to) . '.';
}

/** Verifikasi pembayaran manual (transfer) oleh manager/admin → lunas + diproses. */
function oas_order_mark_paid(PDO $pdo, int $orderId, array $user, string $ref): string
{
    if (!oas_is_mgmt()) { throw new RuntimeException('Hanya manager/admin yang dapat memverifikasi pembayaran.'); }
    $ref = trim($ref);
    if ($ref === '') { throw new RuntimeException('Isi referensi/nomor bukti transfer.'); }
    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare('SELECT * FROM orders WHERE id = ? FOR UPDATE');
        $s->execute([$orderId]);
        $o = $s->fetch();
        if (!$o || $o['status'] !== 'pending' || $o['payment_status'] !== 'pending') { throw new RuntimeException('Pesanan tidak menunggu pembayaran.'); }
        $pdo->prepare("INSERT INTO payments(order_id,payment_method,payment_gateway,transaction_id,payment_reference,amount,status,paid_at) VALUES(?,'bank_transfer','manual',?,?,?,'success',NOW())")
            ->execute([$orderId, 'MAN-' . date('ymdHis'), mb_substr($ref, 0, 100), $o['total_price']]);
        $pdo->prepare("UPDATE orders SET status='processing', payment_status='paid', shipping_status='processing' WHERE id=?")->execute([$orderId]);
        audit($pdo, (int)$user['id'], 'PAYMENT_VERIFY', 'orders', $orderId, ['payment' => 'pending'], ['payment' => 'paid', 'ref' => $ref]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e instanceof RuntimeException ? $e : new RuntimeException('Gagal memverifikasi: ' . $e->getMessage());
    }
    notify($pdo, (int)$o['user_id'], 'payment', 'Pembayaran terverifikasi', "Pembayaran pesanan {$o['order_number']} telah diverifikasi. Pesanan sedang disiapkan.", 'order', $orderId);
    notify_roles($pdo, ['staff'], 'order', 'Pesanan siap diproses', "{$o['order_number']} sudah dibayar (" . rupiah($o['total_price']) . ').', 'order', $orderId);
    return 'Pembayaran diverifikasi; pesanan masuk antrean proses.';
}

/** Batalkan otomatis pesanan belum dibayar yang lewat batas waktu; stok dikembalikan. */
function oas_expire_orders(PDO $pdo, int $hours = 24, ?array $user = null): int
{
    $ids = $pdo->prepare("SELECT id FROM orders WHERE status='pending' AND payment_status='pending' AND created_at < DATE_SUB(NOW(), INTERVAL ? HOUR)");
    $ids->execute([$hours]);
    $sys = $user ?? ['id' => (int)($pdo->query("SELECT id FROM users ORDER BY id LIMIT 1")->fetchColumn())];
    $n = 0;
    foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $oid) {
        try { oas_order_change($pdo, (int)$oid, 'cancelled', $sys, ['reason' => "Tidak dibayar dalam $hours jam (otomatis)"]); $n++; }
        catch (Throwable $e) { /* lewati */ }
    }
    return $n;
}

/* ------------------------------------------------------------------ */
/* DOKUMEN                                                             */
/* ------------------------------------------------------------------ */

/** Validasi + simpan berkas ke storage/documents (di luar web root akses publik). */
function oas_doc_store(array $f): array
{
    $err = $f['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) { throw new RuntimeException('Ukuran file melebihi batas server.'); }
    if ($err !== UPLOAD_ERR_OK) { throw new RuntimeException('File belum dipilih atau unggahan gagal.'); }
    if ($f['size'] > OAS_DOC_MAX_BYTES) { throw new RuntimeException('Ukuran file maksimal 10 MB.'); }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    // .docx/.xlsx/.pptx terdeteksi sebagai zip bila finfo tua: cocokkan dengan ekstensi
    $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
    if (in_array($mime, ['application/zip', 'application/octet-stream', 'application/x-ole-storage', 'application/CDFV2'], true)) {
        $byExt = array_flip(OAS_DOC_TYPES);
        if (in_array($ext, ['docx', 'xlsx', 'pptx', 'doc', 'xls', 'ppt'], true) && isset($byExt[$ext])) { $mime = $byExt[$ext]; }
    }
    if (!isset(OAS_DOC_TYPES[$mime])) { throw new RuntimeException('Format tidak diizinkan. Gunakan PDF, Word, Excel, PowerPoint, TXT, JPG, atau PNG.'); }
    $dir = __DIR__ . '/storage/documents';
    if (!is_dir($dir)) { mkdir($dir, 0750, true); }
    $name = date('Ym') . '_' . bin2hex(random_bytes(12)) . '.' . OAS_DOC_TYPES[$mime];
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) { throw new RuntimeException('Gagal menyimpan file.'); }
    $orig = preg_replace('~[^\w.\- ]+~u', '_', basename((string)$f['name']));
    return ['path' => 'storage/documents/' . $name, 'name' => mb_substr($orig, 0, 200), 'mime' => $mime, 'size' => (int)$f['size']];
}

/** Lokasi fisik berkas dokumen (mendukung path lama di uploads/). Null bila tidak aman/ada. */
function oas_doc_file(array $doc): ?string
{
    $rel = (string)$doc['file_path'];
    $abs = realpath(__DIR__ . '/' . $rel);
    if (!$abs || !is_file($abs)) { return null; }
    $ok = [realpath(__DIR__ . '/storage/documents'), realpath(__DIR__ . '/uploads')];
    foreach ($ok as $root) { if ($root && str_starts_with($abs, $root . DIRECTORY_SEPARATOR)) { return $abs; } }
    return null;
}

function oas_doc_can_view(PDO $pdo, array $doc, array $user): bool
{
    if (oas_is_mgmt() || (int)$doc['owner_id'] === (int)$user['id']) { return true; }
    $s = $pdo->prepare('SELECT 1 FROM approvals WHERE document_id = ? AND approver_id = ? LIMIT 1');
    $s->execute([$doc['id'], $user['id']]);
    return (bool)$s->fetchColumn();
}

function oas_human_size($b): string
{
    $b = (float)$b;
    if ($b >= 1048576) { return number_format($b / 1048576, 1, ',', '.') . ' MB'; }
    if ($b >= 1024) { return number_format($b / 1024, 0, ',', '.') . ' KB'; }
    return (int)$b . ' B';
}

/** Pilihan approver: hanya manager/admin aktif. */
function oas_approvers(PDO $pdo): array
{
    return array_values(array_filter(employee_users($pdo), fn($e) => (bool)preg_match('~manager|admin~', $e['roles'])));
}

/* ------------------------------------------------------------------ */
/* TAMPILAN BERSAMA                                                    */
/* ------------------------------------------------------------------ */

function oas_url(array $params, string $base = 'office.php'): string
{
    $params = array_filter($params, fn($v) => $v !== null && $v !== '' && $v !== 0 && $v !== '0');
    return $base . ($params ? '?' . http_build_query($params) : '');
}

function oas_pager(int $total, int $per, int $page, array $params, string $base = 'office.php'): string
{
    $pages = (int)ceil($total / $per);
    if ($pages <= 1) { return ''; }
    $h = '<nav class="oas-pager" aria-label="Halaman">';
    $from = max(1, $page - 2); $to = min($pages, $page + 2);
    if ($page > 1) { $h .= '<a class="chip" href="' . e(oas_url($params + ['page' => $page - 1], $base)) . '">‹ Sebelumnya</a>'; }
    for ($i = $from; $i <= $to; $i++) { $h .= '<a class="chip ' . ($i === $page ? 'on' : '') . '" href="' . e(oas_url($params + ['page' => $i], $base)) . '">' . $i . '</a>'; }
    if ($page < $pages) { $h .= '<a class="chip" href="' . e(oas_url($params + ['page' => $page + 1], $base)) . '">Berikutnya ›</a>'; }
    return $h . '<span class="muted">' . $total . ' data</span></nav>';
}

/** Tautan tujuan sebuah notifikasi, sesuai peran pengguna. */
function oas_notification_link(array $n): ?string
{
    $id = (int)$n['related_id'];
    $staff = has_any(['staff', 'manager', 'admin']);
    switch ((string)$n['related_type']) {
        case 'order': return $staff ? 'order_detail.php?id=' . $id : 'my_orders.php';
        case 'task': return 'office.php?tab=tasks&task=' . $id;
        case 'document': return 'office.php?tab=documents&doc=' . $id;
        case 'approval': return 'office.php?tab=approvals';
        case 'kms_request': return has_any(['manager', 'admin']) ? 'kms_requests.php' : 'knowledge_request.php';
        case 'review': return has_any(['manager', 'admin']) ? 'review_photos.php' : null;
        case 'product': return 'product.php?id=' . $id;
        case 'leave_request': return 'office.php?tab=hr&s=leave';
        case 'conversation': return 'office.php?tab=messages&c=' . $id;
        case 'announcement': return 'office.php?tab=announcements';
        case 'event': return 'office.php?tab=calendar&ev=' . $id;
        case 'report': return 'mis_monthly.php?snap=' . $id;
        case 'report_request': return 'mis_report_requests.php';
        case 'dss_evaluation': return 'dss_evaluation.php?id=' . $id;
        case 'supplier_po': return 'dss_po_view.php?id=' . $id;
    }
    return null;
}
