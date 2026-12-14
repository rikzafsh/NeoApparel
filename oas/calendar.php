<?php
defined('OAS') || exit;
$today = date('Y-m-d');
$focusEv = (int)($_GET['ev'] ?? 0);
$editId = (int)($_GET['edit'] ?? 0);
$ym = preg_match('~^\d{4}-(0[1-9]|1[0-2])$~', (string)($_GET['ym'] ?? '')) ? (string)$_GET['ym'] : date('Y-m');
$sel = preg_match('~^\d{4}-\d{2}-\d{2}$~', (string)($_GET['d'] ?? '')) && strtotime((string)$_GET['d']) ? (string)$_GET['d'] : null;
if ($focusEv) {   // dari notifikasi: lompat ke bulan/tanggal acara
    $fe = $pdo->prepare("SELECT start_at FROM calendar_events e WHERE e.id = ? AND (e.visibility='team' OR e.creator_id = ? OR EXISTS (SELECT 1 FROM calendar_attendees x WHERE x.event_id = e.id AND x.user_id = ?))");
    $fe->execute([$focusEv, $uid, $uid]);
    if ($d0 = $fe->fetchColumn()) { $sel = substr($d0, 0, 10); $ym = substr($d0, 0, 7); }
}
$first = $ym . '-01';
$sel = ($sel && substr($sel, 0, 7) === $ym) ? $sel : (substr($today, 0, 7) === $ym ? $today : $first);
$gridStart = date('Y-m-d', strtotime($first . ' -' . ((int)date('N', strtotime($first)) - 1) . ' days'));
$lastDay = date('Y-m-t', strtotime($first));
$gridEnd = date('Y-m-d', strtotime($lastDay . ' +' . (7 - (int)date('N', strtotime($lastDay))) . ' days'));
$items = oas_calendar_items($pdo, $uid, $gridStart, $gridEnd);
$prev = date('Y-m', strtotime($first . ' -1 month')); $next = date('Y-m', strtotime($first . ' +1 month'));
$upFrom = $today; $upTo = date('Y-m-d', strtotime('+14 days'));
$upcoming = oas_calendar_items($pdo, $uid, $upFrom, $upTo);
ksort($upcoming);
$staff = array_values(array_filter(oas_staff_users($pdo), fn($x) => (int)$x['id'] !== $uid));
$self = oas_url(['tab' => 'calendar', 'ym' => $ym, 'd' => $sel]);

$editEv = null; $editAtt = [];
if ($editId) {
    $es = $pdo->prepare('SELECT * FROM calendar_events WHERE id = ?'); $es->execute([$editId]); $editEv = $es->fetch();
    if ($editEv && ((int)$editEv['creator_id'] !== $uid && !$mgmt)) { $editEv = null; }
    if ($editEv) { $ea = $pdo->prepare('SELECT user_id FROM calendar_attendees WHERE event_id = ?'); $ea->execute([$editId]); $editAtt = array_map('intval', $ea->fetchAll(PDO::FETCH_COLUMN)); }
}
$ev = $editEv ?: ['id' => 0, 'title' => '', 'kind' => 'meeting', 'start_at' => $sel . ' 09:00:00', 'end_at' => $sel . ' 10:00:00', 'all_day' => 0, 'location' => '', 'description' => '', 'visibility' => 'team', 'remind_minutes' => 60];

// peserta untuk acara di tanggal terpilih
$dayItems = $items[$sel] ?? [];
$attBy = [];
$evIds = array_map(fn($i) => (int)$i['id'], array_filter($dayItems, fn($i) => $i['type'] === 'event'));
if ($evIds) {
    foreach ($pdo->query('SELECT a.event_id, a.response, u.name, a.user_id FROM calendar_attendees a JOIN users u ON u.id = a.user_id WHERE a.event_id IN (' . implode(',', $evIds) . ') ORDER BY u.name')->fetchAll() as $r) { $attBy[(int)$r['event_id']][] = $r; }
}
$kindTone = ['leave' => 'neutral', 'meeting' => 'info', 'reminder' => 'warning', 'deadline' => 'danger', 'other' => 'neutral', 'task' => 'success'];
$respLbl = ['pending' => 'menunggu', 'yes' => 'hadir', 'no' => 'tidak hadir'];
$dayNames = ['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'];
$timeLbl = fn($i) => $i['type'] === 'task' ? date('H:i', strtotime($i['start'])) : ($i['all_day'] ? 'Sepanjang hari' : date('H:i', strtotime($i['start'])) . '–' . date('H:i', strtotime($i['end'])));
?>
<details class="card oas-create" <?= $editEv ? 'open' : '' ?>><summary><b><?= $editEv ? 'Ubah acara' : '+ Acara baru' ?></b></summary>
    <form method="post" class="oas-form"><?= csrf_field() ?><input type="hidden" name="action" value="event_save"><input type="hidden" name="event_id" value="<?= (int)$ev['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>">
        <div class="wide"><label for="ev_t">Judul</label><input id="ev_t" name="title" required maxlength="200" value="<?= e($ev['title']) ?>" placeholder="mis. Rapat evaluasi stok"></div>
        <div><label for="ev_k">Jenis</label><select id="ev_k" name="kind"><?php foreach (OAS_EVENT_KINDS as $k => $l): ?><option value="<?= $k ?>" <?= $ev['kind'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div><label for="ev_v">Terlihat oleh</label><select id="ev_v" name="visibility"><option value="team" <?= $ev['visibility'] === 'team' ? 'selected' : '' ?>>Seluruh tim</option><option value="private" <?= $ev['visibility'] === 'private' ? 'selected' : '' ?>>Hanya saya &amp; peserta</option></select></div>
        <div><label for="ev_d">Tanggal mulai</label><input id="ev_d" type="date" name="date" required value="<?= e(substr($ev['start_at'], 0, 10)) ?>"></div>
        <div><label for="ev_d2">Tanggal selesai</label><input id="ev_d2" type="date" name="date_end" value="<?= e(substr($ev['end_at'], 0, 10)) ?>"></div>
        <div><label for="ev_s">Jam mulai</label><input id="ev_s" type="time" name="start_time" value="<?= e(substr($ev['start_at'], 11, 5)) ?>"></div>
        <div><label for="ev_e">Jam selesai</label><input id="ev_e" type="time" name="end_time" value="<?= e(substr($ev['end_at'], 11, 5)) ?>"></div>
        <div><label>&nbsp;</label><label class="oas-check"><input type="checkbox" name="all_day" value="1" <?= $ev['all_day'] ? 'checked' : '' ?>> Sepanjang hari</label></div>
        <div><label for="ev_r">Pengingat</label><select id="ev_r" name="remind_minutes"><?php foreach (OAS_REMIND_CHOICES as $m => $l): ?><option value="<?= $m ?>" <?= (int)$ev['remind_minutes'] === $m ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="wide"><label for="ev_l">Lokasi</label><input id="ev_l" name="location" maxlength="200" value="<?= e($ev['location']) ?>" placeholder="Ruang rapat / tautan video"></div>
        <div class="wide"><label for="ev_a">Peserta (opsional)</label><select id="ev_a" name="attendees[]" multiple size="5"><?php foreach ($staff as $x): ?><option value="<?= (int)$x['id'] ?>" <?= in_array((int)$x['id'], $editAtt, true) ? 'selected' : '' ?>><?= e($x['name']) ?> (<?= e($x['roles']) ?>)</option><?php endforeach; ?></select></div>
        <div class="wide"><label for="ev_x">Deskripsi</label><textarea id="ev_x" name="description" rows="2" maxlength="2000"><?= e($ev['description']) ?></textarea></div>
        <div class="wide"><button class="btn-sm primary">Simpan acara</button> <?php if ($editEv): ?><a class="btn-sm" href="<?= e($self) ?>">Batal</a><?php endif; ?></div>
    </form></details>

<div class="cal-head">
    <a class="btn-sm" href="<?= e(oas_url(['tab' => 'calendar', 'ym' => $prev])) ?>" aria-label="Bulan sebelumnya">‹</a>
    <h2><?= e(oas_month_name((int)substr($ym, 5, 2)) . ' ' . substr($ym, 0, 4)) ?></h2>
    <a class="btn-sm" href="<?= e(oas_url(['tab' => 'calendar', 'ym' => $next])) ?>" aria-label="Bulan berikutnya">›</a>
    <a class="btn-sm" href="<?= e(oas_url(['tab' => 'calendar'])) ?>">Hari ini</a>
    <span class="cal-legend"><i class="dot info"></i>Rapat <i class="dot warning"></i>Pengingat <i class="dot danger"></i>Tenggat <i class="dot success"></i>Tugas</span>
</div>
<div class="cal-grid" role="grid" aria-label="Kalender <?= e($ym) ?>">
    <?php foreach ($dayNames as $dn): ?><div class="cal-dow"><?= $dn ?></div><?php endforeach; ?>
    <?php for ($d = $gridStart; $d <= $gridEnd; $d = date('Y-m-d', strtotime($d . ' +1 day'))):
        $in = substr($d, 0, 7) === $ym; $list = $items[$d] ?? []; ?>
        <a class="cal-cell <?= $in ? '' : 'out' ?> <?= $d === $today ? 'today' : '' ?> <?= $d === $sel ? 'sel' : '' ?>" href="<?= e(oas_url(['tab' => 'calendar', 'ym' => substr($d, 0, 7), 'd' => $d])) ?>" aria-label="<?= e(date('j M', strtotime($d))) ?>, <?= count($list) ?> item">
            <span class="cal-num"><?= (int)date('j', strtotime($d)) ?></span>
            <?php foreach (array_slice($list, 0, 3) as $i): ?><span class="cal-chip <?= $kindTone[$i['kind']] ?? 'neutral' ?>"><?= e(mb_strimwidth($i['title'], 0, 22, '…')) ?></span><?php endforeach; ?>
            <?php if (count($list) > 3): ?><span class="cal-more">+<?= count($list) - 3 ?> lagi</span><?php endif; ?>
            <?php if ($list): ?><span class="cal-count"><?= count($list) ?></span><?php endif; ?>
        </a>
    <?php endfor; ?>
</div>

<div class="oas-two" style="margin-top:18px">
    <section>
        <h2 class="oas-h2"><?= e(date('j', strtotime($sel)) . ' ' . oas_month_name((int)date('n', strtotime($sel))) . ' ' . date('Y', strtotime($sel))) ?></h2>
        <?php if (!$dayItems): ?><div class="card muted" style="padding:22px">Tidak ada agenda pada tanggal ini.</div><?php endif; ?>
        <?php foreach ($dayItems as $i): ?>
            <?php if ($i['type'] === 'leave'): $r = $i['row']; ?>
                <article class="card oas-task"><div class="oas-task-head"><h3><?= e($i['title']) ?></h3><span class="status-pill info"><?= e(OAS_LEAVE_KINDS[$r['kind']] ?? 'Cuti') ?></span></div>
                    <p class="oas-meta"><?= e(date('d M', strtotime($r['start_date'])) . ' – ' . date('d M Y', strtotime($r['end_date']))) ?></p></article>
            <?php elseif ($i['type'] === 'task'): $r = $i['row']; ?>
                <article class="card oas-task"><div class="oas-task-head"><h3><a class="text-link" href="<?= e(oas_url(['tab' => 'tasks', 'task' => $i['id']])) ?>"><?= e($i['title']) ?></a></h3><span class="status-pill success">Tenggat tugas</span></div>
                    <p class="oas-meta">Jatuh tempo <?= e(date('H:i', strtotime($i['start']))) ?> · prioritas <?= e($r['priority']) ?></p></article>
            <?php else: $r = $i['row']; $canEv = (int)$r['creator_id'] === $uid || $mgmt; $atts = $attBy[$i['id']] ?? []; $meAtt = null; foreach ($atts as $a) { if ((int)$a['user_id'] === $uid) { $meAtt = $a; } } ?>
                <article class="card oas-task <?= (int)$i['id'] === $focusEv ? 'focus' : '' ?>"><div class="oas-task-head"><h3><?= e($i['title']) ?></h3><span class="status-pill <?= $kindTone[$i['kind']] ?>"><?= e(OAS_EVENT_KINDS[$i['kind']]) ?></span></div>
                    <p class="oas-meta"><?= e($timeLbl($i)) ?><?= $r['location'] ? ' · ' . e($r['location']) : '' ?> · dibuat <?= e($r['creator_name']) ?><?= $r['visibility'] === 'private' ? ' · pribadi' : '' ?></p>
                    <?php if ($r['description']): ?><p class="oas-task-desc"><?= nl2br(e($r['description'])) ?></p><?php endif; ?>
                    <?php if ($atts): ?><p class="oas-meta">Peserta: <?php foreach ($atts as $k => $a): ?><?= $k ? ', ' : '' ?><?= e($a['name']) ?> (<?= e($respLbl[$a['response']]) ?>)<?php endforeach; ?></p><?php endif; ?>
                    <div class="oas-task-actions">
                        <?php if ($meAtt): foreach (['yes' => 'Hadir', 'no' => 'Tidak hadir'] as $rv => $rl): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="event_rsvp"><input type="hidden" name="event_id" value="<?= (int)$i['id'] ?>"><input type="hidden" name="response" value="<?= $rv ?>"><input type="hidden" name="back" value="<?= e($self) ?>"><button class="btn-sm <?= $meAtt['response'] === $rv ? 'primary' : '' ?>"><?= $rl ?></button></form><?php endforeach; endif; ?>
                        <?php if ($canEv): ?><a class="btn-sm" href="<?= e(oas_url(['tab' => 'calendar', 'ym' => $ym, 'd' => $sel, 'edit' => (int)$i['id']])) ?>">Ubah</a>
                            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="event_delete"><input type="hidden" name="event_id" value="<?= (int)$i['id'] ?>"><input type="hidden" name="back" value="<?= e($self) ?>"><button class="btn-sm danger" onclick="return confirm('Hapus acara ini?')">Hapus</button></form><?php endif; ?></div></article>
            <?php endif; ?>
        <?php endforeach; ?>
    </section>
    <section>
        <h2 class="oas-h2">14 hari ke depan</h2>
        <div class="card" style="padding:6px 16px">
            <?php if (!$upcoming): ?><p class="muted" style="padding:14px 0">Tidak ada agenda.</p><?php endif; ?>
            <?php foreach ($upcoming as $d => $list): foreach ($list as $i): ?>
                <a class="cal-up" href="<?= e(oas_url(['tab' => 'calendar', 'ym' => substr($d, 0, 7), 'd' => $d])) ?>"><span class="cal-up-d"><?= e(date('d M', strtotime($d))) ?><small><?= e($timeLbl($i)) ?></small></span><span><i class="dot <?= $kindTone[$i['kind']] ?? 'neutral' ?>"></i><?= e($i['title']) ?></span></a>
            <?php endforeach; endforeach; ?>
        </div>
    </section>
</div>
