<?php
/** Office / OAS — pusat kerja operasional: ringkasan, pesanan, stok, tugas, dokumen, persetujuan. */
define('OAS', true);
require_once 'db.php';
require_once 'functions.php';
require_once 'es_engine.php';
require_once 'oas_functions.php';

$u = need_role($pdo, ['staff', 'manager', 'admin']);
$mgmt = oas_is_mgmt();
$employees = employee_users($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    flash('error', 'Ukuran file melebihi batas server (' . ini_get('post_max_size') . ').');
    go('office.php?tab=documents');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    require __DIR__ . '/oas/actions.php';
}

$tabs = ['overview' => 'Ringkasan', 'orders' => 'Pesanan', 'inventory' => 'Stok', 'tasks' => 'Tugas', 'documents' => 'Dokumen'];
if ($mgmt) { $tabs['approvals'] = 'Persetujuan'; }
$tab = (string)($_GET['tab'] ?? 'overview');
if (!isset($tabs[$tab])) { $tab = 'overview'; }

$uid = (int)$u['id'];
$badges = [
    'orders' => (int)$pdo->query("SELECT COUNT(*) FROM orders WHERE status='processing' AND payment_status='paid'")->fetchColumn(),
    'tasks' => (function () use ($pdo, $uid) { $s = $pdo->prepare("SELECT COUNT(*) FROM tasks WHERE assignee_id = ? AND status IN ('pending','in_progress')"); $s->execute([$uid]); return (int)$s->fetchColumn(); })(),
    'approvals' => (function () use ($pdo, $uid) { $s = $pdo->prepare("SELECT COUNT(*) FROM approvals WHERE approver_id = ? AND status = 'pending'"); $s->execute([$uid]); return (int)$s->fetchColumn(); })(),
];

$pageTitle = 'Operasional kantor';
include 'layout_top.php';
?>
<div class="head"><div><h1>Operasional kantor</h1><p>Pesanan, stok, tugas, dokumen, dan persetujuan dalam satu tempat.</p></div></div>
<nav class="tabs-nav oas-tabs" aria-label="Bagian OAS">
    <?php foreach ($tabs as $k => $lbl): ?>
        <a class="<?= $tab === $k ? 'on' : '' ?>" href="office.php?tab=<?= $k ?>"><?= e($lbl) ?><?php if (!empty($badges[$k])): ?><span class="oas-count"><?= (int)$badges[$k] ?></span><?php endif; ?></a>
    <?php endforeach; ?>
</nav>
<?php require __DIR__ . '/oas/' . $tab . '.php'; ?>
<?php include 'layout_bottom.php'; ?>
