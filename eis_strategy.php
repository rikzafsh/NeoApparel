<?php
require_once __DIR__ . '/db_eis.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/eis_widgets.php';
$user = need_role($pdo, ['manager', 'admin']);
$eis = $pdoEis ?? null;
if (!$eis) { go('eis_dashboard.php'); }
$uid = (int)$user['id'];
$statuses = ['planned' => 'Direncanakan', 'in_progress' => 'Berjalan', 'done' => 'Selesai', 'blocked' => 'Terhambat', 'cancelled' => 'Batal'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $act = (string)($_POST['do'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    if ($act === 'update' && $id > 0) {
        $status = (string)($_POST['status'] ?? '');
        $prog = max(0, min(100, (int)($_POST['progress_pct'] ?? 0)));
        if (!isset($statuses[$status])) { $status = 'planned'; }
        if ($status === 'done') { $prog = 100; }
        $eis->prepare('UPDATE eis_initiatives SET status = ?, progress_pct = ? WHERE id = ?')->execute([$status, $prog, $id]);
        flash('success', 'Inisiatif diperbarui.');
    } elseif ($act === 'create') {
        $title = trim((string)($_POST['title'] ?? ''));
        $oid = (int)($_POST['objective_id'] ?? 0);
        $due = (string)($_POST['due_date'] ?? '');
        $due = eis_valid_date($due) ? $due : null;
        $chk = $eis->prepare('SELECT COUNT(*) FROM eis_objectives WHERE id = ?'); $chk->execute([$oid]);
        if ($title === '' || mb_strlen($title) > 200 || !(int)$chk->fetchColumn()) { flash('error', 'Judul dan sasaran wajib diisi.'); }
        else {
            $eis->prepare("INSERT INTO eis_initiatives (objective_id, title, description, owner_user_id, status, due_date) VALUES (?,?,?,?, 'planned', ?)")
                ->execute([$oid, $title, trim((string)($_POST['description'] ?? '')) ?: null, $uid, $due]);
            flash('success', 'Inisiatif dibuat.');
        }
    } elseif ($act === 'task' && $id > 0) {
        $st = $eis->prepare('SELECT * FROM eis_initiatives WHERE id = ?'); $st->execute([$id]);
        $i = $st->fetch();
        $assignee = (int)($_POST['assignee_id'] ?? 0);
        if ($i && !$i['oas_task_id']) {
            $pdo->prepare("INSERT INTO tasks (assigner_id, assignee_id, title, description, priority, status, due_date) VALUES (?,?,?,?,?, 'pending', ?)")
                ->execute([$uid, $assignee ?: null, '[EIS] ' . $i['title'], (string)($i['description'] ?? 'Tindak lanjut inisiatif strategis.'), 'high', $i['due_date']]);
            $tid = (int)$pdo->lastInsertId();
            $eis->prepare('UPDATE eis_initiatives SET oas_task_id = ?, status = IF(status = \'planned\', \'in_progress\', status) WHERE id = ?')->execute([$tid, $id]);
            if ($assignee && function_exists('notify')) { notify($pdo, $assignee, 'task', 'Tugas inisiatif baru', 'Anda mendapat tugas: ' . $i['title'], 'task', $tid); }
            flash('success', 'Tugas dibuat di modul Tugas.');
        } else { flash('error', 'Inisiatif tidak ditemukan atau sudah memiliki tugas.'); }
    }
    go('eis_strategy.php');
}

$kpis = eis_kpis($eis);
$latest = eis_latest_period($eis, 'month') ?? date('Y-m-01');
$snaps = eis_snapshots_for_period($eis, 'month', $latest);
$objs = $eis->query("SELECT o.*, p.name AS perspective_name FROM eis_objectives o JOIN eis_perspectives p ON p.id = o.perspective_id ORDER BY p.sort_order, o.id")->fetchAll();
$prog = eis_objective_progress($eis, $snaps);
$inits = [];
foreach ($eis->query('SELECT * FROM eis_initiatives ORDER BY due_date IS NULL, due_date, id')->fetchAll() as $i) { $inits[(int)$i['objective_id']][] = $i; }
$taskStatus = [];
$tids = array_filter(array_column(array_merge(...array_values($inits ?: [[]])), 'oas_task_id'));
if ($tids) { $in = implode(',', array_map('intval', $tids)); $taskStatus = $pdo->query("SELECT id, status FROM tasks WHERE id IN ($in)")->fetchAll(PDO::FETCH_KEY_PAIR); }
$staff = $pdo->query("SELECT DISTINCT u.id, u.name FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id WHERE r.name IN ('staff','manager','admin') ORDER BY u.name")->fetchAll();
$pageTitle = 'Strategi & inisiatif';
include __DIR__ . '/layout_top.php';
?>
<header class="page-header"><div><div class="eyebrow">EIS / STRATEGI</div><h1>Sasaran & inisiatif</h1><p class="muted">Skor sasaran = rata-rata tertimbang capaian KPI penopang (maks. 100% per KPI), berdasarkan <?= e(eis_period_label('month', $latest)) ?>.</p></div></header>

<?php foreach ($objs as $o): $p = $prog[(int)$o['id']] ?? ['score' => null, 'kpis' => []]; $list = $inits[(int)$o['id']] ?? []; ?>
<article class="panel-card">
  <div class="panel-heading"><div><div class="eis-perspective" style="margin:0 0 3px"><?= e($o['perspective_name']) ?> · <?= e($o['code']) ?></div><h2><?= e($o['title']) ?></h2><p><?= e($o['description'] ?? '') ?> <?= e(date('d M Y', strtotime($o['start_date']))) ?> – <?= e(date('d M Y', strtotime($o['end_date']))) ?></p></div>
    <div style="text-align:right"><b style="font-size:26px"><?= $p['score'] === null ? '—' : number_format($p['score'], 0, ',', '.') . '%' ?></b><br><span class="status-pill neutral"><?= e(['draft' => 'Draf', 'active' => 'Aktif', 'achieved' => 'Tercapai', 'cancelled' => 'Batal'][$o['status']]) ?></span></div></div>
  <div class="eis-progress" style="margin-bottom:10px"><i style="width:<?= (int)round((float)($p['score'] ?? 0)) ?>%"></i></div>
  <div style="margin-bottom:12px"><?php foreach ($p['kpis'] as $k): ?><a class="eis-pill" style="margin:2px 5px 2px 0" href="eis_kpi.php?code=<?= e($k['code']) ?>"><?= eis_rag($k['status']) ?> <?= e($k['name']) ?> · bobot <?= (float)$k['w'] ?>%<?= $k['att'] !== null ? ' · ' . number_format($k['att'], 0, ',', '.') . '%' : '' ?></a><?php endforeach; ?></div>
  <div class="table-wrap"><table class="data-table eis-stack"><thead><tr><th>Inisiatif</th><th>Tenggat</th><th style="width:230px">Status & progres</th><th>Tugas</th></tr></thead><tbody>
  <?php foreach ($list as $i): ?><tr><td><strong><?= e($i['title']) ?></strong><span class="table-secondary"><?= e(mb_strimwidth((string)$i['description'], 0, 140, '…')) ?></span></td>
    <td data-label="Tenggat"><?= $i['due_date'] ? e(date('d M Y', strtotime($i['due_date']))) : '—' ?></td>
    <td data-label="Status & progres"><form method="post" class="eis-form-inline" style="flex-wrap:nowrap"><?= csrf_field() ?><input type="hidden" name="do" value="update"><input type="hidden" name="id" value="<?= (int)$i['id'] ?>"><div style="min-width:100px"><select name="status"><?php foreach ($statuses as $v => $l): ?><option value="<?= e($v) ?>" <?= $i['status'] === $v ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div><div style="min-width:56px;flex:0 0 62px"><input type="number" name="progress_pct" min="0" max="100" value="<?= (int)$i['progress_pct'] ?>" aria-label="Progres %"></div><button class="eis-mini-btn">Simpan</button></form></td>
    <td data-label="Tugas"><?php if ($i['oas_task_id']): ?><a class="text-link" href="tasks.php">#<?= (int)$i['oas_task_id'] ?></a> <span class="status-pill neutral"><?= e($taskStatus[$i['oas_task_id']] ?? '—') ?></span>
      <?php else: ?><form method="post" class="actions" style="flex-wrap:nowrap"><?= csrf_field() ?><input type="hidden" name="do" value="task"><input type="hidden" name="id" value="<?= (int)$i['id'] ?>"><select name="assignee_id" style="width:120px;padding:5px;font-size:11px" aria-label="Penanggung jawab"><option value="0">Tanpa PJ</option><?php foreach ($staff as $s): ?><option value="<?= (int)$s['id'] ?>"><?= e($s['name']) ?></option><?php endforeach; ?></select><button class="eis-mini-btn">Buat tugas</button></form><?php endif; ?></td></tr>
  <?php endforeach; if (!$list): ?><tr><td colspan="4" class="muted center">Belum ada inisiatif.</td></tr><?php endif; ?></tbody></table></div>
</article>
<?php endforeach; ?>

<article class="panel-card"><div class="panel-heading"><div><h2>Tambah inisiatif</h2><p>Inisiatif terhubung ke satu sasaran dan dapat diteruskan sebagai tugas operasional.</p></div></div>
<form method="post" class="eis-form"><?= csrf_field() ?><input type="hidden" name="do" value="create"><div class="eis-form-inline">
<div style="flex:2"><label for="t">Judul</label><input id="t" name="title" maxlength="200" required></div>
<div><label for="o">Sasaran</label><select id="o" name="objective_id"><?php foreach ($objs as $o): ?><option value="<?= (int)$o['id'] ?>"><?= e($o['code'] . ' — ' . $o['title']) ?></option><?php endforeach; ?></select></div>
<div><label for="d">Tenggat</label><input id="d" type="date" name="due_date"></div></div>
<label for="ds" style="margin-top:10px">Deskripsi</label><textarea id="ds" name="description" rows="2"></textarea>
<button class="btn primary" type="submit">Simpan inisiatif</button></form></article>
<?php include __DIR__ . '/layout_bottom.php'; ?>
