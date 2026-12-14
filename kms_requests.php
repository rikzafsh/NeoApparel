<?php
declare(strict_types=1);
require 'kms_functions.php';
$user = kms_require_role(['manager', 'admin']);
$uid = (int)$user['id'];
$msg = ''; $err = '';

$names = [];
foreach ($pdo->query('SELECT id, name FROM users')->fetchAll() as $r) { $names[(int)$r['id']] = $r['name']; }
$employees = employee_users($pdo);
$empIds = array_map('intval', array_column($employees, 'id'));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $rid = (int)($_POST['request_id'] ?? 0);
    $act = (string)($_POST['action'] ?? '');
    $st = $pdoKms->prepare('SELECT * FROM kms_knowledge_requests WHERE id = ?'); $st->execute([$rid]); $req = $st->fetch();
    if (!$req) { $err = 'Permintaan tidak ditemukan.'; }
    elseif (in_array($req['status'], ['cancelled'], true)) { $err = 'Permintaan yang dibatalkan pemohon tidak dapat diubah.'; }
    else {
        $old = ['status' => $req['status'], 'assigned' => $req['assigned_to_user_id'], 'knowledge' => $req['resolved_knowledge_id']];
        $reqId = (int)$req['id']; $requester = (int)$req['requester_user_id'];
        switch ($act) {
            case 'assign':
                $to = (int)($_POST['assignee'] ?? 0);
                if ($to > 0 && !in_array($to, $empIds, true)) { $err = 'Penanggung jawab harus karyawan.'; break; }
                $newStatus = ($to > 0 && $req['status'] === 'open') ? 'in_progress' : $req['status'];
                $pdoKms->prepare('UPDATE kms_knowledge_requests SET assigned_to_user_id = ?, status = ? WHERE id = ?')->execute([$to ?: null, $newStatus, $reqId]);
                if ($to > 0) {
                    kms_request_notify($to, 'Anda ditugaskan menjawab permintaan pengetahuan', 'Permintaan "' . $req['title'] . '" (prioritas ' . $req['priority'] . ') ditugaskan kepada Anda.', $reqId);
                    kms_request_notify($requester, 'Permintaan pengetahuan sedang dikerjakan', '"' . $req['title'] . '" ditugaskan kepada ' . ($names[$to] ?? 'tim') . '.', $reqId);
                }
                $msg = $to > 0 ? 'Ditugaskan kepada ' . ($names[$to] ?? '') . '.' : 'Penanggung jawab dilepas.';
                break;
            case 'link':
                $kid = (int)($_POST['knowledge_id'] ?? 0);
                $k = $pdoKms->prepare('SELECT id, title, status FROM kms_knowledge_items WHERE id = ?'); $k->execute([$kid]); $item = $k->fetch();
                if (!$item) { $err = 'Artikel tidak ditemukan.'; break; }
                $pdoKms->prepare("UPDATE kms_knowledge_requests SET resolved_knowledge_id = ?, status = IF(status = 'open', 'in_progress', status) WHERE id = ?")->execute([$kid, $reqId]);
                if ($item['status'] === 'published') { kms_fulfil_requests($pdoKms, $kid, $uid); $msg = 'Artikel ditautkan dan permintaan terpenuhi.'; }
                else { $msg = 'Artikel ditautkan. Permintaan otomatis terpenuhi saat artikel diterbitkan.'; }
                break;
            case 'start':
                $pdoKms->prepare("UPDATE kms_knowledge_requests SET status = 'in_progress' WHERE id = ?")->execute([$reqId]);
                kms_request_notify($requester, 'Permintaan pengetahuan sedang dikerjakan', '"' . $req['title'] . '" mulai dikerjakan.', $reqId);
                $msg = 'Status: dikerjakan.';
                break;
            case 'fulfil':
                $k = $pdoKms->prepare('SELECT status FROM kms_knowledge_items WHERE id = ?'); $k->execute([(int)$req['resolved_knowledge_id']]); $ks = $k->fetchColumn();
                if ($ks !== 'published') { $err = 'Tautkan artikel yang sudah terbit terlebih dahulu.'; break; }
                kms_fulfil_requests($pdoKms, (int)$req['resolved_knowledge_id'], $uid);
                $msg = 'Permintaan ditandai terpenuhi.';
                break;
            case 'reject':
                $note = trim((string)($_POST['note'] ?? ''));
                if ($note === '') { $err = 'Alasan penolakan wajib diisi.'; break; }
                $pdoKms->prepare("UPDATE kms_knowledge_requests SET status = 'rejected', resolution_note = ?, resolved_at = NOW() WHERE id = ?")->execute([mb_substr($note, 0, 500), $reqId]);
                kms_request_notify($requester, 'Permintaan pengetahuan ditolak', '"' . $req['title'] . '" tidak dapat dipenuhi. Alasan: ' . mb_substr($note, 0, 200), $reqId);
                $msg = 'Permintaan ditolak.';
                break;
            case 'reopen':
                $pdoKms->prepare("UPDATE kms_knowledge_requests SET status = 'open', resolution_note = NULL, resolved_at = NULL WHERE id = ?")->execute([$reqId]);
                $msg = 'Permintaan dibuka kembali.';
                break;
            default: $err = 'Aksi tidak dikenal.';
        }
        if (!$err) { audit($pdo, $uid, 'kms_request_' . $act, 'kms_knowledge_requests', $reqId, $old, ['status' => $act]); }
    }
}

$fStatus = $_GET['status'] ?? 'active';
$fPrio = in_array($_GET['priority'] ?? '', ['urgent', 'high', 'medium', 'low'], true) ? $_GET['priority'] : '';
$fWho = in_array($_GET['who'] ?? '', ['unassigned', 'me'], true) ? $_GET['who'] : '';
$where = []; $p = [];
if ($fStatus === 'active') { $where[] = "r.status IN ('open','in_progress')"; }
elseif (in_array($fStatus, ['open', 'in_progress', 'fulfilled', 'rejected', 'cancelled'], true)) { $where[] = 'r.status = ?'; $p[] = $fStatus; }
if ($fPrio) { $where[] = 'r.priority = ?'; $p[] = $fPrio; }
if ($fWho === 'unassigned') { $where[] = 'r.assigned_to_user_id IS NULL'; }
if ($fWho === 'me') { $where[] = 'r.assigned_to_user_id = ?'; $p[] = $uid; }
$q = $pdoKms->prepare('SELECT r.*, c.name category_name, k.title kn_title, k.status kn_status FROM kms_knowledge_requests r
    LEFT JOIN kms_categories c ON c.id = r.category_id LEFT JOIN kms_knowledge_items k ON k.id = r.resolved_knowledge_id'
    . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY FIELD(r.status,'open','in_progress','fulfilled','rejected','cancelled'), FIELD(r.priority,'urgent','high','medium','low'), r.created_at ASC LIMIT 100");
$q->execute($p); $rows = $q->fetchAll();
$cnt = ['open' => 0, 'in_progress' => 0, 'fulfilled' => 0, 'rejected' => 0, 'cancelled' => 0];
foreach ($pdoKms->query('SELECT status, COUNT(*) c FROM kms_knowledge_requests GROUP BY status')->fetchAll() as $r) { $cnt[$r['status']] = (int)$r['c']; }
$articles = $pdoKms->query("SELECT id, title, status FROM kms_knowledge_items WHERE status <> 'archived' ORDER BY updated_at DESC LIMIT 150")->fetchAll();
$prioLabel = ['urgent' => 'Mendesak', 'high' => 'Tinggi', 'medium' => 'Sedang', 'low' => 'Rendah'];
$statusLabel = ['open' => 'Terbuka', 'in_progress' => 'Dikerjakan', 'fulfilled' => 'Terpenuhi', 'rejected' => 'Ditolak', 'cancelled' => 'Dibatalkan'];
$title = 'Antrean permintaan pengetahuan';
include 'kms_layout_top.php';
?>
<div class="page-headline"><div><div class="eyebrow">KNOWLEDGE GAP</div><h1>Antrean permintaan pengetahuan</h1><p>Tugaskan penjawab, tautkan artikel, dan pantau sampai permintaan terpenuhi. Pemohon diberi tahu di setiap perubahan.</p></div></div>
<?php if ($msg): ?><div class="alert alert-success"><?= e($msg) ?></div><?php endif; ?><?php if ($err): ?><div class="alert alert-error"><?= e($err) ?></div><?php endif; ?>

<div class="chips" style="margin-bottom:12px">
    <a class="chip <?= $fStatus === 'active' ? 'on' : '' ?>" href="kms_requests.php">Aktif (<?= $cnt['open'] + $cnt['in_progress'] ?>)</a>
    <?php foreach ($statusLabel as $k => $lbl): ?><a class="chip <?= $fStatus === $k ? 'on' : '' ?>" href="kms_requests.php?status=<?= $k ?>"><?= $lbl ?> (<?= $cnt[$k] ?>)</a><?php endforeach; ?>
</div>
<form method="get" class="card" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end;margin-bottom:16px;padding:12px 16px">
    <input type="hidden" name="status" value="<?= e($fStatus) ?>">
    <div class="form-group" style="margin:0"><label>Prioritas</label><select name="priority"><option value="">Semua</option><?php foreach ($prioLabel as $k => $l): ?><option value="<?= $k ?>" <?= $fPrio === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
    <div class="form-group" style="margin:0"><label>Penanggung jawab</label><select name="who"><option value="">Semua</option><option value="unassigned" <?= $fWho === 'unassigned' ? 'selected' : '' ?>>Belum ditugaskan</option><option value="me" <?= $fWho === 'me' ? 'selected' : '' ?>>Saya</option></select></div>
    <button class="btn btn-secondary btn-sm">Terapkan</button>
</form>

<?php if (!$rows): ?><div class="empty-state large"><div class="empty-illustration">✓</div><h2>Tidak ada permintaan</h2><p>Tidak ada permintaan pada filter ini.</p></div><?php endif; ?>
<div class="rq-grid">
<?php foreach ($rows as $r): $final = in_array($r['status'], ['fulfilled', 'rejected', 'cancelled'], true); $age = (int)floor((time() - strtotime($r['created_at'])) / 86400); ?>
    <article class="rq-card">
        <div class="rq-head"><span class="type-pill"><?= e($prioLabel[$r['priority']]) ?></span><span class="status-pill status-<?= e($r['status']) ?>"><?= e($statusLabel[$r['status']]) ?></span></div>
        <h2><?= e($r['title']) ?></h2>
        <p><?= nl2br(e($r['description'])) ?></p>
        <small><?= e($names[(int)$r['requester_user_id']] ?? 'Pengguna') ?> · <?= e($r['category_name'] ?: 'Tanpa kategori') ?> · <?= $age ?> hari lalu<?= $age >= 7 && !$final ? ' ⚠' : '' ?></small>
        <small>Penjawab: <b><?= e($r['assigned_to_user_id'] ? ($names[(int)$r['assigned_to_user_id']] ?? '-') : 'belum ditugaskan') ?></b></small>
        <?php if ($r['resolved_knowledge_id']): ?><small>Artikel: <a href="knowledge_view.php?id=<?= (int)$r['resolved_knowledge_id'] ?>"><?= e($r['kn_title']) ?></a> (<?= e($r['kn_status']) ?>)</small><?php endif; ?>
        <?php if ($r['resolution_note']): ?><small>Catatan: <?= e($r['resolution_note']) ?></small><?php endif; ?>
        <?php if ($r['status'] !== 'cancelled'): ?>
            <?php if (!$final): ?>
            <form method="post" class="rq-row" style="margin-top:10px"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="action" value="assign">
                <select name="assignee" aria-label="Penanggung jawab"><option value="0">— belum ditugaskan —</option><?php foreach ($employees as $emp): ?><option value="<?= (int)$emp['id'] ?>" <?= (int)$r['assigned_to_user_id'] === (int)$emp['id'] ? 'selected' : '' ?>><?= e($emp['name']) ?> · <?= e($emp['roles']) ?></option><?php endforeach; ?></select>
                <button class="btn btn-secondary btn-sm">Tugaskan</button></form>
            <form method="post" class="rq-row" style="margin-top:6px"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="action" value="link">
                <select name="knowledge_id" aria-label="Artikel jawaban"><option value="">— pilih artikel jawaban —</option><?php foreach ($articles as $a): ?><option value="<?= (int)$a['id'] ?>" <?= (int)$r['resolved_knowledge_id'] === (int)$a['id'] ? 'selected' : '' ?>><?= e(mb_strimwidth($a['title'], 0, 48, '…')) ?> [<?= e($a['status']) ?>]</option><?php endforeach; ?></select>
                <button class="btn btn-secondary btn-sm">Tautkan</button></form>
            <div class="rq-row" style="margin-top:6px">
                <?php if ($r['status'] === 'open'): ?><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>"><button class="btn btn-ghost btn-sm" name="action" value="start">Mulai kerjakan</button></form><?php endif; ?>
                <?php if ($r['resolved_knowledge_id'] && $r['kn_status'] === 'published'): ?><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>"><button class="btn btn-success btn-sm" name="action" value="fulfil">Tandai terpenuhi</button></form><?php endif; ?>
                <a class="btn btn-ghost btn-sm" href="knowledge_create.php?request=<?= (int)$r['id'] ?>">Tulis artikel</a>
            </div>
            <form method="post" class="rq-row" style="margin-top:6px"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="action" value="reject">
                <input name="note" placeholder="Alasan jika ditolak" maxlength="500" aria-label="Alasan penolakan"><button class="btn btn-danger btn-sm" onclick="return confirm('Tolak permintaan ini?')">Tolak</button></form>
            <?php else: ?>
            <form method="post" class="rq-row" style="margin-top:10px"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>"><button class="btn btn-ghost btn-sm" name="action" value="reopen">Buka kembali</button></form>
            <?php endif; ?>
        <?php endif; ?>
    </article>
<?php endforeach; ?>
</div>
<?php include 'kms_layout_bottom.php'; ?>
