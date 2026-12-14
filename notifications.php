<?php
require_once 'db.php';
require_once 'functions.php';
require_once 'oas_functions.php';
$u = login_required($pdo);
$uid = (int)$u['id'];

// Buka notifikasi: tandai dibaca lalu arahkan ke halaman terkait
if (isset($_GET['go'])) {
    $s = $pdo->prepare('SELECT * FROM notifications WHERE id = ? AND user_id = ?');
    $s->execute([(int)$_GET['go'], $uid]);
    if ($n = $s->fetch()) {
        $pdo->prepare('UPDATE notifications SET is_read=1, read_at=COALESCE(read_at,NOW()) WHERE id=?')->execute([$n['id']]);
        go(oas_notification_link($n) ?: 'notifications.php');
    }
    go('notifications.php');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $a = $_POST['action'] ?? '';
    if ($a === 'read') { $pdo->prepare('UPDATE notifications SET is_read=1, read_at=NOW() WHERE id=? AND user_id=?')->execute([(int)($_POST['id'] ?? 0), $uid]); }
    if ($a === 'all') { $pdo->prepare('UPDATE notifications SET is_read=1, read_at=NOW() WHERE user_id=? AND is_read=0')->execute([$uid]); flash('success', 'Semua notifikasi ditandai dibaca.'); }
    go('notifications.php' . (!empty($_POST['f']) && $_POST['f'] === 'unread' ? '?f=unread' : ''));
}

$f = ($_GET['f'] ?? '') === 'unread' ? 'unread' : 'all';
$page = max(1, (int)($_GET['page'] ?? 1)); $per = 20;
$W = 'user_id = ?' . ($f === 'unread' ? ' AND is_read = 0' : '');
$c = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE $W"); $c->execute([$uid]); $total = (int)$c->fetchColumn();
$unread = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0'); $unread->execute([$uid]); $unread = (int)$unread->fetchColumn();
$s = $pdo->prepare("SELECT * FROM notifications WHERE $W ORDER BY created_at DESC, id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
$s->execute([$uid]); $rows = $s->fetchAll();
$typeLabel = ['order' => 'Pesanan', 'payment' => 'Pembayaran', 'task' => 'Tugas', 'approval' => 'Persetujuan', 'review_photo' => 'Foto ulasan', 'knowledge_request' => 'Pengetahuan', 'alert' => 'Peringatan', 'expert_system' => 'Sistem pakar'];

$pageTitle = 'Notifikasi';
include 'layout_top.php';
?>
<div class="head"><div><h1>Notifikasi</h1><p><?= $unread ? $unread . ' belum dibaca' : 'Semua sudah dibaca' ?></p></div>
    <?php if ($unread): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="all"><input type="hidden" name="f" value="<?= e($f) ?>"><button class="btn-sm secondary">Tandai semua dibaca</button></form><?php endif; ?></div>
<div class="chips"><a class="chip <?= $f === 'all' ? 'on' : '' ?>" href="notifications.php">Semua</a><a class="chip <?= $f === 'unread' ? 'on' : '' ?>" href="notifications.php?f=unread">Belum dibaca (<?= $unread ?>)</a></div>
<?php if (!$rows): ?><div class="card" style="text-align:center;padding:36px"><h3><?= $f === 'unread' ? 'Tidak ada yang belum dibaca' : 'Belum ada notifikasi' ?></h3><p class="muted">Pemberitahuan tentang pesanan, tugas, dan persetujuan akan muncul di sini.</p></div><?php endif; ?>
<div class="oas-notifs">
<?php foreach ($rows as $n): $link = oas_notification_link($n); ?>
    <div class="card oas-notif <?= !$n['is_read'] ? 'unread' : '' ?>">
        <div class="oas-notif-body">
            <span class="oas-notif-type"><?= e($typeLabel[$n['type']] ?? ucfirst($n['type'])) ?></span>
            <b><?= e($n['title'] ?: $n['type']) ?></b>
            <p><?= e($n['message']) ?></p>
            <small class="muted"><?= e(time_ago($n['created_at'])) ?></small>
        </div>
        <div class="oas-notif-act">
            <?php if ($link): ?><a class="btn-sm primary" href="notifications.php?go=<?= (int)$n['id'] ?>">Buka</a><?php endif; ?>
            <?php if (!$n['is_read']): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="read"><input type="hidden" name="id" value="<?= (int)$n['id'] ?>"><input type="hidden" name="f" value="<?= e($f) ?>"><button class="btn-sm">Tandai dibaca</button></form><?php endif; ?>
        </div>
    </div>
<?php endforeach; ?>
</div>
<?= oas_pager($total, $per, $page, ['f' => $f === 'unread' ? 'unread' : null], 'notifications.php') ?>
<?php include 'layout_bottom.php'; ?>
