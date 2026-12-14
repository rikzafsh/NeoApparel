<?php
defined('OAS') || exit;
$one = fn(string $sql, array $p = []) => (function () use ($pdo, $sql, $p) { $s = $pdo->prepare($sql); $s->execute($p); return (int)$s->fetchColumn(); })();
$toShip = $one("SELECT COUNT(*) FROM orders WHERE status='processing' AND payment_status='paid'");
$unpaid = $one("SELECT COUNT(*) FROM orders WHERE status='pending' AND payment_status='pending'");
$stale = $one("SELECT COUNT(*) FROM orders WHERE status='pending' AND payment_status='pending' AND created_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)");
$inTransit = $one("SELECT COUNT(*) FROM orders WHERE status='shipped'");
$lowStock = $one('SELECT COUNT(*) FROM product_variations WHERE stock <= ?', [OAS_STOCK_LOW]);
$myOpen = $one("SELECT COUNT(*) FROM tasks WHERE assignee_id = ? AND status IN ('pending','in_progress')", [$uid]);
$myLate = $one("SELECT COUNT(*) FROM tasks WHERE assignee_id = ? AND status IN ('pending','in_progress') AND due_date < NOW()", [$uid]);
$pendApp = oas_pending_approval_count($pdo, $uid);
$myRejected = $one("SELECT COUNT(*) FROM documents WHERE owner_id = ? AND status = 'draft' AND EXISTS (SELECT 1 FROM approvals a WHERE a.document_id = documents.id AND a.status = 'rejected')", [$uid]);
$cards = [
    ['Perlu dikirim', $toShip, 'Sudah dibayar, menunggu dikemas dan dikirim', oas_url(['tab' => 'orders', 'f' => 'ship']), $toShip ? 'warn' : ''],
    ['Menunggu pembayaran', $unpaid, $stale ? $stale . ' lewat 24 jam' : 'Belum ada yang kedaluwarsa', oas_url(['tab' => 'orders', 'f' => 'unpaid']), $stale ? 'warn' : ''],
    ['Dalam pengiriman', $inTransit, 'Menunggu dikonfirmasi selesai', oas_url(['tab' => 'orders', 'f' => 'shipped']), ''],
    ['Stok menipis', $lowStock, 'Stok ≤ ' . OAS_STOCK_LOW . ' unit', oas_url(['tab' => 'inventory', 'low' => 1]), $lowStock ? 'warn' : ''],
    ['Tugas saya', $myOpen, $myLate ? $myLate . ' terlambat' : 'Tidak ada yang terlambat', oas_url(['tab' => 'tasks', 'v' => 'mine']), $myLate ? 'bad' : ''],
];
if ($mgmt) { $cards[] = ['Menunggu persetujuan', $pendApp, 'Dokumen yang perlu keputusan Anda', oas_url(['tab' => 'approvals']), $pendApp ? 'warn' : '']; }
else { $cards[] = ['Dokumen perlu revisi', $myRejected, 'Ditolak, perbaiki lalu ajukan ulang', oas_url(['tab' => 'documents', 'st' => 'draft']), $myRejected ? 'warn' : '']; }
$acts = $pdo->query("SELECT a.*, u.name uname FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id WHERE a.table_name IN ('orders','tasks','documents','product_variations') ORDER BY a.id DESC LIMIT 12")->fetchAll();
$actLabel = ['STATUS_CHANGE' => 'mengubah status', 'STOCK_ADJUST' => 'menyesuaikan stok', 'CREATE' => 'membuat', 'UPDATE' => 'memperbarui', 'PAYMENT_VERIFY' => 'memverifikasi pembayaran', 'RESUBMIT' => 'mengajukan ulang', 'ARCHIVE' => 'mengarsipkan', 'DELETE' => 'menghapus', 'APPROVAL_APPROVED' => 'menyetujui', 'APPROVAL_REJECTED' => 'menolak', 'ORDERS_EXPIRE' => 'membatalkan pesanan kedaluwarsa'];
$tblLabel = ['orders' => 'pesanan', 'tasks' => 'tugas', 'documents' => 'dokumen', 'product_variations' => 'stok'];
?>
<?php
$annNew = $pdo->prepare('SELECT a.id, a.title FROM announcements a WHERE (a.expires_at IS NULL OR a.expires_at > NOW()) AND a.author_id <> ? AND NOT EXISTS (SELECT 1 FROM announcement_reads r WHERE r.announcement_id = a.id AND r.user_id = ?) ORDER BY a.pinned DESC, a.created_at DESC LIMIT 3');
$annNew->execute([$uid, $uid]); $annNew = $annNew->fetchAll();
$todayItems = oas_calendar_items($pdo, $uid, date('Y-m-d'), date('Y-m-d'))[date('Y-m-d')] ?? [];
$msgUnread = oas_msg_unread_total($pdo, $uid);
?>
<?php if ($annNew || $todayItems || $msgUnread): ?>
<div class="card oas-today">
    <?php foreach ($annNew as $a): ?><a class="oas-today-row" href="office.php?tab=announcements"><span class="status-pill info">Pengumuman</span> <?= e($a['title']) ?></a><?php endforeach; ?>
    <?php if ($msgUnread): ?><a class="oas-today-row" href="office.php?tab=messages"><span class="status-pill warning">Pesan</span> <?= (int)$msgUnread ?> pesan belum dibaca</a><?php endif; ?>
    <?php foreach (array_slice($todayItems, 0, 5) as $i): ?><a class="oas-today-row" href="<?= e($i['type'] === 'task' ? oas_url(['tab' => 'tasks', 'task' => $i['id']]) : ($i['type'] === 'event' ? oas_url(['tab' => 'calendar', 'ev' => $i['id']]) : oas_url(['tab' => 'calendar']))) ?>"><span class="status-pill <?= $i['type'] === 'task' ? 'success' : 'neutral' ?>">Hari ini</span> <?= e($i['title']) ?> <small class="muted"><?= $i['all_day'] ? 'sepanjang hari' : e(date('H:i', strtotime($i['start']))) ?></small></a><?php endforeach; ?>
</div>
<?php endif; ?>
<div class="oas-kpis">
<?php foreach ($cards as [$lbl, $val, $sub, $href, $tone]): ?>
    <a class="oas-kpi <?= $tone ?>" href="<?= e($href) ?>"><span><?= e($lbl) ?></span><b><?= (int)$val ?></b><small><?= e($sub) ?></small></a>
<?php endforeach; ?>
</div>
<div class="card oas-feed"><h2>Aktivitas terbaru</h2>
<?php if (!$acts): ?><p class="muted">Belum ada aktivitas.</p><?php endif; ?>
<?php foreach ($acts as $a): $link = $a['table_name'] === 'orders' && $a['record_id'] ? 'order_detail.php?id=' . (int)$a['record_id'] : null; ?>
    <div class="oas-feed-row"><span class="dot"></span><div><b><?= e($a['uname'] ?: 'Sistem') ?></b> <?= e($actLabel[$a['action']] ?? strtolower($a['action'])) ?> <?= e($tblLabel[$a['table_name']] ?? $a['table_name']) ?>
        <?php if ($link): ?><a class="text-link" href="<?= e($link) ?>">#<?= (int)$a['record_id'] ?></a><?php endif; ?><small><?= e(time_ago($a['created_at'])) ?></small></div></div>
<?php endforeach; ?>
</div>
