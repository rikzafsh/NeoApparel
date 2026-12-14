<?php
/** Detail pesanan untuk staf: item, alamat, pembayaran, pengiriman, linimasa, dan aksi alur kerja. */
define('OAS', true);
require_once 'db.php';
require_once 'functions.php';
require_once 'oas_functions.php';

$u = need_role($pdo, ['staff', 'manager', 'admin']);
$mgmt = oas_is_mgmt();
$id = (int)($_GET['id'] ?? 0);
$s = $pdo->prepare('SELECT o.*, u.name buyer, u.email buyer_email FROM orders o JOIN users u ON u.id = o.user_id WHERE o.id = ?');
$s->execute([$id]);
$o = $s->fetch();
if (!$o) { http_response_code(404); render_error_page(404, 'Pesanan tidak ditemukan', 'Nomor pesanan tidak valid atau sudah dihapus.'); }

$it = $pdo->prepare('SELECT oi.*, ' . sql_variation_image('v') . ' AS image FROM order_items oi LEFT JOIN product_variations v ON v.id = oi.variation_id WHERE oi.order_id = ? ORDER BY oi.id');
$it->execute([$id]); $items = $it->fetchAll();
$ad = $pdo->prepare('SELECT * FROM order_addresses WHERE order_id = ?'); $ad->execute([$id]); $addr = $ad->fetch();
$py = $pdo->prepare('SELECT * FROM payments WHERE order_id = ? ORDER BY id DESC'); $py->execute([$id]); $pays = $py->fetchAll();
$sh = $pdo->prepare('SELECT * FROM shipments WHERE order_id = ? ORDER BY id DESC'); $sh->execute([$id]); $ships = $sh->fetchAll(); $ship = $ships[0] ?? null;
$tl = $pdo->prepare("SELECT a.*, u.name uname FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id WHERE a.table_name = 'orders' AND a.record_id = ? ORDER BY a.id DESC");
$tl->execute([$id]); $timeline = $tl->fetchAll();
$tasks = $pdo->prepare("SELECT t.id, t.title, t.status FROM tasks t WHERE t.related_order_id = ? ORDER BY t.id DESC"); $tasks->execute([$id]); $relTasks = $tasks->fetchAll();

$next = oas_order_next($o);
$self = 'order_detail.php?id=' . $id;
$ready = $o['status'] === 'processing' && $o['payment_status'] === 'paid';
$pageTitle = 'Pesanan ' . $o['order_number'];
include 'layout_top.php';
?>
<div class="head no-print"><div><a class="text-link" href="office.php?tab=orders">← Semua pesanan</a><h1 style="margin-top:6px"><?= e($o['order_number']) ?></h1>
    <p><?= badge($o['status']) ?> <?= badge($o['payment_status']) ?> · dibuat <?= e(fmt_dt($o['created_at'])) ?></p></div>
    <button class="btn-sm" onclick="window.print()">Cetak surat jalan</button></div>
<div class="print-only oas-slip-head"><h1>SURAT JALAN</h1><p><b><?= e($o['order_number']) ?></b> · <?= e(fmt_dt($o['created_at'])) ?></p></div>

<div class="oas-detail">
<div class="oas-main">
    <section class="card"><h2>Item pesanan</h2>
        <div class="oas-items">
        <?php foreach ($items as $i): ?>
            <div class="oas-item">
                <div class="oas-thumb"><?php if (!empty($i['image'])): ?><img src="<?= e(img_url($i['image'], 'sm')) ?>" alt="" width="56" height="56" loading="lazy"><?php endif; ?></div>
                <div><b><?= e($i['product_name']) ?></b><br><small class="muted"><?= e($i['variation_sku']) ?> · <?= e($i['color'] ?: '-') ?> / <?= e($i['size'] ?: '-') ?></small></div>
                <div class="oas-qty"><?= (int)$i['quantity'] ?> × <?= rupiah($i['unit_price']) ?></div>
                <div class="oas-sub"><b><?= rupiah($i['subtotal']) ?></b></div>
            </div>
        <?php endforeach; ?>
        </div>
        <dl class="oas-totals"><dt>Subtotal</dt><dd><?= rupiah($o['subtotal']) ?></dd><dt>Ongkir</dt><dd><?= rupiah($o['shipping_cost']) ?></dd>
            <?php if ((float)$o['discount_amount'] > 0): ?><dt>Diskon</dt><dd>− <?= rupiah($o['discount_amount']) ?></dd><?php endif; ?>
            <dt>Total</dt><dd><b><?= rupiah($o['total_price']) ?></b></dd></dl>
        <?php if ($o['notes']): ?><p class="oas-note"><b>Catatan pembeli:</b> <?= e($o['notes']) ?></p><?php endif; ?>
        <?php if ($o['cancel_reason']): ?><p class="oas-note bad"><b>Dibatalkan:</b> <?= e($o['cancel_reason']) ?></p><?php endif; ?>
    </section>

    <section class="card no-print"><h2>Linimasa</h2>
        <?php if (!$timeline): ?><p class="muted">Belum ada catatan perubahan.</p><?php endif; ?>
        <?php foreach ($timeline as $t): $nd = json_decode((string)$t['new_data'], true) ?: []; $od = json_decode((string)$t['old_data'], true) ?: []; ?>
            <div class="oas-feed-row"><span class="dot"></span><div>
                <b><?= e($t['action'] === 'PAYMENT_VERIFY' ? 'Pembayaran diverifikasi' : (isset($nd['status']) ? 'Status → ' . status_label($nd['status']) : $t['action'])) ?></b>
                <?php if (isset($od['status']) && isset($nd['status'])): ?><small>dari <?= e(status_label($od['status'])) ?></small><?php endif; ?>
                <?php if (!empty($nd['tracking'])): ?><small><?= e($nd['courier'] ?? '') ?> · resi <?= e($nd['tracking']) ?></small><?php endif; ?>
                <?php if (!empty($nd['reason'])): ?><small>Alasan: <?= e($nd['reason']) ?></small><?php endif; ?>
                <?php if (!empty($nd['ref'])): ?><small>Referensi: <?= e($nd['ref']) ?></small><?php endif; ?>
                <small><?= e($t['uname'] ?: 'Sistem') ?> · <?= e(fmt_dt($t['created_at'])) ?></small></div></div>
        <?php endforeach; ?>
    </section>
</div>

<aside class="oas-side">
    <section class="card"><h2>Pembeli &amp; alamat</h2>
        <p><b><?= e($o['buyer']) ?></b><br><small class="muted"><?= e($o['buyer_email']) ?></small></p>
        <?php if ($addr): ?><p style="margin-top:8px"><b><?= e($addr['recipient_name']) ?></b> · <?= e($addr['phone']) ?><br><?= e($addr['address']) ?><?= $addr['village'] ? ', ' . e($addr['village']) : '' ?><?= $addr['district'] ? ', ' . e($addr['district']) : '' ?><br><?= e($addr['city']) ?>, <?= e($addr['province']) ?> <?= e($addr['postal_code']) ?></p>
        <?php else: ?><p class="muted">Alamat pengiriman belum tersedia.</p><?php endif; ?>
    </section>

    <section class="card"><h2>Pembayaran</h2>
        <?php if (!$pays): ?><p class="muted">Belum ada pembayaran.</p><?php endif; ?>
        <?php foreach ($pays as $p): ?><p><?= badge($p['status']) ?> <b><?= rupiah($p['amount']) ?></b><br><small class="muted"><?= e(str_replace('_', ' ', $p['payment_method'])) ?> · <?= e($p['payment_gateway'] ?: '-') ?> · <?= e($p['transaction_id'] ?: '') ?><?= $p['payment_reference'] ? ' · ref ' . e($p['payment_reference']) : '' ?><br><?= e(fmt_dt($p['paid_at'])) ?></small></p><?php endforeach; ?>
    </section>

    <section class="card"><h2>Pengiriman</h2>
        <?php if (!$ship): ?><p class="muted">Belum dikirim.</p>
        <?php else: ?><p><?= badge($ship['status']) ?> <b><?= e($ship['courier']) ?></b><?= $ship['service'] ? ' · ' . e($ship['service']) : '' ?><br>Resi: <b><?= e($ship['tracking_number'] ?: '-') ?></b><br><small class="muted">Dikirim <?= e(fmt_dt($ship['shipped_at'])) ?><?= $ship['delivered_at'] ? ' · diterima ' . e(fmt_dt($ship['delivered_at'])) : '' ?></small><?= $ship['notes'] ? '<br><small>' . e($ship['notes']) . '</small>' : '' ?></p><?php endif; ?>
    </section>

    <?php if ($relTasks): ?><section class="card no-print"><h2>Tugas terkait</h2><?php foreach ($relTasks as $t): ?><p><a class="text-link" href="office.php?tab=tasks&amp;task=<?= (int)$t['id'] ?>"><?= e($t['title']) ?></a> <?= badge($t['status']) ?></p><?php endforeach; ?></section><?php endif; ?>

    <?php if ($next || ($mgmt && $o['status'] === 'pending' && $o['payment_status'] === 'pending')): ?>
    <section class="card no-print oas-actions"><h2>Tindakan</h2>
        <?php if ($mgmt && $o['status'] === 'pending' && $o['payment_status'] === 'pending'): ?>
        <form method="post" id="bayar"><?= csrf_field() ?><input type="hidden" name="action" value="order_paid"><input type="hidden" name="order_id" value="<?= $id ?>"><input type="hidden" name="back" value="<?= e($self) ?>">
            <label for="ref">Verifikasi pembayaran manual</label><input id="ref" name="ref" required maxlength="100" placeholder="No. bukti transfer / referensi bank">
            <button class="btn-sm primary" onclick="return confirm('Tandai pesanan ini LUNAS?')">Tandai lunas &amp; proses</button></form><hr>
        <?php endif; ?>
        <?php if (in_array('processing', $next, true)): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="order_change"><input type="hidden" name="order_id" value="<?= $id ?>"><input type="hidden" name="to" value="processing"><input type="hidden" name="back" value="<?= e($self) ?>"><button class="btn-sm primary">Proses pesanan</button></form><hr>
        <?php endif; ?>
        <?php if (in_array('shipped', $next, true)): ?>
        <form method="post" id="kirim"><?= csrf_field() ?><input type="hidden" name="action" value="order_change"><input type="hidden" name="order_id" value="<?= $id ?>"><input type="hidden" name="to" value="shipped"><input type="hidden" name="back" value="<?= e($self) ?>">
            <label for="courier">Kirim pesanan</label>
            <select id="courier" name="courier" required><option value="">Pilih kurir…</option><?php foreach (OAS_COURIERS as $c): ?><option><?= e($c) ?></option><?php endforeach; ?></select>
            <input name="service" placeholder="Layanan (mis. REG, YES)" maxlength="50" aria-label="Layanan">
            <input name="tracking" required placeholder="Nomor resi" maxlength="40" aria-label="Nomor resi" style="text-transform:uppercase">
            <input name="ship_note" placeholder="Catatan pengiriman (opsional)" maxlength="200" aria-label="Catatan">
            <button class="btn-sm primary">Tandai dikirim</button></form><hr>
        <?php endif; ?>
        <?php if (in_array('completed', $next, true)): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="order_change"><input type="hidden" name="order_id" value="<?= $id ?>"><input type="hidden" name="to" value="completed"><input type="hidden" name="back" value="<?= e($self) ?>"><button class="btn-sm primary" onclick="return confirm('Tandai pesanan selesai (sudah diterima pembeli)?')">Tandai selesai</button></form><hr>
        <?php endif; ?>
        <?php if (in_array('cancelled', $next, true)): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="order_change"><input type="hidden" name="order_id" value="<?= $id ?>"><input type="hidden" name="to" value="cancelled"><input type="hidden" name="back" value="<?= e($self) ?>">
            <label for="reason">Batalkan pesanan</label><input id="reason" name="reason" required maxlength="255" placeholder="Alasan pembatalan (wajib)">
            <small class="muted"><?= $o['payment_status'] === 'paid' ? 'Dana ditandai dikembalikan dan stok dikembalikan.' : 'Stok akan dikembalikan.' ?></small>
            <button class="btn-sm danger" onclick="return confirm('Batalkan pesanan ini? Tindakan tidak dapat dibatalkan.')">Batalkan pesanan</button></form>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</aside>
</div>
<?php include 'layout_bottom.php'; ?>
