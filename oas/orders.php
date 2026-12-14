<?php
defined('OAS') || exit;
$f = (string)($_GET['f'] ?? 'all');
$filters = ['all' => 'Semua', 'unpaid' => 'Menunggu bayar', 'ship' => 'Perlu dikirim', 'shipped' => 'Dikirim', 'done' => 'Selesai', 'cancel' => 'Dibatalkan'];
if (!isset($filters[$f])) { $f = 'all'; }
$q = trim((string)($_GET['q'] ?? ''));
$from = preg_match('~^\d{4}-\d{2}-\d{2}$~', (string)($_GET['from'] ?? '')) ? $_GET['from'] : '';
$to = preg_match('~^\d{4}-\d{2}-\d{2}$~', (string)($_GET['to'] ?? '')) ? $_GET['to'] : '';
$page = max(1, (int)($_GET['page'] ?? 1)); $per = 20;

$where = []; $p = [];
switch ($f) {
    case 'unpaid': $where[] = "o.status='pending' AND o.payment_status='pending'"; break;
    case 'ship': $where[] = "o.status='processing' AND o.payment_status='paid'"; break;
    case 'shipped': $where[] = "o.status='shipped'"; break;
    case 'done': $where[] = "o.status='completed'"; break;
    case 'cancel': $where[] = "o.status='cancelled'"; break;
}
if ($q !== '') { $where[] = '(o.order_number LIKE ? OR u.name LIKE ? OR EXISTS (SELECT 1 FROM shipments s WHERE s.order_id = o.id AND s.tracking_number LIKE ?))'; $like = '%' . $q . '%'; array_push($p, $like, $like, $like); }
if ($from) { $where[] = 'o.created_at >= ?'; $p[] = $from . ' 00:00:00'; }
if ($to) { $where[] = 'o.created_at <= ?'; $p[] = $to . ' 23:59:59'; }
$W = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$cnt = $pdo->prepare("SELECT COUNT(*) FROM orders o JOIN users u ON u.id = o.user_id $W"); $cnt->execute($p); $total = (int)$cnt->fetchColumn();
$st = $pdo->prepare("SELECT o.*, u.name buyer,
        (SELECT COALESCE(SUM(quantity),0) FROM order_items WHERE order_id = o.id) qty,
        (SELECT CONCAT_WS('|', courier, COALESCE(tracking_number,'')) FROM shipments WHERE order_id = o.id ORDER BY id DESC LIMIT 1) ship
    FROM orders o JOIN users u ON u.id = o.user_id $W ORDER BY (o.status='processing' AND o.payment_status='paid') DESC, o.created_at DESC LIMIT $per OFFSET " . (($page - 1) * $per));
$st->execute($p); $rows = $st->fetchAll();

$counts = ['all' => 0, 'unpaid' => 0, 'ship' => 0, 'shipped' => 0, 'done' => 0, 'cancel' => 0];
foreach ($pdo->query("SELECT status, payment_status, COUNT(*) c FROM orders GROUP BY status, payment_status")->fetchAll() as $r) {
    $counts['all'] += $r['c'];
    if ($r['status'] === 'pending' && $r['payment_status'] === 'pending') { $counts['unpaid'] += $r['c']; }
    if ($r['status'] === 'processing' && $r['payment_status'] === 'paid') { $counts['ship'] += $r['c']; }
    if ($r['status'] === 'shipped') { $counts['shipped'] += $r['c']; }
    if ($r['status'] === 'completed') { $counts['done'] += $r['c']; }
    if ($r['status'] === 'cancelled') { $counts['cancel'] += $r['c']; }
}
$base = ['tab' => 'orders', 'q' => $q, 'from' => $from, 'to' => $to];
$self = oas_url(['tab' => 'orders', 'f' => $f === 'all' ? null : $f, 'q' => $q, 'from' => $from, 'to' => $to, 'page' => $page > 1 ? $page : null]);
?>
<div class="chips">
    <?php foreach ($filters as $k => $lbl): ?><a class="chip <?= $f === $k ? 'on' : '' ?>" href="<?= e(oas_url($base + ['f' => $k === 'all' ? null : $k])) ?>"><?= e($lbl) ?> (<?= $counts[$k] ?>)</a><?php endforeach; ?>
</div>
<form method="get" class="card oas-filter">
    <input type="hidden" name="tab" value="orders"><input type="hidden" name="f" value="<?= e($f) ?>">
    <div><label for="oq">Cari</label><input id="oq" name="q" value="<?= e($q) ?>" placeholder="No. pesanan, pembeli, atau resi"></div>
    <div><label for="ofrom">Dari</label><input id="ofrom" type="date" name="from" value="<?= e($from) ?>"></div>
    <div><label for="oto">Sampai</label><input id="oto" type="date" name="to" value="<?= e($to) ?>"></div>
    <button class="btn-sm primary">Terapkan</button><a class="btn-sm" href="office.php?tab=orders">Reset</a>
    <?php if ($mgmt && $counts['unpaid']): ?><button class="btn-sm" form="expireForm" onclick="return confirm('Batalkan semua pesanan belum dibayar lebih dari 24 jam dan kembalikan stoknya?')" style="margin-left:auto">Batalkan pesanan kedaluwarsa</button><?php endif; ?>
</form>
<?php if ($mgmt): ?><form id="expireForm" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="orders_expire"><input type="hidden" name="back" value="<?= e($self) ?>"></form><?php endif; ?>

<div class="card" style="padding:0;overflow:hidden">
<?php if (!$rows): ?><div class="empty-state" style="padding:36px;text-align:center"><h3>Tidak ada pesanan</h3><p class="muted">Ubah filter atau kata kunci pencarian.</p></div><?php else: ?>
<div class="table-wrap"><table class="eis-stack oas-table"><thead><tr><th>Pesanan</th><th>Pembeli</th><th>Item</th><th>Total</th><th>Status</th><th>Pembayaran</th><th>Pengiriman</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $o): [$courier, $resi] = array_pad(explode('|', (string)$o['ship'], 2), 2, ''); $ready = $o['status'] === 'processing' && $o['payment_status'] === 'paid'; ?>
    <tr class="<?= $ready ? 'oas-hot' : '' ?>">
        <td data-label="Pesanan"><a class="text-link" href="order_detail.php?id=<?= (int)$o['id'] ?>"><b><?= e($o['order_number']) ?></b></a><br><small class="muted"><?= e(date('d M Y H:i', strtotime($o['created_at']))) ?></small></td>
        <td data-label="Pembeli"><?= e($o['buyer']) ?></td>
        <td data-label="Item"><?= (int)$o['qty'] ?> pcs</td>
        <td data-label="Total"><b><?= rupiah($o['total_price']) ?></b></td>
        <td data-label="Status"><?= badge($o['status']) ?></td>
        <td data-label="Pembayaran"><?= badge($o['payment_status']) ?></td>
        <td data-label="Pengiriman"><?= $courier ? e($courier) . ($resi ? '<br><small>' . e($resi) . '</small>' : '') : '<span class="muted">—</span>' ?></td>
        <td data-label="Aksi" class="oas-act">
            <?php if ($ready): ?><a class="btn-sm primary" href="order_detail.php?id=<?= (int)$o['id'] ?>#kirim">Kirim…</a>
            <?php elseif ($o['status'] === 'shipped'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="order_change"><input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>"><input type="hidden" name="to" value="completed"><input type="hidden" name="back" value="<?= e($self) ?>"><button class="btn-sm primary" onclick="return confirm('Tandai pesanan ini selesai (diterima pembeli)?')">Tandai selesai</button></form>
            <?php elseif ($o['status'] === 'pending' && $mgmt): ?><a class="btn-sm" href="order_detail.php?id=<?= (int)$o['id'] ?>#bayar">Verifikasi bayar</a>
            <?php else: ?><a class="btn-sm" href="order_detail.php?id=<?= (int)$o['id'] ?>">Detail</a><?php endif; ?>
        </td>
    </tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</div>
<?= oas_pager($total, $per, $page, ['tab' => 'orders', 'f' => $f === 'all' ? null : $f, 'q' => $q, 'from' => $from, 'to' => $to]) ?>
