<?php
require_once __DIR__ . '/db_eis.php';
require_once __DIR__ . '/functions.php';
$user = need_role($pdo, ['manager', 'admin']);
$eis = $pdoEis ?? null;
if (!$eis) { go('eis_dashboard.php'); }

$filter = in_array(eis_get('s'), ['open', 'acknowledged', 'resolved', 'dismissed', 'all'], true) ? eis_get('s') : 'active';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $id = (int)($_POST['id'] ?? 0);
    $act = (string)($_POST['do'] ?? '');
    $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 500);
    $uid = (int)$user['id'];
    $map = ['ack' => "status='acknowledged', acknowledged_by_user_id=?, acknowledged_at=NOW()",
            'resolve' => "status='resolved', resolved_at=NOW(), acknowledged_by_user_id=COALESCE(acknowledged_by_user_id,?), resolution_note=?",
            'dismiss' => "status='dismissed', resolved_at=NOW(), acknowledged_by_user_id=COALESCE(acknowledged_by_user_id,?), resolution_note=?"];
    if ($id > 0 && isset($map[$act])) {
        $args = $act === 'ack' ? [$uid, $id] : [$uid, $note !== '' ? $note : null, $id];
        $eis->prepare("UPDATE eis_alerts SET {$map[$act]} WHERE id = ? AND status IN ('open','acknowledged')")->execute($args);
        eis_log_access($eis, $uid, null, null, 'alert_' . $act);
        flash('success', 'Peringatan diperbarui.');
    }
    go('eis_alerts.php?s=' . urlencode($filter));
}

$where = match ($filter) { 'active' => "a.status IN ('open','acknowledged')", 'all' => '1=1', default => 'a.status = ' . $eis->quote($filter) };
$rows = $eis->query("SELECT a.*, k.code AS kpi_code, k.name AS kpi_name FROM eis_alerts a LEFT JOIN eis_kpi_definitions k ON k.id = a.kpi_id
    WHERE $where ORDER BY FIELD(a.severity,'critical','high','warning','info'), a.raised_at DESC LIMIT 200")->fetchAll();
$cnt = $eis->query("SELECT status, COUNT(*) c FROM eis_alerts GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
$srcName = ['kpi' => 'KPI', 'es_inference' => 'Sistem pakar', 'data_quality' => 'Kualitas data', 'manual' => 'Manual'];
$pageTitle = 'Peringatan eksekutif';
include __DIR__ . '/layout_top.php';
?>
<header class="page-header"><div><div class="eyebrow">EIS / PERINGATAN</div><h1>Peringatan eksekutif</h1><p class="muted">Gabungan KPI merah, kesimpulan sistem pakar bertingkat tinggi, dan kegagalan kualitas data.</p></div></header>
<nav class="eis-tabs"><?php foreach (['active' => 'Aktif', 'open' => 'Baru', 'acknowledged' => 'Diakui', 'resolved' => 'Selesai', 'dismissed' => 'Diabaikan', 'all' => 'Semua'] as $f => $l): ?><a class="<?= $f === $filter ? 'active' : '' ?>" href="?s=<?= e($f) ?>"><?= e($l) ?><?= isset($cnt[$f]) ? ' (' . (int)$cnt[$f] . ')' : '' ?></a><?php endforeach; ?></nav>
<section class="panel-card"><div class="table-wrap"><table class="data-table eis-stack"><thead><tr><th>Tingkat</th><th>Peringatan</th><th>Sumber</th><th>Muncul</th><th>Status</th><th>Tindakan</th></tr></thead><tbody>
<?php foreach ($rows as $a): $open = in_array($a['status'], ['open', 'acknowledged'], true); ?>
<tr><td data-label="Tingkat"><span class="sev <?= e(eis_severity_tone($a['severity'])) ?>"><?= e($a['severity']) ?></span></td>
<td><strong><?= e($a['title']) ?></strong><span class="table-secondary"><?= e(mb_strimwidth((string)$a['message'], 0, 220, '…')) ?></span><?php if ($a['resolution_note']): ?><span class="table-secondary">Catatan: <?= e($a['resolution_note']) ?></span><?php endif; ?></td>
<td data-label="Sumber"><?= e($srcName[$a['source_type']] ?? $a['source_type']) ?><?php if ($a['kpi_code']): ?><span class="table-secondary"><a class="text-link" href="eis_kpi.php?code=<?= e($a['kpi_code']) ?>"><?= e($a['kpi_name']) ?></a></span><?php endif; ?></td>
<td data-label="Muncul"><?= e(fmt_dt($a['raised_at'])) ?></td>
<td data-label="Status"><span class="status-pill <?= ['open' => 'warning', 'acknowledged' => 'neutral', 'resolved' => 'success', 'dismissed' => 'neutral'][$a['status']] ?>"><?= e(['open' => 'Baru', 'acknowledged' => 'Diakui', 'resolved' => 'Selesai', 'dismissed' => 'Diabaikan'][$a['status']]) ?></span></td>
<td data-label="Tindakan"><?php if ($open): ?><form method="post" class="actions" style="flex-wrap:nowrap"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><input name="note" placeholder="Catatan (opsional)" maxlength="500" style="width:140px;padding:6px 8px;font-size:11px">
<?php if ($a['status'] === 'open'): ?><button class="eis-mini-btn" name="do" value="ack">Akui</button><?php endif; ?><button class="eis-mini-btn" name="do" value="resolve">Selesai</button><button class="eis-mini-btn danger" name="do" value="dismiss">Abaikan</button></form><?php else: ?>—<?php endif; ?></td></tr>
<?php endforeach; if (!$rows): ?><tr><td colspan="6" class="center muted">Tidak ada peringatan pada filter ini.</td></tr><?php endif; ?>
</tbody></table></div><div class="status-caption">Peringatan yang kondisinya sudah pulih ditutup otomatis oleh pipeline; "Abaikan" tidak akan muncul lagi untuk kondisi yang sama dalam periode yang sama.</div></section>
<?php include __DIR__ . '/layout_bottom.php'; ?>
