<?php
defined('OAS') || exit;
$v = (string)($_GET['v'] ?? ($mgmt ? 'all' : 'mine'));
$views = ['mine' => 'Tugas saya', 'created' => 'Saya buat', 'late' => 'Terlambat'];
if ($mgmt) { $views = ['all' => 'Semua'] + $views; }
if (!isset($views[$v])) { $v = 'mine'; }
$st = (string)($_GET['st'] ?? 'active');
$stLabels = ['active' => 'Aktif', 'pending' => 'Menunggu', 'in_progress' => 'Dikerjakan', 'completed' => 'Selesai', 'cancelled' => 'Dibatalkan', 'any' => 'Semua status'];
if (!isset($stLabels[$st])) { $st = 'active'; }
$q = trim((string)($_GET['q'] ?? ''));
$focus = (int)($_GET['task'] ?? 0);
$board = ($_GET['view'] ?? '') === 'board';
if ($board) { $st = 'any'; }
$page = max(1, (int)($_GET['page'] ?? 1)); $per = $board ? 200 : 15;
if ($board) { $page = 1; }
$prioLabel = ['low' => 'Rendah', 'medium' => 'Sedang', 'high' => 'Tinggi', 'urgent' => 'Mendesak'];
$prioTone = ['low' => 'neutral', 'medium' => 'info', 'high' => 'warning', 'urgent' => 'danger'];

$where = []; $p = [];
if ($v === 'mine') { $where[] = 't.assignee_id = ?'; $p[] = $uid; }
if ($v === 'created') { $where[] = 't.assigner_id = ?'; $p[] = $uid; }
if ($v === 'late') { $where[] = "t.due_date < NOW() AND t.status IN ('pending','in_progress')"; if (!$mgmt) { $where[] = '(t.assignee_id = ? OR t.assigner_id = ?)'; array_push($p, $uid, $uid); } }
if ($v === 'all' && !$mgmt) { $where[] = '(t.assignee_id = ? OR t.assigner_id = ?)'; array_push($p, $uid, $uid); }
if ($st === 'active') { $where[] = "t.status IN ('pending','in_progress')"; } elseif ($st !== 'any') { $where[] = 't.status = ?'; $p[] = $st; }
if ($q !== '') { $where[] = '(t.title LIKE ? OR t.description LIKE ?)'; array_push($p, "%$q%", "%$q%"); }
if ($focus) { $where = ['t.id = ?']; $p = [$focus]; if (!$mgmt) { $where[] = '(t.assignee_id = ? OR t.assigner_id = ?)'; array_push($p, $uid, $uid); } }
$W = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$c = $pdo->prepare("SELECT COUNT(*) FROM tasks t $W"); $c->execute($p); $total = (int)$c->fetchColumn();
$s = $pdo->prepare("SELECT t.*, ua.name assignee, ub.name assigner, o.order_number FROM tasks t LEFT JOIN users ua ON ua.id = t.assignee_id LEFT JOIN users ub ON ub.id = t.assigner_id LEFT JOIN orders o ON o.id = t.related_order_id
    $W ORDER BY FIELD(t.status,'in_progress','pending','completed','cancelled'), FIELD(t.priority,'urgent','high','medium','low'), t.due_date IS NULL, t.due_date ASC, t.id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
$s->execute($p); $tasks = $s->fetchAll();
$comments = [];
if ($tasks) {
    $ids = implode(',', array_map('intval', array_column($tasks, 'id')));
    foreach ($pdo->query("SELECT c.*, u.name uname FROM task_comments c JOIN users u ON u.id = c.user_id WHERE c.task_id IN ($ids) ORDER BY c.id")->fetchAll() as $cm) { $comments[(int)$cm['task_id']][] = $cm; }
}
$self = oas_url(['tab' => 'tasks', 'view' => $board ? 'board' : null, 'v' => $v, 'st' => $st === 'active' ? null : $st, 'q' => $q, 'page' => $page > 1 ? $page : null]);
$base = ['tab' => 'tasks', 'q' => $q, 'view' => $board ? 'board' : null];
$dtLocal = fn($d) => $d ? date('Y-m-d\TH:i', strtotime($d)) : '';
?>
<details class="card oas-create" <?= !$tasks && !$q ? 'open' : '' ?>><summary><b>+ Buat tugas baru</b></summary>
    <form method="post" class="oas-form"><?= csrf_field() ?><input type="hidden" name="action" value="task_create"><input type="hidden" name="back" value="<?= e($self) ?>">
        <div class="wide"><label for="tt">Judul</label><input id="tt" name="title" required maxlength="200" placeholder="mis. Packing ulang pesanan retur"></div>
        <div class="wide"><label for="td">Deskripsi</label><textarea id="td" name="description" rows="2" maxlength="2000"></textarea></div>
        <div><label for="ta">Ditugaskan kepada</label><select id="ta" name="assignee_id"><option value="0">— belum ditentukan —</option><?php foreach ($employees as $emp): ?><option value="<?= (int)$emp['id'] ?>" <?= (int)$emp['id'] === $uid ? '' : '' ?>><?= e($emp['name']) ?> (<?= e($emp['roles']) ?>)</option><?php endforeach; ?></select></div>
        <div><label for="tp">Prioritas</label><select id="tp" name="priority"><?php foreach ($prioLabel as $k => $l): ?><option value="<?= $k ?>" <?= $k === 'medium' ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
        <div><label for="tdue">Tenggat</label><input id="tdue" type="datetime-local" name="due_date"></div>
        <div><label for="tord">Pesanan terkait (opsional)</label><input id="tord" name="order_number" placeholder="mis. ORD-20260101-0001"></div>
        <div><label for="trc">Pengulangan</label><select id="trc" name="recur"><?php foreach (OAS_RECUR as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div><label for="tru">Ulangi sampai (opsional)</label><input id="tru" type="date" name="recur_until"></div>
        <div class="wide"><button class="btn-sm primary">Buat tugas</button></div>
    </form></details>

<div class="chips">
    <?php foreach ($views as $k => $l): ?><a class="chip <?= $v === $k ? 'on' : '' ?>" href="<?= e(oas_url($base + ['v' => $k, 'st' => $st === 'active' ? null : $st])) ?>"><?= e($l) ?></a><?php endforeach; ?>
    <span style="flex:1"></span>
    <?php if (!$board): foreach (['active', 'completed', 'any'] as $k): ?><a class="chip <?= $st === $k ? 'on' : '' ?>" href="<?= e(oas_url($base + ['v' => $v, 'st' => $k === 'active' ? null : $k])) ?>"><?= e($stLabels[$k]) ?></a><?php endforeach; endif; ?>
</div>
<form method="get" class="card oas-filter"><input type="hidden" name="tab" value="tasks"><input type="hidden" name="v" value="<?= e($v) ?>"><input type="hidden" name="st" value="<?= e($st) ?>">
    <div><label for="tq">Cari tugas</label><input id="tq" name="q" value="<?= e($q) ?>" placeholder="judul atau deskripsi"></div><button class="btn-sm primary">Cari</button><a class="btn-sm" href="office.php?tab=tasks">Reset</a></form>

<div class="chips"><a class="chip <?= !$board ? 'on' : '' ?>" href="<?= e(oas_url(['tab' => 'tasks', 'v' => $v, 'q' => $q])) ?>">Daftar</a><a class="chip <?= $board ? 'on' : '' ?>" href="<?= e(oas_url(['tab' => 'tasks', 'view' => 'board', 'v' => $v, 'q' => $q])) ?>">Papan Kanban</a></div>
<?php if ($board):
    $cols = ['pending' => ['Menunggu', []], 'in_progress' => ['Dikerjakan', []], 'completed' => ['Selesai (14 hari)', []]];
    foreach ($tasks as $t) {
        if ($t['status'] === 'completed' && (!$t['completed_at'] || strtotime($t['completed_at']) < strtotime('-14 days'))) { continue; }
        if (isset($cols[$t['status']])) { $cols[$t['status']][1][] = $t; }
    }
    $order = array_keys($cols);
?>
<form method="post" id="kb-form" style="display:none"><?= csrf_field() ?><input type="hidden" name="action" value="task_status"><input type="hidden" name="task_id" id="kb-id"><input type="hidden" name="status" id="kb-st"><input type="hidden" name="back" value="<?= e($self) ?>"></form>
<div class="kanban">
<?php foreach ($cols as $key => [$label, $list]): ?>
    <section class="kb-col" data-status="<?= e($key) ?>" aria-label="<?= e($label) ?>"><h3><?= e($label) ?> <span class="oas-count"><?= count($list) ?></span></h3>
    <?php foreach ($list as $t): $late = in_array($t['status'], ['pending', 'in_progress'], true) && $t['due_date'] && strtotime($t['due_date']) < time(); $i = array_search($t['status'], $order, true);
          $canMove = $mgmt || (int)$t['assignee_id'] === $uid || (int)$t['assigner_id'] === $uid; ?>
        <article class="kb-card <?= $late ? 'late' : '' ?>" <?= $canMove ? 'draggable="true"' : '' ?> data-id="<?= (int)$t['id'] ?>">
            <b><a class="text-link" href="<?= e(oas_url(['tab' => 'tasks', 'task' => (int)$t['id']])) ?>"><?= e($t['title']) ?></a></b>
            <small class="muted"><?= e($t['assignee'] ?: 'belum ditentukan') ?><?= $t['due_date'] ? ' · ' . e(date('d M H:i', strtotime($t['due_date']))) : '' ?></small>
            <span><span class="status-pill <?= $prioTone[$t['priority']] ?>"><?= e($prioLabel[$t['priority']]) ?></span><?= $t['recur'] !== 'none' ? ' <span class="status-pill neutral">↻</span>' : '' ?></span>
            <?php if ($canMove): ?><span class="kb-move"><?php foreach ([-1 => '◀', 1 => '▶'] as $dir => $ar): $to = $order[$i + $dir] ?? null; if (!$to) { continue; } ?>
                <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="task_status"><input type="hidden" name="task_id" value="<?= (int)$t['id'] ?>"><input type="hidden" name="status" value="<?= e($to) ?>"><input type="hidden" name="back" value="<?= e($self) ?>"><button class="btn-sm" title="Pindah ke <?= e($cols[$to][0]) ?>" aria-label="Pindah ke <?= e($cols[$to][0]) ?>"><?= $ar ?></button></form><?php endforeach; ?></span><?php endif; ?>
        </article>
    <?php endforeach; ?>
    <?php if (!$list): ?><p class="muted kb-empty">Kosong</p><?php endif; ?>
    </section>
<?php endforeach; ?>
</div>
<script>
(function(){
  var f=document.getElementById('kb-form'),dragId=null;
  document.querySelectorAll('.kb-card[draggable]').forEach(function(c){
    c.addEventListener('dragstart',function(e){dragId=c.dataset.id;e.dataTransfer.effectAllowed='move';e.dataTransfer.setData('text/plain',dragId);c.classList.add('drag');});
    c.addEventListener('dragend',function(){c.classList.remove('drag');document.querySelectorAll('.kb-col').forEach(function(x){x.classList.remove('over');});});
  });
  document.querySelectorAll('.kb-col').forEach(function(col){
    col.addEventListener('dragover',function(e){e.preventDefault();col.classList.add('over');});
    col.addEventListener('dragleave',function(){col.classList.remove('over');});
    col.addEventListener('drop',function(e){e.preventDefault();var id=dragId||e.dataTransfer.getData('text/plain');if(!id)return;
      var card=document.querySelector('.kb-card[data-id="'+id+'"]');if(card&&card.closest('.kb-col')===col)return;
      document.getElementById('kb-id').value=id;document.getElementById('kb-st').value=col.dataset.status;f.submit();});
  });
})();
</script>
<?php return; endif; ?>
<?php if (!$tasks): ?><div class="card" style="text-align:center;padding:36px"><h3>Tidak ada tugas</h3><p class="muted">Tidak ada tugas pada tampilan ini.</p></div><?php endif; ?>
<div class="oas-tasks">
<?php foreach ($tasks as $t):
    $open = in_array($t['status'], ['pending', 'in_progress'], true);
    $late = $open && $t['due_date'] && strtotime($t['due_date']) < time();
    $mine = (int)$t['assignee_id'] === $uid;
    $canEdit = $mgmt || (int)$t['assigner_id'] === $uid;
?>
    <article class="card oas-task <?= $late ? 'late' : '' ?> <?= (int)$t['id'] === $focus ? 'focus' : '' ?>" id="task-<?= (int)$t['id'] ?>">
        <div class="oas-task-head"><h3><?= e($t['title']) ?></h3><span><span class="status-pill <?= $prioTone[$t['priority']] ?>"><?= e($prioLabel[$t['priority']]) ?></span> <?= badge($t['status']) ?></span></div>
        <?php if ($t['description']): ?><p class="oas-task-desc"><?= nl2br(e($t['description'])) ?></p><?php endif; ?>
        <p class="oas-meta">Untuk <b><?= e($t['assignee'] ?: 'belum ditentukan') ?></b><?= $mine ? ' (Anda)' : '' ?> · dari <?= e($t['assigner'] ?: '-') ?>
            <?php if ($t['due_date']): ?> · tenggat <b class="<?= $late ? 'late-text' : '' ?>"><?= e(fmt_dt($t['due_date'])) ?></b><?= $late ? ' — terlambat' : '' ?><?php endif; ?>
            <?php if ($t['recur'] !== 'none'): ?> · <span class="status-pill neutral">↻ <?= e(OAS_RECUR[$t['recur']]) ?></span><?php endif; ?>
            <?php if ($t['order_number']): ?> · <a class="text-link" href="order_detail.php?id=<?= (int)$t['related_order_id'] ?>"><?= e($t['order_number']) ?></a><?php endif; ?></p>
        <div class="oas-task-actions">
            <?php foreach ([['in_progress', 'Mulai kerjakan', $t['status'] === 'pending'], ['completed', 'Selesai', $open], ['pending', 'Buka kembali', in_array($t['status'], ['completed', 'cancelled'], true)], ['cancelled', 'Batalkan', $open && $canEdit]] as [$to, $lbl, $show]): if (!$show) { continue; } ?>
                <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="task_status"><input type="hidden" name="task_id" value="<?= (int)$t['id'] ?>"><input type="hidden" name="status" value="<?= $to ?>"><input type="hidden" name="back" value="<?= e($self) ?>">
                    <button class="btn-sm <?= $to === 'completed' ? 'primary' : ($to === 'cancelled' ? 'danger' : '') ?>" <?= $to === 'cancelled' ? "onclick=\"return confirm('Batalkan tugas ini?')\"" : '' ?>><?= e($lbl) ?></button></form>
            <?php endforeach; ?>
        </div>
        <details class="oas-more" <?= (int)$t['id'] === $focus ? 'open' : '' ?>><summary>Diskusi (<?= count($comments[(int)$t['id']] ?? []) ?>)<?= $canEdit ? ' · Ubah detail' : '' ?></summary>
            <?php foreach ($comments[(int)$t['id']] ?? [] as $cm): ?><div class="oas-comment"><b><?= e($cm['uname']) ?></b> <small><?= e(time_ago($cm['created_at'])) ?></small><br><?= nl2br(e($cm['body'])) ?></div><?php endforeach; ?>
            <form method="post" class="oas-row-form"><?= csrf_field() ?><input type="hidden" name="action" value="task_comment"><input type="hidden" name="task_id" value="<?= (int)$t['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>">
                <input name="body" required maxlength="1000" placeholder="Tulis komentar…" aria-label="Komentar"><button class="btn-sm primary">Kirim</button></form>
            <?php if ($canEdit): ?>
            <form method="post" class="oas-form" style="margin-top:14px"><?= csrf_field() ?><input type="hidden" name="action" value="task_update"><input type="hidden" name="task_id" value="<?= (int)$t['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>">
                <div class="wide"><label>Judul</label><input name="title" required maxlength="200" value="<?= e($t['title']) ?>"></div>
                <div class="wide"><label>Deskripsi</label><textarea name="description" rows="2"><?= e($t['description']) ?></textarea></div>
                <div><label>Ditugaskan kepada</label><select name="assignee_id"><option value="0">— belum ditentukan —</option><?php foreach ($employees as $emp): ?><option value="<?= (int)$emp['id'] ?>" <?= (int)$t['assignee_id'] === (int)$emp['id'] ? 'selected' : '' ?>><?= e($emp['name']) ?></option><?php endforeach; ?></select></div>
                <div><label>Prioritas</label><select name="priority"><?php foreach ($prioLabel as $k => $l): ?><option value="<?= $k ?>" <?= $t['priority'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
                <div><label>Tenggat</label><input type="datetime-local" name="due_date" value="<?= e($dtLocal($t['due_date'])) ?>"></div>
                <div><label>Pesanan terkait</label><input name="order_number" value="<?= e($t['order_number'] ?? '') ?>"></div>
                <div><label>Pengulangan</label><select name="recur"><?php foreach (OAS_RECUR as $k => $l): ?><option value="<?= $k ?>" <?= $t['recur'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
                <div><label>Ulangi sampai</label><input type="date" name="recur_until" value="<?= e($t['recur_until'] ?? '') ?>"></div>
                <div class="wide"><button class="btn-sm primary">Simpan perubahan</button></div></form>
            <?php endif; ?>
        </details>
    </article>
<?php endforeach; ?>
</div>
<?= oas_pager($total, $per, $page, ['tab' => 'tasks', 'v' => $v, 'st' => $st === 'active' ? null : $st, 'q' => $q]) ?>
