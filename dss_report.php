<?php
declare(strict_types=1);
// Berita acara keputusan pemilihan supplier (halaman cetak). Hanya baca.
require_once __DIR__ . '/dss_functions.php';
$me = dss_require_access();
$id = (int)($_GET['id'] ?? 0);
$ev = $id > 0 ? dss_fetch_evaluation($pdo, $id) : null;
if (!$ev) { http_response_code(404); render_error_page(404, 'Evaluasi tidak ditemukan', 'Berita acara tidak dapat dibuat.'); }
$criteria = dss_evaluation_criteria($pdo, $id);
$stmt = $pdo->prepare("SELECT r.rank_position, r.total_score, r.is_recommended, s.name AS supplier_name, s.supplier_code, s.payment_terms_days
    FROM dss_evaluation_results r JOIN dss_evaluation_candidates c ON c.id=r.candidate_id JOIN suppliers s ON s.id=c.supplier_id
    WHERE c.evaluation_id=? ORDER BY r.rank_position");
$stmt->execute([$id]);
$results = $stmt->fetchAll();
$sens = $results ? dss_sensitivity($pdo, $id) : null;
$cmp = $results ? dss_compare_methods($pdo, $id) : [];
$rows2 = [];
foreach ($results as $r0) { $rows2[] = $r0; }
$full = $pdo->prepare("SELECT r.rank_position, r.total_score, r.calculation_details, s.name AS supplier_name FROM dss_evaluation_results r JOIN dss_evaluation_candidates c ON c.id=r.candidate_id JOIN suppliers s ON s.id=c.supplier_id WHERE c.evaluation_id=? ORDER BY r.rank_position");
$full->execute([$id]);
$sumRows = $full->fetchAll();
foreach ($sumRows as &$sr) { $sr['details_array'] = json_decode((string)$sr['calculation_details'], true) ?: []; } unset($sr);
$summaryText = $sumRows ? dss_summary($ev, $sumRows, $sens, $cmp) : '';
$mInfo = dss_methods()[$ev['method']] ?? dss_methods()['SAW'];
$poStmt = $pdo->prepare('SELECT po_number, status, total_amount FROM supplier_purchase_orders WHERE evaluation_id=? ORDER BY id');
$poStmt->execute([$id]);
$pos = $poStmt->fetchAll();
$target = $ev['product_name'] ? $ev['product_name'] . ' · ' . $ev['sku'] : 'Supplier umum';
$approved = $ev['status'] === 'approved';
dss_audit($pdo, (int)$me['id'], 'print_report', 'dss_evaluations', $id, null, ['status' => $ev['status']]);
?><!doctype html>
<html lang="id"><head><meta charset="utf-8"><title>Berita Acara <?= e($ev['evaluation_code']) ?></title>
<style>
body{font:14px/1.5 system-ui,Arial,sans-serif;color:#111;max-width:820px;margin:24px auto;padding:0 18px}
h1{font-size:20px;margin:0}h2{font-size:15px;margin:22px 0 6px;border-bottom:1px solid #999;padding-bottom:3px}
table{width:100%;border-collapse:collapse;margin:6px 0}th,td{border:1px solid #bbb;padding:5px 8px;text-align:left;font-size:13px}th{background:#f1f1f1}
.meta td{border:0;padding:2px 8px 2px 0}.sig{display:flex;gap:40px;margin-top:50px}.sig div{flex:1;text-align:center}.sig i{display:block;height:70px}
.wm{color:#b00;font-weight:700;border:2px solid #b00;display:inline-block;padding:2px 10px;margin-top:6px}
.bar{margin-bottom:14px}@media print{.bar{display:none}body{margin:0}}
</style></head><body>
<div class="bar"><button onclick="window.print()">Cetak / simpan PDF</button> <a href="dss_evaluation.php?id=<?= $id ?>">← Kembali</a></div>
<h1>BERITA ACARA PEMILIHAN SUPPLIER</h1>
<div>Neo Apparel · Pengadaan</div>
<?php if (!$approved): ?><div class="wm">BELUM DISETUJUI — <?= e(strtoupper(dss_status_label($ev['status']))) ?></div><?php endif; ?>
<table class="meta"><tr><td>Kode evaluasi</td><td>: <?= e($ev['evaluation_code']) ?></td></tr><tr><td>Judul</td><td>: <?= e($ev['title']) ?></td></tr>
<tr><td>Produk / SKU</td><td>: <?= e($target) ?></td></tr><tr><td>Metode</td><td>: <?= e($mInfo['name']) ?></td></tr>
<tr><td>Tanggal evaluasi</td><td>: <?= e(date('d M Y', strtotime($ev['evaluation_date']))) ?></td></tr>
<tr><td>Disusun oleh</td><td>: <?= e($ev['creator_name'] ?? '-') ?></td></tr>
<tr><td>Disetujui oleh</td><td>: <?= $approved ? e(($ev['approver_name'] ?? '-') . ', ' . date('d M Y H:i', strtotime($ev['approved_at']))) : '-' ?></td></tr></table>
<h2>1. Kriteria dan bobot</h2>
<table><tr><th>Kriteria</th><th>Jenis</th><th>Bobot</th></tr><?php foreach ($criteria as $c): ?><tr><td><?= e($c['criterion_name']) ?></td><td><?= $c['criterion_type'] === 'cost' ? 'Cost (makin kecil makin baik)' : 'Benefit (makin besar makin baik)' ?></td><td><?= dss_number($c['weight_percent']) ?>%</td></tr><?php endforeach; ?></table>
<h2>2. Peringkat hasil perhitungan</h2>
<table><tr><th>Peringkat</th><th>Supplier</th><th>Skor</th><th>Termin</th></tr><?php foreach ($results as $r): ?><tr><td><?= (int)$r['rank_position'] ?><?= $r['is_recommended'] ? ' ★' : '' ?></td><td><?= e($r['supplier_code'] . ' · ' . $r['supplier_name']) ?></td><td><?= dss_number((float)$r['total_score'] * 100) ?></td><td><?= (int)$r['payment_terms_days'] ?> hari</td></tr><?php endforeach; ?><?php if (!$results): ?><tr><td colspan="4">Belum dihitung.</td></tr><?php endif; ?></table>
<?php if ($sens && $sens['rows']): ?><h2>3. Analisis sensitivitas</h2><p>Dengan bobot tiap kriteria digeser ±10 poin, rekomendasi <?= $sens['changes'] === 0 ? 'tidak berubah pada seluruh skenario (stabil).' : 'berubah pada ' . (int)$sens['changes'] . ' dari ' . count($sens['rows']) . ' skenario.' ?> Selisih skor peringkat 1 dan 2: <?= dss_number($sens['margin'] * 100) ?> poin.</p><?php endif; ?>
<?php if ($summaryText): ?><h2>4. Ringkasan hasil</h2><p><?= e($summaryText) ?></p><?php if ($cmp): ?><table><tr><th>Metode</th><th>Pemenang</th></tr><?php foreach ($cmp as $code => $c): ?><tr><td><?= e($code) ?></td><td><?= e($c['winner']) ?></td></tr><?php endforeach; ?></table><?php endif; ?><?php endif; ?>
<h2>5. Keputusan</h2><p><?= nl2br(e($ev['decision_notes'] ?: ($approved ? 'Tidak ada catatan keputusan.' : '-'))) ?></p>
<?php if ($pos): ?><h2>6. Purchase order terkait</h2><table><tr><th>No. PO</th><th>Status</th><th>Total</th></tr><?php foreach ($pos as $p): ?><tr><td><?= e($p['po_number']) ?></td><td><?= e(dss_status_label($p['status'])) ?></td><td><?= e(dss_money($p['total_amount'])) ?></td></tr><?php endforeach; ?></table><?php endif; ?>
<div class="sig"><div>Disusun oleh<i></i><?= e($ev['creator_name'] ?? '………') ?></div><div>Disetujui oleh<i></i><?= e($approved ? ($ev['approver_name'] ?? '') : '………') ?><br><small>Manager</small></div></div>
<p style="margin-top:30px;font-size:12px;color:#666">Dicetak <?= e(date('d M Y H:i')) ?> oleh <?= e($me['name'] ?? '') ?>.</p>
</body></html>
