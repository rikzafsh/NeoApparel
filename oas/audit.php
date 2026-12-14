<?php
defined('OAS') || exit;
if (!has_any(['admin'])) { http_response_code(403); echo '<div class="card">Hanya admin yang dapat melihat jejak audit.</div>'; return; }
$f = oas_audit_filters($_GET);
[$W, $P] = oas_audit_where($f);

if (isset($_GET['csv'])) {
    $s = $pdo->prepare("SELECT a.id, a.created_at, u.name uname, a.action, a.table_name, a.record_id, a.old_data, a.new_data, a.ip_address FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id $W ORDER BY a.id DESC LIMIT 5000");
    $s->execute($P);
    audit($pdo, $uid, 'AUDIT_EXPORT', 'audit_logs', null, null, array_filter($f));
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="jejak-audit-' . date('Ymd-His') . '.csv"');
    $out = fopen('php://output', 'w'); fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['ID', 'Waktu', 'Pengguna', 'Aksi', 'Tabel', 'Record', 'Data lama', 'Data baru', 'IP'], ';');
    while ($r = $s->fetch()) { fputcsv($out, array_map('oas_csv_cell', [$r['id'], $r['created_at'], $r['uname'] ?? 'sistem', $r['action'], $r['table_name'], $r['record_id'], $r['old_data'], $r['new_data'], $r['ip_address']]), ';'); }
    fclose($out);
    return;
}

$page = max(1, (int)($_GET['page'] ?? 1)); $per = 25;
$c = $pdo->prepare("SELECT COUNT(*) FROM audit_logs a $W"); $c->execute($P); $total = (int)$c->fetchColumn();
$s = $pdo->prepare("SELECT a.*, u.name uname FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id $W ORDER BY a.id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
$s->execute($P); $rows = $s->fetchAll();
$users = $pdo->query('SELECT DISTINCT u.id, u.name FROM audit_logs a JOIN users u ON u.id = a.user_id ORDER BY u.name')->fetchAll();
$actions = $pdo->query('SELECT DISTINCT action FROM audit_logs ORDER BY action')->fetchAll(PDO::FETCH_COLUMN);
$tables = $pdo->query('SELECT DISTINCT table_name FROM audit_logs ORDER BY table_name')->fetchAll(PDO::FETCH_COLUMN);
$qs = ['tab' => 'audit', 'u' => $f['u'], 'a' => $f['a'], 't' => $f['t'], 'from' => $f['from'], 'to' => $f['to'], 'q' => $f['q']];
$pretty = function (?string $j): string {
    if ($j === null || $j === '') { return ''; }
    $d = json_decode($j, true);
    $t = $d === null ? $j : json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    return mb_strlen($t) > 1500 ? mb_substr($t, 0, 1500) . "\n… (dipotong)" : $t;
};
?>
<form method="get" class="card oas-filter oas-audit-filter"><input type="hidden" name="tab" value="audit">
    <div><label for="au">Pengguna</label><select id="au" name="u"><option value="0">Semua</option><?php foreach ($users as $x): ?><option value="<?= (int)$x['id'] ?>" <?= $f['u'] === (int)$x['id'] ? 'selected' : '' ?>><?= e($x['name']) ?></option><?php endforeach; ?></select></div>
    <div><label for="aa">Aksi</label><select id="aa" name="a"><option value="">Semua</option><?php foreach ($actions as $x): ?><option <?= $f['a'] === $x ? 'selected' : '' ?>><?= e($x) ?></option><?php endforeach; ?></select></div>
    <div><label for="at">Tabel</label><select id="at" name="t"><option value="">Semua</option><?php foreach ($tables as $x): ?><option <?= $f['t'] === $x ? 'selected' : '' ?>><?= e($x) ?></option><?php endforeach; ?></select></div>
    <div><label for="af">Dari</label><input id="af" type="date" name="from" value="<?= e($f['from']) ?>"></div>
    <div><label for="ato">Sampai</label><input id="ato" type="date" name="to" value="<?= e($f['to']) ?>"></div>
    <div><label for="aq">Cari (ID record / isi data / IP)</label><input id="aq" name="q" value="<?= e($f['q']) ?>" maxlength="100"></div>
    <button class="btn-sm primary">Terapkan</button><a class="btn-sm" href="office.php?tab=audit">Reset</a>
    <a class="btn-sm" href="<?= e(oas_url($qs + ['csv' => 1])) ?>">Unduh CSV</a>
</form>
<div class="card" style="padding:0;overflow:hidden">
<?php if (!$rows): ?><div style="padding:24px" class="muted">Tidak ada catatan untuk filter ini.</div><?php else: ?>
<div class="table-wrap"><table class="eis-stack oas-table"><thead><tr><th>Waktu</th><th>Pengguna</th><th>Aksi</th><th>Objek</th><th>Detail</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?>
    <tr><td data-label="Waktu"><?= e(fmt_dt($r['created_at'])) ?></td>
        <td data-label="Pengguna"><?= e($r['uname'] ?? 'sistem') ?><br><small class="muted"><?= e($r['ip_address'] ?: '') ?></small></td>
        <td data-label="Aksi"><code><?= e($r['action']) ?></code></td>
        <td data-label="Objek"><?= e($r['table_name']) ?><?= $r['record_id'] ? ' #' . (int)$r['record_id'] : '' ?></td>
        <td data-label="Detail"><?php if ($r['old_data'] || $r['new_data']): ?><details class="oas-more"><summary>Lihat</summary>
            <?php if ($r['old_data']): ?><b>Sebelum</b><pre class="oas-json"><?= e($pretty($r['old_data'])) ?></pre><?php endif; ?>
            <?php if ($r['new_data']): ?><b>Sesudah</b><pre class="oas-json"><?= e($pretty($r['new_data'])) ?></pre><?php endif; ?></details><?php else: ?><span class="muted">-</span><?php endif; ?></td></tr>
<?php endforeach; ?>
</tbody></table></div><?php endif; ?></div>
<?= oas_pager($total, $per, $page, $qs) ?>
