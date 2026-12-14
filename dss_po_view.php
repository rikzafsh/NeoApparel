<?php
declare(strict_types=1);
require_once __DIR__ . '/dss_functions.php';
$me = dss_require_access();
$pageTitle = 'Detail Purchase Order';
$id = (int)($_GET['id'] ?? 0);
$error = '';
$success = isset($_GET['created']) ? 'PO berhasil dibuat.' : (isset($_GET['done']) ? 'Perubahan PO disimpan.' : '');

$load = static function () use ($pdo, $id): ?array {
    $s = $pdo->prepare("SELECT po.*, s.name AS supplier_name, s.supplier_code, ev.evaluation_code, ev.title AS evaluation_title, cu.name AS creator_name, ou.name AS orderer_name
        FROM supplier_purchase_orders po JOIN suppliers s ON s.id=po.supplier_id LEFT JOIN dss_evaluations ev ON ev.id=po.evaluation_id
        LEFT JOIN users cu ON cu.id=po.created_by LEFT JOIN users ou ON ou.id=po.ordered_by WHERE po.id=?");
    $s->execute([$id]);
    return $s->fetch() ?: null;
};
$po = $id > 0 ? $load() : null;
if (!$po) { http_response_code(404); render_error_page(404, 'PO tidak ditemukan', 'Purchase order yang diminta tidak ada.'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        check_csrf();
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'issue') { dss_guard('po'); dss_po_transition($pdo, $id, 'ordered', (int)$me['id']); go('dss_po_view.php?id=' . $id . '&done=1'); }
        if ($action === 'cancel') { dss_guard('po'); dss_po_transition($pdo, $id, 'cancelled', (int)$me['id'], trim((string)($_POST['reason'] ?? ''))); go('dss_po_view.php?id=' . $id . '&done=1'); }
        if ($action === 'receive') {
            dss_guard('receive');
            $lines = [];
            foreach ((array)($_POST['rec'] ?? []) as $iid => $v) $lines[(int)$iid] = ['received' => $v, 'accepted' => $_POST['acc'][$iid] ?? 0];
            dss_po_receive($pdo, $id, $lines, trim((string)($_POST['received_date'] ?? date('Y-m-d'))), (int)$me['id']);
            go('dss_po_view.php?id=' . $id . '&done=1');
        }
        throw new RuntimeException('Aksi tidak dikenal.');
    } catch (Throwable $e) { $error = $e->getMessage(); $po = $load(); }
}
$it = $pdo->prepare("SELECT i.*, p.name AS product_name, v.sku, v.color, v.size, v.stock FROM supplier_purchase_order_items i JOIN product_variations v ON v.id=i.variation_id JOIN products p ON p.id=v.product_id WHERE i.purchase_order_id=? ORDER BY i.id");
$it->execute([$id]);
$items = $it->fetchAll();
$canReceive = dss_can('receive') && in_array($po['status'], ['ordered', 'partially_received'], true);
include __DIR__ . '/layout_top.php';
?>
<section class="page-header"><div><div class="eyebrow">DSS · PURCHASE ORDER</div><h1><?= e($po['po_number']) ?></h1><p class="muted"><?= e($po['supplier_code'] . ' · ' . $po['supplier_name']) ?> · <span class="dss-status <?= e(dss_status_class($po['status'])) ?>"><?= e(dss_status_label($po['status'])) ?></span></p></div><div class="page-actions"><a class="btn ghost" href="dss_purchase_orders.php">← Semua PO</a><?php if ($po['evaluation_id']): ?><a class="btn secondary" href="dss_evaluation.php?id=<?= (int)$po['evaluation_id'] ?>">Evaluasi <?= e($po['evaluation_code']) ?></a><?php endif; ?></div></section>
<?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?><?php if ($success): ?><div class="alert success"><?= e($success) ?></div><?php endif; ?>
<section class="panel-card"><div class="panel-heading"><div><h2>Ringkasan</h2></div></div>
<p>Tanggal pesan <strong><?= e(date('d M Y', strtotime($po['order_date']))) ?></strong><?php if ($po['expected_delivery_date']): ?> · estimasi <strong><?= e(date('d M Y', strtotime($po['expected_delivery_date']))) ?></strong><?php endif; ?><?php if ($po['received_date']): ?> · diterima terakhir <strong><?= e(date('d M Y', strtotime($po['received_date']))) ?></strong><?php endif; ?></p>
<p class="muted">Dibuat oleh <?= e($po['creator_name'] ?? '-') ?><?= $po['orderer_name'] ? ' · diterbitkan oleh ' . e($po['orderer_name']) : '' ?>.</p>
<p>Subtotal <?= e(dss_money($po['subtotal'])) ?> + kirim <?= e(dss_money($po['shipping_cost'])) ?> + lain <?= e(dss_money($po['other_cost'])) ?> = <strong><?= e(dss_money($po['total_amount'])) ?></strong></p>
<?php if ($po['notes']): ?><p><?= nl2br(e($po['notes'])) ?></p><?php endif; ?></section>

<section class="panel-card dss-table-panel"><div class="panel-heading"><div><h2>Item &amp; penerimaan</h2><p>Jumlah penerimaan bersifat kumulatif. Hanya jumlah <em>lolos kualitas</em> yang menambah stok.</p></div></div>
<form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="receive">
<div class="table-wrap"><table class="data-table dss-table"><thead><tr><th>Produk</th><th>Dipesan</th><th>Harga</th><th>Diterima</th><th>Lolos kualitas</th><th>Stok kini</th></tr></thead><tbody>
<?php foreach ($items as $i): ?><tr><td><?= e($i['product_name'] . ' · ' . $i['sku']) ?><span class="table-secondary"><?= e(trim($i['color'] . ' ' . $i['size'])) ?></span></td><td><?= (int)$i['quantity_ordered'] ?></td><td><?= e(dss_money($i['unit_cost'])) ?></td>
<td><?php if ($canReceive): ?><input type="number" name="rec[<?= (int)$i['id'] ?>]" min="<?= (int)$i['quantity_received'] ?>" max="<?= (int)$i['quantity_ordered'] ?>" value="<?= (int)$i['quantity_received'] ?>" style="width:90px"><?php else: ?><?= (int)$i['quantity_received'] ?><?php endif; ?></td>
<td><?php if ($canReceive): ?><input type="number" name="acc[<?= (int)$i['id'] ?>]" min="<?= (int)$i['quantity_accepted'] ?>" max="<?= (int)$i['quantity_ordered'] ?>" value="<?= (int)$i['quantity_accepted'] ?>" style="width:90px"><?php else: ?><?= (int)$i['quantity_accepted'] ?><?php endif; ?></td><td><?= (int)$i['stock'] ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php if ($canReceive): ?><div class="dss-form-actions" style="margin-top:10px"><label for="received_date">Tanggal penerimaan</label> <input type="date" id="received_date" name="received_date" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>"> <button type="submit" class="btn primary">Catat penerimaan</button></div><?php endif; ?></form></section>

<?php if (dss_can('po') && in_array($po['status'], ['draft', 'ordered'], true)): ?>
<section class="panel-card"><div class="panel-heading"><div><h2>Tindakan Manager</h2></div></div><div style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end">
<?php if ($po['status'] === 'draft'): ?><form method="post" onsubmit="return confirm('Terbitkan PO ini?');"><input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="issue"><button class="btn primary" type="submit">Terbitkan PO</button></form><?php endif; ?>
<form method="post" onsubmit="return confirm('Batalkan PO ini?');"><input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="cancel"><input name="reason" placeholder="Alasan pembatalan" required maxlength="300"> <button class="btn ghost" type="submit">Batalkan PO</button></form></div></section>
<?php endif; ?>
<?php include __DIR__ . '/layout_bottom.php'; ?>
