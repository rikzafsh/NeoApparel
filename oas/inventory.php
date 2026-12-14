<?php
defined('OAS') || exit;
$view = ($_GET['view'] ?? '') === 'history' ? 'history' : 'stock';
$q = trim((string)($_GET['q'] ?? ''));
$low = !empty($_GET['low']);
$page = max(1, (int)($_GET['page'] ?? 1)); $per = 25;
$modes = ['in' => 'Barang masuk (+)', 'damage' => 'Rusak (−)', 'loss' => 'Hilang (−)', 'set' => 'Stok opname (set jumlah)'];
$typeLabel = ['purchase' => 'Pembelian', 'sale' => 'Penjualan', 'return' => 'Pengembalian', 'adjustment' => 'Penyesuaian', 'damage' => 'Rusak', 'loss' => 'Hilang', 'restock' => 'Barang masuk'];
?>
<div class="chips">
    <a class="chip <?= $view === 'stock' ? 'on' : '' ?>" href="office.php?tab=inventory">Stok saat ini</a>
    <a class="chip <?= $view === 'history' ? 'on' : '' ?>" href="office.php?tab=inventory&amp;view=history">Riwayat pergerakan</a>
</div>
<form method="get" class="card oas-filter">
    <input type="hidden" name="tab" value="inventory"><input type="hidden" name="view" value="<?= e($view) ?>">
    <div><label for="iq">Cari produk / SKU</label><input id="iq" name="q" value="<?= e($q) ?>" placeholder="mis. kemeja, KMJ-001"></div>
    <?php if ($view === 'stock'): ?><div style="flex:0 0 auto;min-width:0"><label>&nbsp;</label><label style="text-transform:none;letter-spacing:0;font-size:13px;display:flex;gap:6px;align-items:center"><input type="checkbox" name="low" value="1" <?= $low ? 'checked' : '' ?> style="width:auto"> Hanya stok ≤ <?= OAS_STOCK_LOW ?></label></div><?php endif; ?>
    <button class="btn-sm primary">Terapkan</button><a class="btn-sm" href="office.php?tab=inventory&amp;view=<?= e($view) ?>">Reset</a>
</form>

<?php if ($view === 'stock'):
    $where = []; $p = [];
    if ($q !== '') { $where[] = '(p.name LIKE ? OR v.sku LIKE ?)'; $p[] = "%$q%"; $p[] = "%$q%"; }
    if ($low) { $where[] = 'v.stock <= ' . OAS_STOCK_LOW; }
    $W = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $c = $pdo->prepare("SELECT COUNT(*) FROM product_variations v JOIN products p ON p.id = v.product_id $W"); $c->execute($p); $total = (int)$c->fetchColumn();
    $s = $pdo->prepare("SELECT v.*, p.name product_name FROM product_variations v JOIN products p ON p.id = v.product_id $W ORDER BY v.stock ASC, p.name, v.color, v.size LIMIT $per OFFSET " . (($page - 1) * $per));
    $s->execute($p); $rows = $s->fetchAll();
    $self = oas_url(['tab' => 'inventory', 'q' => $q, 'low' => $low ? 1 : null, 'page' => $page > 1 ? $page : null]);
?>
<div class="card" style="padding:0;overflow:hidden">
<?php if (!$rows): ?><div style="padding:32px;text-align:center" class="muted">Tidak ada variasi yang cocok.</div><?php else: ?>
<div class="table-wrap"><table class="eis-stack oas-table"><thead><tr><th>Produk</th><th>SKU</th><th>Variasi</th><th>Stok</th><th>Penyesuaian</th></tr></thead><tbody>
<?php foreach ($rows as $v): $tone = (int)$v['stock'] === 0 ? 'danger' : ((int)$v['stock'] <= OAS_STOCK_LOW ? 'warning' : 'success'); ?>
    <tr>
        <td data-label="Produk"><b><?= e($v['product_name']) ?></b></td>
        <td data-label="SKU"><?= e($v['sku']) ?></td>
        <td data-label="Variasi"><?= e($v['color'] ?: '-') ?> / <?= e($v['size'] ?: '-') ?></td>
        <td data-label="Stok"><span class="status-pill <?= $tone ?>"><?= (int)$v['stock'] ?><?= (int)$v['stock'] === 0 ? ' · habis' : '' ?></span></td>
        <td data-label="Penyesuaian">
            <form method="post" class="oas-adj"><?= csrf_field() ?><input type="hidden" name="action" value="stock_move"><input type="hidden" name="variation_id" value="<?= (int)$v['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>">
                <select name="mode" aria-label="Jenis"><?php foreach ($modes as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select>
                <input type="number" name="qty" min="0" required placeholder="Jml" aria-label="Jumlah" style="width:76px">
                <input name="note" placeholder="Catatan / alasan" maxlength="200" aria-label="Catatan">
                <button class="btn-sm primary">Simpan</button></form></td>
    </tr>
<?php endforeach; ?></tbody></table></div><?php endif; ?></div>
<?= oas_pager($total, $per, $page, ['tab' => 'inventory', 'q' => $q, 'low' => $low ? 1 : null]) ?>

<?php else:
    $where = []; $p = [];
    if ($q !== '') { $where[] = '(p.name LIKE ? OR v.sku LIKE ?)'; $p[] = "%$q%"; $p[] = "%$q%"; }
    $W = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $c = $pdo->prepare("SELECT COUNT(*) FROM inventory_movements m JOIN product_variations v ON v.id = m.variation_id JOIN products p ON p.id = v.product_id $W"); $c->execute($p); $total = (int)$c->fetchColumn();
    $s = $pdo->prepare("SELECT m.*, v.sku, v.color, v.size, p.name product_name, u.name uname FROM inventory_movements m JOIN product_variations v ON v.id = m.variation_id JOIN products p ON p.id = v.product_id LEFT JOIN users u ON u.id = m.created_by $W ORDER BY m.id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
    $s->execute($p); $rows = $s->fetchAll();
?>
<div class="card" style="padding:0;overflow:hidden">
<?php if (!$rows): ?><div style="padding:32px;text-align:center" class="muted">Belum ada riwayat.</div><?php else: ?>
<div class="table-wrap"><table class="eis-stack oas-table"><thead><tr><th>Waktu</th><th>Produk</th><th>Jenis</th><th>Perubahan</th><th>Stok</th><th>Oleh</th><th>Catatan</th></tr></thead><tbody>
<?php foreach ($rows as $m): ?>
    <tr>
        <td data-label="Waktu"><?= e(fmt_dt($m['created_at'])) ?></td>
        <td data-label="Produk"><b><?= e($m['product_name']) ?></b><br><small class="muted"><?= e($m['sku']) ?> · <?= e($m['color'] ?: '-') ?> / <?= e($m['size'] ?: '-') ?></small></td>
        <td data-label="Jenis"><?= e($typeLabel[$m['movement_type']] ?? $m['movement_type']) ?></td>
        <td data-label="Perubahan"><b style="color:<?= (int)$m['quantity'] >= 0 ? '#16794c' : '#c6003b' ?>"><?= (int)$m['quantity'] > 0 ? '+' : '' ?><?= (int)$m['quantity'] ?></b></td>
        <td data-label="Stok"><?= (int)$m['stock_before'] ?> → <b><?= (int)$m['stock_after'] ?></b></td>
        <td data-label="Oleh"><?= e($m['uname'] ?: 'Sistem') ?></td>
        <td data-label="Catatan"><?= e($m['notes'] ?: '-') ?><?php if ($m['reference_type'] === 'order' && $m['reference_id']): ?> · <a class="text-link" href="order_detail.php?id=<?= (int)$m['reference_id'] ?>">pesanan</a><?php endif; ?></td>
    </tr>
<?php endforeach; ?></tbody></table></div><?php endif; ?></div>
<?= oas_pager($total, $per, $page, ['tab' => 'inventory', 'view' => 'history', 'q' => $q]) ?>
<?php endif; ?>
