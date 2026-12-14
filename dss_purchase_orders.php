<?php
declare(strict_types=1);
require_once __DIR__ . '/dss_functions.php';
$me = dss_require_access();
$pageTitle = 'Purchase Order Supplier';
$error = '';
$success = isset($_GET['cancelled']) ? 'PO dibatalkan.' : '';
$schemaMissing = dss_missing_tables();
$hasV28 = !$schemaMissing && (int)$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='supplier_purchase_orders' AND column_name='evaluation_id'")->fetchColumn() === 1;
$suppliers = $variations = $offers = $purchaseOrders = [];
$form = ['supplier_id' => 0, 'evaluation_id' => 0, 'order_date' => date('Y-m-d'), 'expected_delivery_date' => '', 'shipping_cost' => 0, 'other_cost' => 0, 'notes' => ''];
$rows = [['variation_id' => 0, 'qty' => 1, 'unit_cost' => '']];
$fromEval = null;

if (!$schemaMissing && $hasV28) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            check_csrf();
            dss_guard('po');
            if (($_POST['action'] ?? '') !== 'create_po') throw new RuntimeException('Aksi tidak dikenal.');
            $form = array_merge($form, array_intersect_key($_POST, $form));
            $form['issue'] = $_POST['issue'] ?? '';
            $rows = [];
            foreach ((array)($_POST['item_variation'] ?? []) as $i => $v) $rows[] = ['variation_id' => (int)$v, 'qty' => $_POST['item_qty'][$i] ?? 0, 'unit_cost' => $_POST['item_cost'][$i] ?? ''];
            $items = array_map(static fn($r) => ['variation_id' => $r['variation_id'], 'qty' => $r['qty'], 'unit_cost' => $r['unit_cost']], $rows);
            $poId = dss_po_create($pdo, (int)$me['id'], $form, $items);
            go('dss_po_view.php?id=' . $poId . '&created=1');
        } catch (Throwable $e) { $error = $e->getMessage(); }
    }
    $suppliers = $pdo->query("SELECT id, supplier_code, name FROM suppliers WHERE status='active' ORDER BY name")->fetchAll();
    $variations = dss_variations($pdo);
    $offers = $pdo->query("SELECT supplier_id, variation_id, purchase_price, minimum_order_qty FROM supplier_products WHERE is_active=1 AND (quote_valid_until IS NULL OR quote_valid_until >= CURDATE())")->fetchAll();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' && isset($_GET['evaluation']) && dss_can('po')) {
        $fromEval = dss_evaluation_winner($pdo, (int)$_GET['evaluation']);
        if ($fromEval) {
            $form['supplier_id'] = (int)$fromEval['supplier_id']; $form['evaluation_id'] = (int)$fromEval['id'];
            if ($fromEval['lead_time_days'] !== null) $form['expected_delivery_date'] = date('Y-m-d', strtotime('+' . (int)$fromEval['lead_time_days'] . ' days'));
            $form['shipping_cost'] = (float)($fromEval['shipping_cost'] ?? 0);
            if ($fromEval['target_variation_id']) $rows = [['variation_id' => (int)$fromEval['target_variation_id'], 'qty' => max(1, (int)$fromEval['minimum_order_qty']), 'unit_cost' => $fromEval['purchase_price'] ?? '']];
        } else { $error = 'Evaluasi belum disetujui atau tidak ditemukan.'; }
    }
    $filter = (string)($_GET['status'] ?? '');
    $where = in_array($filter, ['draft', 'ordered', 'partially_received', 'received', 'cancelled'], true) ? 'WHERE po.status=' . $pdo->quote($filter) : '';
    $purchaseOrders = $pdo->query("SELECT po.*, s.name AS supplier_name, s.supplier_code, ev.evaluation_code,
        (SELECT COUNT(*) FROM supplier_purchase_order_items i WHERE i.purchase_order_id=po.id) AS item_count,
        (SELECT COALESCE(SUM(quantity_ordered),0) FROM supplier_purchase_order_items i WHERE i.purchase_order_id=po.id) AS q_ord,
        (SELECT COALESCE(SUM(quantity_received),0) FROM supplier_purchase_order_items i WHERE i.purchase_order_id=po.id) AS q_rec,
        (SELECT COALESCE(SUM(quantity_accepted),0) FROM supplier_purchase_order_items i WHERE i.purchase_order_id=po.id) AS q_acc,
        (SELECT GROUP_CONCAT(CONCAT(p.name,' · ',v.sku) SEPARATOR ', ') FROM supplier_purchase_order_items i JOIN product_variations v ON v.id=i.variation_id JOIN products p ON p.id=v.product_id WHERE i.purchase_order_id=po.id) AS item_labels
        FROM supplier_purchase_orders po JOIN suppliers s ON s.id=po.supplier_id LEFT JOIN dss_evaluations ev ON ev.id=po.evaluation_id $where
        ORDER BY po.order_date DESC, po.id DESC LIMIT 100")->fetchAll();
}
$showForm = dss_can('po') && (isset($_GET['new']) || $_SERVER['REQUEST_METHOD'] === 'POST');
include __DIR__ . '/layout_top.php';
?>
<section class="page-header"><div><div class="eyebrow">DSS · PENGADAAN</div><h1>Purchase order supplier</h1><p class="muted">PO diterbitkan Manager (idealnya dari evaluasi yang disetujui). Staf mencatat penerimaan; barang lolos kualitas otomatis menambah stok.</p></div><div class="page-actions"><a class="btn ghost" href="dss_dashboard.php">← Kembali ke DSS</a><?php if (dss_can('po') && !$showForm): ?><a class="btn primary" href="dss_purchase_orders.php?new=1">+ Buat PO</a><?php endif; ?></div></section>
<?php if ($schemaMissing): ?><div class="alert error">Tabel belum tersedia: <?= e(implode(', ', $schemaMissing)) ?>.</div>
<?php elseif (!$hasV28): ?><div class="alert error">Jalankan <code>sql/11_migration_dss_v28.sql</code> pada <code>db_neo_apparel</code> untuk mengaktifkan PO multi-item dan tautan evaluasi.</div>
<?php else: ?>
<?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?><?php if ($success): ?><div class="alert success"><?= e($success) ?></div><?php endif; ?>
<?php if ($showForm): ?>
<section class="panel-card"><div class="panel-heading"><div><h2>Buat purchase order</h2><p><?= $form['evaluation_id'] ? 'Berasal dari evaluasi yang disetujui — supplier terkunci pada pemenang.' : 'PO manual. Disarankan memakai evaluasi DSS yang sudah disetujui.' ?></p></div><span class="dss-step-badge">PO</span></div>
<form method="post" class="dss-form-grid" id="poForm"><input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="create_po"><input type="hidden" name="evaluation_id" value="<?= (int)$form['evaluation_id'] ?>">
<div class="dss-field full"><label for="po_supplier_id">Supplier <span>*</span></label><select name="supplier_id" id="po_supplier_id" required <?= $form['evaluation_id'] ? 'data-locked="1"' : '' ?>><option value="">Pilih supplier</option><?php foreach ($suppliers as $sp): if ($form['evaluation_id'] && (int)$sp['id'] !== (int)$form['supplier_id']) continue; ?><option value="<?= (int)$sp['id'] ?>" <?= (int)$form['supplier_id'] === (int)$sp['id'] ? 'selected' : '' ?>><?= e($sp['supplier_code'] . ' · ' . $sp['name']) ?></option><?php endforeach; ?></select></div>
<div class="dss-field"><label for="order_date">Tanggal pemesanan <span>*</span></label><input type="date" id="order_date" name="order_date" required value="<?= e($form['order_date']) ?>"></div>
<div class="dss-field"><label for="expected_delivery_date">Estimasi penerimaan</label><input type="date" id="expected_delivery_date" name="expected_delivery_date" value="<?= e($form['expected_delivery_date']) ?>"></div>
<div class="dss-field full"><label>Item pesanan <span>*</span></label>
<div id="poItems"><?php foreach ($rows as $r): ?><div class="po-row" style="display:grid;grid-template-columns:3fr 1fr 1.4fr auto;gap:8px;margin-bottom:6px">
<select name="item_variation[]" class="po-var"><option value="0">Pilih SKU</option><?php foreach ($variations as $v): ?><option value="<?= (int)$v['id'] ?>" <?= (int)$r['variation_id'] === (int)$v['id'] ? 'selected' : '' ?>><?= e(dss_variation_label($v)) ?></option><?php endforeach; ?></select>
<input type="number" name="item_qty[]" min="1" step="1" placeholder="Jumlah" value="<?= e($r['qty']) ?>" class="po-qty"><input type="number" name="item_cost[]" min="0" step="0.01" placeholder="Harga/unit (Rp)" value="<?= e($r['unit_cost']) ?>" class="po-cost"><button type="button" class="btn ghost po-del" aria-label="Hapus baris">×</button></div><?php endforeach; ?></div>
<button type="button" class="btn ghost" id="poAdd">+ Tambah item</button> <span class="muted" id="poSum"></span></div>
<div class="dss-field"><label for="shipping_cost">Biaya kirim (Rp)</label><input type="number" id="shipping_cost" name="shipping_cost" min="0" step="0.01" value="<?= e($form['shipping_cost']) ?>"></div>
<div class="dss-field"><label for="other_cost">Biaya lain (Rp)</label><input type="number" id="other_cost" name="other_cost" min="0" step="0.01" value="<?= e($form['other_cost']) ?>"></div>
<div class="dss-field full"><label for="notes">Catatan</label><textarea name="notes" id="notes" rows="2" maxlength="6000"><?= e($form['notes']) ?></textarea></div>
<div class="dss-field full dss-form-actions"><button type="submit" class="btn ghost">Simpan sebagai draf</button><button type="submit" name="issue" value="1" class="btn primary">Terbitkan PO</button><a href="dss_purchase_orders.php" class="btn ghost">Batal</a></div>
</form></section>
<script>
(function(){const offers=<?= json_encode($offers) ?>;const box=document.getElementById('poItems'),sup=document.getElementById('po_supplier_id');
function price(row){const v=row.querySelector('.po-var').value,s=sup.value,c=row.querySelector('.po-cost');const o=offers.find(x=>x.supplier_id==s&&x.variation_id==v);if(o&&c.value===''){c.value=o.purchase_price;const q=row.querySelector('.po-qty');if(!q.value||q.value==='1')q.value=o.minimum_order_qty;}}
function sum(){let t=0;box.querySelectorAll('.po-row').forEach(r=>{t+=(parseFloat(r.querySelector('.po-qty').value)||0)*(parseFloat(r.querySelector('.po-cost').value)||0)});document.getElementById('poSum').textContent='Subtotal: Rp '+t.toLocaleString('id-ID');}
box.addEventListener('change',e=>{if(e.target.classList.contains('po-var'))price(e.target.closest('.po-row'));sum();});box.addEventListener('input',sum);
box.addEventListener('click',e=>{if(e.target.classList.contains('po-del')&&box.children.length>1){e.target.closest('.po-row').remove();sum();}});
document.getElementById('poAdd').onclick=()=>{const c=box.firstElementChild.cloneNode(true);c.querySelector('.po-var').value='0';c.querySelector('.po-qty').value='1';c.querySelector('.po-cost').value='';box.appendChild(c);};sum();})();
</script>
<?php endif; ?>
<section class="panel-card dss-table-panel"><div class="panel-heading"><div><h2>Riwayat purchase order</h2><p>Hingga 100 PO terbaru.</p></div><span class="dss-table-count"><?= count($purchaseOrders) ?> PO</span></div>
<div class="dss-search-row"><label for="poSearch">Cari PO</label><input type="search" id="poSearch" placeholder="Nomor PO, supplier, produk..."> <select onchange="location.href='dss_purchase_orders.php'+(this.value?'?status='+this.value:'')"><option value="">Semua status</option><?php foreach (['draft','ordered','partially_received','received','cancelled'] as $st): ?><option value="<?= $st ?>" <?= ($_GET['status'] ?? '') === $st ? 'selected' : '' ?>><?= e(dss_status_label($st)) ?></option><?php endforeach; ?></select></div>
<div class="table-wrap"><table class="data-table dss-table" id="poTable"><thead><tr><th>Nomor / tanggal</th><th>Supplier</th><th>Item</th><th>Pesan / diterima / lolos</th><th>Total</th><th>Status</th><th></th></tr></thead><tbody>
<?php foreach ($purchaseOrders as $po): ?><tr data-search="<?= e(mb_strtolower(implode(' ', [$po['po_number'], $po['supplier_name'], $po['item_labels'] ?? '']))) ?>"><td><strong><?= e($po['po_number']) ?></strong><span class="table-secondary">Dipesan <?= e(date('d M Y', strtotime($po['order_date']))) ?></span><?php if ($po['evaluation_code']): ?><span class="table-secondary">Dari <?= e($po['evaluation_code']) ?></span><?php endif; ?></td><td><?= e($po['supplier_name']) ?></td><td><?= (int)$po['item_count'] ?> item<span class="table-secondary"><?= e(mb_strimwidth((string)$po['item_labels'], 0, 70, '…')) ?></span></td><td><?= (int)$po['q_ord'] ?> / <?= (int)$po['q_rec'] ?> / <?= (int)$po['q_acc'] ?></td><td><?= e(dss_money($po['total_amount'])) ?></td><td><span class="dss-status <?= e(dss_status_class($po['status'])) ?>"><?= e(dss_status_label($po['status'])) ?></span></td><td><a class="btn ghost" href="dss_po_view.php?id=<?= (int)$po['id'] ?>">Detail</a></td></tr>
<?php endforeach; ?><?php if (!$purchaseOrders): ?><tr><td colspan="7" class="muted">Belum ada purchase order.</td></tr><?php endif; ?>
</tbody></table></div></section>
<script>document.getElementById('poSearch')?.addEventListener('input',function(){const q=this.value.toLowerCase();document.querySelectorAll('#poTable tbody tr[data-search]').forEach(r=>r.style.display=r.dataset.search.includes(q)?'':'none');});</script>
<?php endif; ?>
<?php include __DIR__ . '/layout_bottom.php'; ?>
