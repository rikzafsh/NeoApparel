<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

/**
 * Modul DSS pemilihan supplier dikelola MANAGER (pengambil keputusan).
 * - manager : penuh (evaluasi, persetujuan, penerbitan PO, data supplier)
 * - staff   : menyiapkan (evaluasi s.d. hitung, data supplier/penawaran, penerimaan barang) — tidak menyetujui / menerbitkan PO
 * - admin   : hanya melihat (pengawasan & audit)
 */
function dss_require_access(): array
{
    global $pdo;
    return need_role($pdo, ['admin', 'manager', 'staff']);
}

/** Izin per aksi: prepare | master | receive | approve | po. */
function dss_can(string $action): bool
{
    $manager = has_any(['manager']);
    $staff = has_any(['staff']);
    return match ($action) {
        'approve', 'po' => $manager,
        'prepare', 'master', 'receive' => $manager || $staff,
        default => false,
    };
}

function dss_guard(string $action): void
{
    if (!dss_can($action)) {
        throw new RuntimeException($action === 'approve' || $action === 'po'
            ? 'Aksi ini hanya dapat dilakukan oleh Manager.'
            : 'Peran Anda hanya dapat melihat modul ini. Aksi ditolak.');
    }
}

function dss_role_label(): string
{
    if (has_any(['manager'])) return 'Manager';
    if (has_any(['staff'])) return 'Staf (penyusun)';
    return 'Administrator (hanya lihat)';
}

/** Analisis sensitivitas: geser bobot tiap kriteria ±$step poin persentase (bobot lain disesuaikan proporsional). */
function dss_sensitivity(PDO $pdo, int $evaluationId, float $step = 10.0): array
{
    $stmt = $pdo->prepare("SELECT r.candidate_id, r.calculation_details, s.name AS supplier_name FROM dss_evaluation_results r
        JOIN dss_evaluation_candidates c ON c.id=r.candidate_id JOIN suppliers s ON s.id=c.supplier_id
        WHERE c.evaluation_id=? AND c.candidate_status='included'");
    $stmt->execute([$evaluationId]);
    $cands = [];
    $crit = [];
    foreach ($stmt->fetchAll() as $row) {
        $details = json_decode((string)$row['calculation_details'], true);
        if (!is_array($details)) continue;
        $cands[(int)$row['candidate_id']] = ['name' => $row['supplier_name'], 'n' => []];
        foreach ($details as $d) {
            $cid = (int)$d['criterion_id'];
            $crit[$cid] = ['name' => $d['criterion_name'], 'w' => (float)$d['weight_percent']];
            $cands[(int)$row['candidate_id']]['n'][$cid] = (float)$d['normalized_value'];
        }
    }
    if (count($cands) < 2 || !$crit) return ['base' => null, 'rows' => [], 'changes' => 0, 'margin' => null];
    $rank = static function (array $weights) use ($cands): array {
        $tot = [];
        foreach ($cands as $id => $c) {
            $t = 0.0;
            foreach ($weights as $cid => $w) $t += ($c['n'][$cid] ?? 0.0) * $w / 100.0;
            $tot[$id] = $t;
        }
        arsort($tot);
        return $tot;
    };
    $baseW = array_map(static fn($c) => $c['w'], $crit);
    $base = $rank($baseW);
    $keys = array_keys($base);
    $baseWinner = $keys[0];
    $margin = $base[$keys[0]] - $base[$keys[1]];
    $rows = [];
    $changes = 0;
    foreach ($crit as $cid => $c) {
        foreach ([-$step, $step] as $delta) {
            $newW = max(0.0, min(100.0, $c['w'] + $delta));
            $w = $baseW;
            $rest = 100.0 - $c['w'];
            foreach ($w as $k => $v) $w[$k] = $k === $cid ? $newW : ($rest > 0 ? $v * (100.0 - $newW) / $rest : (100.0 - $newW) / max(1, count($w) - 1));
            $t = $rank($w);
            $k2 = array_keys($t);
            $changed = $k2[0] !== $baseWinner;
            if ($changed) $changes++;
            $rows[] = ['criterion' => $c['name'], 'delta' => $delta, 'new_weight' => $newW, 'winner' => $cands[$k2[0]]['name'], 'changed' => $changed];
        }
    }
    return ['base' => $cands[$baseWinner]['name'], 'rows' => $rows, 'changes' => $changes, 'margin' => $margin];
}

/** Penerima notifikasi DSS: seluruh Manager aktif. */
function dss_notify_managers(PDO $pdo, string $title, string $msg, string $rt, int $rid): void
{
    try { notify_roles($pdo, ['manager'], 'procurement', $title, $msg, $rt, $rid); } catch (Throwable $e) { error_log('DSS notify failed: ' . $e->getMessage()); }
}

function dss_missing_tables(): array
{
    global $pdo;
    $required = [
        'suppliers', 'supplier_products', 'dss_criteria', 'dss_evaluations',
        'dss_evaluation_criteria', 'dss_evaluation_candidates',
        'dss_evaluation_scores', 'dss_evaluation_results',
        'supplier_purchase_orders', 'supplier_purchase_order_items',
    ];
    $missing = [];
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
    foreach ($required as $table) {
        $stmt->execute([$table]);
        if ((int)$stmt->fetchColumn() === 0) {
            $missing[] = $table;
        }
    }
    return $missing;
}

function dss_assert_schema(): void
{
    $missing = dss_missing_tables();
    if ($missing) {
        throw new RuntimeException('Tabel DSS belum lengkap: ' . implode(', ', $missing) . '. Impor sql/01_schema_main.sql ke database db_neo_apparel terlebih dahulu.');
    }
}

function dss_variations(PDO $pdo): array
{
    $sql = "SELECT v.id, v.sku, v.color, v.size, v.stock, v.price, p.name AS product_name
            FROM product_variations v
            JOIN products p ON p.id = v.product_id
            WHERE v.is_active = 1
            ORDER BY p.name, v.sku";
    return $pdo->query($sql)->fetchAll();
}

function dss_variation_label(array $variation): string
{
    $extra = trim((string)($variation['color'] ?? '') . ' ' . (string)($variation['size'] ?? ''));
    return (string)$variation['product_name'] . ' · ' . (string)$variation['sku'] . ($extra !== '' ? ' · ' . $extra : '');
}

function dss_status_label(string $status): string
{
    return [
        'draft' => 'Draf',
        'evaluated' => 'Sudah dihitung',
        'approved' => 'Disetujui',
        'cancelled' => 'Dibatalkan',
        'active' => 'Aktif',
        'inactive' => 'Nonaktif',
        'blacklisted' => 'Diblokir',
        'ordered' => 'Dipesan',
        'partially_received' => 'Diterima sebagian',
        'received' => 'Diterima penuh',
        'included' => 'Diikutkan',
        'excluded' => 'Dikecualikan',
    ][$status] ?? ucfirst(str_replace('_', ' ', $status));
}

function dss_status_class(string $status): string
{
    return match ($status) {
        'approved', 'active', 'included' => 'success',
        'evaluated', 'ordered', 'partially_received' => 'info',
        'received' => 'success',
        'draft', 'inactive' => 'warning',
        'cancelled', 'blacklisted', 'excluded' => 'danger',
        default => 'neutral',
    };
}

function dss_money(float|int|string|null $amount): string
{
    return 'Rp ' . number_format((float)$amount, 0, ',', '.');
}

function dss_number(float|int|string|null $value, int $decimals = 2): string
{
    return number_format((float)$value, $decimals, ',', '.');
}

function dss_touch_draft(PDO $pdo, int $evaluationId): void
{
    $stmt = $pdo->prepare('DELETE r FROM dss_evaluation_results r JOIN dss_evaluation_candidates c ON c.id = r.candidate_id WHERE c.evaluation_id = ?');
    $stmt->execute([$evaluationId]);
    $pdo->prepare("UPDATE dss_evaluations SET status = 'draft', approved_by = NULL, approved_at = NULL WHERE id = ? AND status <> 'approved'")->execute([$evaluationId]);
}

function dss_audit(PDO $pdo, ?int $userId, string $action, string $table, ?int $id, ?array $old = null, ?array $new = null): void
{
    // Audit tidak boleh membuat transaksi utama gagal jika skema audit belum tersedia.
    try {
        audit($pdo, $userId, $action, $table, $id, $old, $new);
    } catch (Throwable $ignored) {
        // Aktivitas utama sudah ditangani; kesalahan audit dapat ditinjau dari log PHP.
        error_log('DSS audit failed: ' . $ignored->getMessage());
    }
}

function dss_can_edit(array $evaluation): bool
{
    return in_array($evaluation['status'] ?? '', ['draft', 'evaluated'], true);
}

function dss_fetch_evaluation(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare("SELECT e.*, u.name AS creator_name, au.name AS approver_name,
                                  p.name AS product_name, v.sku, v.color, v.size
                           FROM dss_evaluations e
                           LEFT JOIN users u ON u.id = e.created_by
                           LEFT JOIN users au ON au.id = e.approved_by
                           LEFT JOIN product_variations v ON v.id = e.target_variation_id
                           LEFT JOIN products p ON p.id = v.product_id
                           WHERE e.id = ? LIMIT 1");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function dss_evaluation_criteria(PDO $pdo, int $evaluationId): array
{
    $stmt = $pdo->prepare("SELECT c.id, c.criterion_code, c.criterion_name, c.criterion_type,
                                  c.value_type, c.description, ec.weight_percent
                           FROM dss_evaluation_criteria ec
                           JOIN dss_criteria c ON c.id = ec.criterion_id
                           WHERE ec.evaluation_id = ?
                           ORDER BY c.id");
    $stmt->execute([$evaluationId]);
    return $stmt->fetchAll();
}

function dss_evaluation_candidates(PDO $pdo, int $evaluationId): array
{
    $stmt = $pdo->prepare("SELECT c.*, s.name AS supplier_name, s.supplier_code, s.payment_terms_days,
                                  sp.purchase_price, sp.minimum_order_qty, sp.lead_time_days,
                                  sp.shipping_cost, sp.supplier_sku
                           FROM dss_evaluation_candidates c
                           JOIN suppliers s ON s.id = c.supplier_id
                           LEFT JOIN supplier_products sp ON sp.id = c.supplier_product_id
                           WHERE c.evaluation_id = ?
                           ORDER BY s.name");
    $stmt->execute([$evaluationId]);
    return $stmt->fetchAll();
}

function dss_evaluation_scores_map(PDO $pdo, array $candidateIds): array
{
    if (!$candidateIds) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($candidateIds), '?'));
    $stmt = $pdo->prepare("SELECT candidate_id, criterion_id, raw_value, input_source, notes
                           FROM dss_evaluation_scores WHERE candidate_id IN ($placeholders)");
    $stmt->execute(array_values($candidateIds));
    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $map[(int)$row['candidate_id']][(int)$row['criterion_id']] = $row;
    }
    return $map;
}

function dss_seed_offer_scores(PDO $pdo, int $candidateId, int $supplierId, ?array $offer, int $userId): void
{
    $criteria = $pdo->query('SELECT id, criterion_code FROM dss_criteria WHERE is_active = 1')->fetchAll();
    $ids = [];
    foreach ($criteria as $criterion) {
        $ids[$criterion['criterion_code']] = (int)$criterion['id'];
    }
    $values = [];
    if ($offer) {
        $values['PRICE'] = [(float)$offer['purchase_price'], 'supplier_offer'];
        $values['LEAD_TIME'] = [(float)$offer['lead_time_days'], 'supplier_offer'];
        $values['MIN_ORDER_QTY'] = [(float)$offer['minimum_order_qty'], 'supplier_offer'];
    }
    $paymentStmt = $pdo->prepare('SELECT payment_terms_days FROM suppliers WHERE id = ?');
    $paymentStmt->execute([$supplierId]);
    $values['PAYMENT_TERMS'] = [(float)$paymentStmt->fetchColumn(), 'supplier_offer'];

    // Jika riwayat pengadaan tersedia, gunakan data aktual untuk dua kriteria historis.
    $history = $pdo->prepare("SELECT
        CASE WHEN SUM(i.quantity_received) > 0
             THEN SUM(i.quantity_accepted) / SUM(i.quantity_received) * 100 ELSE NULL END AS acceptance_rate
        FROM supplier_purchase_orders po
        JOIN supplier_purchase_order_items i ON i.purchase_order_id = po.id
        WHERE po.supplier_id = ? AND po.status IN ('partially_received','received')");
    $history->execute([$supplierId]);
    $acceptance = $history->fetchColumn();
    if ($acceptance !== null && $acceptance !== false) {
        $values['ACCEPTANCE_RATE'] = [(float)$acceptance, 'purchase_history'];
    }

    $onTime = $pdo->prepare("SELECT CASE WHEN COUNT(*) > 0
            THEN SUM(CASE WHEN received_date <= expected_delivery_date THEN 1 ELSE 0 END) / COUNT(*) * 100
            ELSE NULL END AS on_time_rate
        FROM supplier_purchase_orders
        WHERE supplier_id = ? AND status IN ('partially_received','received')
          AND received_date IS NOT NULL AND expected_delivery_date IS NOT NULL");
    $onTime->execute([$supplierId]);
    $onTimeRate = $onTime->fetchColumn();
    if ($onTimeRate !== null && $onTimeRate !== false) {
        $values['ON_TIME_RATE'] = [(float)$onTimeRate, 'purchase_history'];
    }

    $save = $pdo->prepare("INSERT INTO dss_evaluation_scores (candidate_id, criterion_id, raw_value, input_source, created_by)
                           VALUES (?, ?, ?, ?, ?)
                           ON DUPLICATE KEY UPDATE
                             raw_value = IF(input_source = 'manual', raw_value, VALUES(raw_value)),
                             input_source = IF(input_source = 'manual', input_source, VALUES(input_source)),
                             updated_at = CURRENT_TIMESTAMP");
    foreach ($values as $code => [$value, $source]) {
        if (isset($ids[$code])) {
            $save->execute([$candidateId, $ids[$code], $value, $source, $userId]);
        }
    }
}

function dss_calculate_saw(PDO $pdo, int $evaluationId): array
{
    $criteria = dss_evaluation_criteria($pdo, $evaluationId);
    $candidates = dss_evaluation_candidates($pdo, $evaluationId);
    $candidates = array_values(array_filter($candidates, static fn(array $candidate): bool => $candidate['candidate_status'] === 'included'));

    if (!$criteria) {
        throw new RuntimeException('Tambahkan minimal satu kriteria aktif pada evaluasi ini.');
    }
    if (count($candidates) < 2) {
        throw new RuntimeException('Tambahkan minimal dua supplier yang diikutkan agar perbandingan bermakna.');
    }
    $weightTotal = array_sum(array_map(static fn(array $c): float => (float)$c['weight_percent'], $criteria));
    if (abs($weightTotal - 100.0) > 0.02) {
        throw new RuntimeException('Total bobot saat ini ' . dss_number($weightTotal) . '%. Atur total bobot menjadi 100%.');
    }

    $ids = array_map(static fn(array $c): int => (int)$c['id'], $candidates);
    $scoresMap = dss_evaluation_scores_map($pdo, $ids);
    $valuesByCriterion = [];
    foreach ($criteria as $criterion) {
        $criterionId = (int)$criterion['id'];
        $values = [];
        foreach ($candidates as $candidate) {
            $candidateId = (int)$candidate['id'];
            if (!isset($scoresMap[$candidateId][$criterionId])) {
                throw new RuntimeException('Nilai kriteria "' . $criterion['criterion_name'] . '" untuk supplier ' . $candidate['supplier_name'] . ' belum diisi. Lengkapi semua nilai sebelum menghitung.');
            }
            $value = (float)$scoresMap[$candidateId][$criterionId]['raw_value'];
            if ($value < 0 || !is_finite($value)) {
                throw new RuntimeException('Nilai kriteria harus berupa angka yang valid dan tidak negatif.');
            }
            if ($criterion['value_type'] === 'percentage' && $value > 100) {
                throw new RuntimeException('Nilai persentase kriteria ' . $criterion['criterion_name'] . ' tidak boleh melebihi 100.');
            }
            if ($criterion['value_type'] === 'rating' && ($value < 1 || $value > 5)) {
                throw new RuntimeException('Rating kriteria ' . $criterion['criterion_name'] . ' harus berada pada skala 1–5.');
            }
            $values[$candidateId] = $value;
        }
        $valuesByCriterion[$criterionId] = $values;
    }

    $results = [];
    foreach ($candidates as $candidate) {
        $candidateId = (int)$candidate['id'];
        $total = 0.0;
        $detail = [];
        foreach ($criteria as $criterion) {
            $criterionId = (int)$criterion['id'];
            $raw = $valuesByCriterion[$criterionId][$candidateId];
            $series = array_values($valuesByCriterion[$criterionId]);
            if ($criterion['criterion_type'] === 'benefit') {
                $best = max($series);
                $normalized = $best > 0 ? $raw / $best : 0.0;
            } else {
                $best = min($series);
                if ($raw == 0.0) {
                    $normalized = ($best == 0.0) ? 1.0 : 0.0;
                } else {
                    $normalized = $best / $raw;
                }
            }
            $weighted = $normalized * ((float)$criterion['weight_percent'] / 100.0);
            $total += $weighted;
            $detail[] = [
                'criterion_id' => $criterionId,
                'criterion_code' => $criterion['criterion_code'],
                'criterion_name' => $criterion['criterion_name'],
                'type' => $criterion['criterion_type'],
                'raw_value' => $raw,
                'normalized_value' => $normalized,
                'weight_percent' => (float)$criterion['weight_percent'],
                'weighted_score' => $weighted,
            ];
        }
        $results[] = ['candidate' => $candidate, 'total_score' => $total, 'details' => $detail];
    }
    usort($results, static function (array $a, array $b): int {
        $scoreOrder = $b['total_score'] <=> $a['total_score'];
        return $scoreOrder !== 0 ? $scoreOrder : strcmp((string)$a['candidate']['supplier_name'], (string)$b['candidate']['supplier_name']);
    });

    $pdo->beginTransaction();
    try {
        $delete = $pdo->prepare('DELETE r FROM dss_evaluation_results r JOIN dss_evaluation_candidates c ON c.id = r.candidate_id WHERE c.evaluation_id = ?');
        $delete->execute([$evaluationId]);
        $save = $pdo->prepare('INSERT INTO dss_evaluation_results (candidate_id, total_score, rank_position, is_recommended, calculation_details, algorithm_version, calculated_at) VALUES (?, ?, ?, ?, ?, ?, NOW())');
        foreach ($results as $index => $result) {
            $save->execute([
                (int)$result['candidate']['id'],
                $result['total_score'],
                $index + 1,
                $index === 0 ? 1 : 0,
                json_encode($result['details'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'SAW-1.0',
            ]);
        }
        $pdo->prepare("UPDATE dss_evaluations SET status = 'evaluated' WHERE id = ?")->execute([$evaluationId]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    return $results;
}

/* ===================== Purchase Order supplier (v2.8) ===================== */

const DSS_PO_TRANSITIONS = [
    'draft' => ['ordered', 'cancelled'],
    'ordered' => ['cancelled'],             // penerimaan mengubah status ke partially_received/received secara otomatis
    'partially_received' => [],
    'received' => [],
    'cancelled' => [],
];

function dss_po_next_number(PDO $pdo): string
{
    $max = (int)$pdo->query("SELECT COALESCE(MAX(CAST(SUBSTRING(po_number, 7) AS UNSIGNED)),0) FROM supplier_purchase_orders WHERE po_number REGEXP '^PO-NA-[0-9]+$'")->fetchColumn();
    return 'PO-NA-' . str_pad((string)($max + 1), 4, '0', STR_PAD_LEFT);
}

/** Supplier terpilih (peringkat 1) dari evaluasi yang sudah disetujui. */
function dss_evaluation_winner(PDO $pdo, int $evaluationId): ?array
{
    $s = $pdo->prepare("SELECT e.id, e.title, e.target_variation_id, c.supplier_id, c.supplier_product_id, sp.purchase_price, sp.minimum_order_qty, sp.lead_time_days, sp.shipping_cost, s.name AS supplier_name
        FROM dss_evaluations e JOIN dss_evaluation_candidates c ON c.evaluation_id=e.id
        JOIN dss_evaluation_results r ON r.candidate_id=c.id AND r.is_recommended=1
        JOIN suppliers s ON s.id=c.supplier_id LEFT JOIN supplier_products sp ON sp.id=c.supplier_product_id
        WHERE e.id=? AND e.status='approved' LIMIT 1");
    $s->execute([$evaluationId]);
    return $s->fetch() ?: null;
}

/** Buat PO multi-item. $items: [['variation_id','offer_id','qty','unit_cost'], ...]. */
function dss_po_create(PDO $pdo, int $userId, array $d, array $items): int
{
    $supplierId = (int)($d['supplier_id'] ?? 0);
    $evaluationId = (int)($d['evaluation_id'] ?? 0);
    $orderDate = (string)($d['order_date'] ?? '');
    $expected = (string)($d['expected_delivery_date'] ?? '');
    foreach (['tanggal pemesanan' => $orderDate, 'estimasi penerimaan' => $expected] as $label => $v) {
        if ($v === '' && $label === 'estimasi penerimaan') continue;
        $o = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        if (!$o || $o->format('Y-m-d') !== $v) throw new RuntimeException('Format ' . $label . ' tidak valid.');
    }
    if ($expected !== '' && $expected < $orderDate) throw new RuntimeException('Estimasi penerimaan tidak boleh sebelum tanggal pemesanan.');
    $shipping = (float)($d['shipping_cost'] ?? 0); $other = (float)($d['other_cost'] ?? 0);
    if ($shipping < 0 || $other < 0) throw new RuntimeException('Biaya tambahan tidak boleh negatif.');
    $notes = trim((string)($d['notes'] ?? ''));
    if (mb_strlen($notes) > 6000) throw new RuntimeException('Catatan terlalu panjang.');

    $sup = $pdo->prepare('SELECT status FROM suppliers WHERE id=?'); $sup->execute([$supplierId]);
    $supStatus = $sup->fetchColumn();
    if ($supStatus !== 'active') throw new RuntimeException('PO baru hanya dapat dibuat untuk supplier aktif.');

    if ($evaluationId > 0) {
        $win = dss_evaluation_winner($pdo, $evaluationId);
        if (!$win) throw new RuntimeException('Evaluasi belum disetujui atau tidak ditemukan.');
        if ((int)$win['supplier_id'] !== $supplierId) throw new RuntimeException('PO dari evaluasi harus memakai supplier terpilih: ' . $win['supplier_name'] . '.');
    }
    $clean = [];
    $seen = [];
    foreach ($items as $it) {
        $vid = (int)($it['variation_id'] ?? 0); $qty = filter_var($it['qty'] ?? 0, FILTER_VALIDATE_INT); $cost = filter_var($it['unit_cost'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($vid === 0 && !$qty) continue;                 // baris kosong
        if ($vid < 1 || $qty === false || $qty < 1 || $cost === false || $cost < 0) throw new RuntimeException('Setiap item wajib memiliki produk, jumlah ≥ 1 dan harga ≥ 0.');
        if (isset($seen[$vid])) throw new RuntimeException('Produk yang sama tidak boleh muncul dua kali dalam satu PO.');
        $seen[$vid] = true;
        $chk = $pdo->prepare('SELECT id FROM product_variations WHERE id=? AND is_active=1'); $chk->execute([$vid]);
        if (!$chk->fetchColumn()) throw new RuntimeException('Variasi produk tidak ditemukan atau nonaktif.');
        $offerId = (int)($it['offer_id'] ?? 0);
        if ($offerId === 0) {
            $f = $pdo->prepare('SELECT id FROM supplier_products WHERE supplier_id=? AND variation_id=? AND is_active=1 LIMIT 1'); $f->execute([$supplierId, $vid]);
            $offerId = (int)($f->fetchColumn() ?: 0);
        }
        if ($offerId > 0) {
            $o = $pdo->prepare('SELECT supplier_id, variation_id FROM supplier_products WHERE id=? AND is_active=1'); $o->execute([$offerId]); $off = $o->fetch();
            if (!$off || (int)$off['supplier_id'] !== $supplierId || (int)$off['variation_id'] !== $vid) throw new RuntimeException('Penawaran harus cocok dengan supplier dan produk.');
        }
        $clean[] = ['v' => $vid, 'o' => $offerId ?: null, 'q' => $qty, 'c' => $cost];
    }
    if (!$clean) throw new RuntimeException('Tambahkan minimal satu item.');
    $subtotal = 0.0; foreach ($clean as $c) $subtotal += $c['q'] * $c['c'];
    $status = (($d['issue'] ?? '') === '1') ? 'ordered' : 'draft';

    $pdo->beginTransaction();
    try {
        $number = dss_po_next_number($pdo);
        $pdo->prepare('INSERT INTO supplier_purchase_orders (po_number,supplier_id,evaluation_id,status,order_date,expected_delivery_date,subtotal,shipping_cost,other_cost,total_amount,notes,created_by,ordered_by,ordered_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$number, $supplierId, $evaluationId ?: null, $status, $orderDate, $expected ?: null, $subtotal, $shipping, $other, $subtotal + $shipping + $other, $notes ?: null, $userId, $status === 'ordered' ? $userId : null, $status === 'ordered' ? date('Y-m-d H:i:s') : null]);
        $poId = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare('INSERT INTO supplier_purchase_order_items (purchase_order_id,variation_id,supplier_product_id,quantity_ordered,unit_cost,line_total) VALUES (?,?,?,?,?,?)');
        foreach ($clean as $c) $ins->execute([$poId, $c['v'], $c['o'], $c['q'], $c['c'], $c['q'] * $c['c']]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    dss_audit($pdo, $userId, 'create', 'supplier_purchase_orders', $poId, null, ['po_number' => $number, 'supplier_id' => $supplierId, 'evaluation_id' => $evaluationId ?: null, 'status' => $status, 'items' => count($clean), 'total' => $subtotal + $shipping + $other]);
    return $poId;
}

function dss_po_transition(PDO $pdo, int $poId, string $to, int $userId, string $reason = ''): void
{
    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare('SELECT * FROM supplier_purchase_orders WHERE id=? FOR UPDATE'); $s->execute([$poId]); $po = $s->fetch();
        if (!$po) throw new RuntimeException('PO tidak ditemukan.');
        if (!in_array($to, DSS_PO_TRANSITIONS[$po['status']] ?? [], true)) throw new RuntimeException('Perubahan status ' . dss_status_label($po['status']) . ' → ' . dss_status_label($to) . ' tidak diizinkan.');
        if ($to === 'cancelled' && $reason === '') throw new RuntimeException('Alasan pembatalan wajib diisi.');
        $notes = $po['notes'];
        if ($to === 'cancelled') $notes = trim(($notes ? $notes . "\n" : '') . '[Dibatalkan] ' . $reason);
        $pdo->prepare('UPDATE supplier_purchase_orders SET status=?, notes=?, ordered_by=IF(?="ordered",?,ordered_by), ordered_at=IF(?="ordered",NOW(),ordered_at) WHERE id=?')->execute([$to, $notes, $to, $userId, $to, $poId]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    dss_audit($pdo, $userId, 'po_' . $to, 'supplier_purchase_orders', $poId, ['status' => $po['status']], ['status' => $to, 'reason' => $reason ?: null]);
}

/** Catat penerimaan (nilai kumulatif per item). Menambah stok sebesar selisih jumlah lolos kualitas. */
function dss_po_receive(PDO $pdo, int $poId, array $lines, string $receivedDate, int $userId): void
{
    $o = DateTimeImmutable::createFromFormat('!Y-m-d', $receivedDate);
    if (!$o || $o->format('Y-m-d') !== $receivedDate) throw new RuntimeException('Tanggal penerimaan tidak valid.');
    if ($receivedDate > date('Y-m-d')) throw new RuntimeException('Tanggal penerimaan tidak boleh di masa depan.');
    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare('SELECT * FROM supplier_purchase_orders WHERE id=? FOR UPDATE'); $s->execute([$poId]); $po = $s->fetch();
        if (!$po) throw new RuntimeException('PO tidak ditemukan.');
        if (!in_array($po['status'], ['ordered', 'partially_received'], true)) throw new RuntimeException('Penerimaan hanya dapat dicatat untuk PO berstatus Dipesan atau Diterima sebagian.');
        if ($receivedDate < $po['order_date']) throw new RuntimeException('Tanggal penerimaan tidak boleh sebelum tanggal pemesanan.');
        $it = $pdo->prepare('SELECT * FROM supplier_purchase_order_items WHERE purchase_order_id=? FOR UPDATE'); $it->execute([$poId]); $items = $it->fetchAll();
        $upd = $pdo->prepare('UPDATE supplier_purchase_order_items SET quantity_received=?, quantity_accepted=? WHERE id=?');
        $stockSel = $pdo->prepare('SELECT stock FROM product_variations WHERE id=? FOR UPDATE');
        $stockUpd = $pdo->prepare('UPDATE product_variations SET stock=? WHERE id=?');
        $mov = $pdo->prepare("INSERT INTO inventory_movements (variation_id,movement_type,quantity,stock_before,stock_after,reference_type,reference_id,notes,created_by) VALUES (?,?,?,?,?,?,?,?,?)");
        $allFull = true; $anyReceived = false; $stockAdded = 0; $changes = [];
        foreach ($items as $item) {
            $iid = (int)$item['id'];
            $rec = filter_var($lines[$iid]['received'] ?? $item['quantity_received'], FILTER_VALIDATE_INT);
            $acc = filter_var($lines[$iid]['accepted'] ?? $item['quantity_accepted'], FILTER_VALIDATE_INT);
            if ($rec === false || $acc === false || $rec < 0 || $acc < 0) throw new RuntimeException('Jumlah diterima/lolos harus bilangan bulat ≥ 0.');
            if ($rec < (int)$item['quantity_received'] || $acc < (int)$item['quantity_accepted']) throw new RuntimeException('Jumlah penerimaan bersifat kumulatif dan tidak boleh lebih kecil dari yang sudah dicatat.');
            if ($rec > (int)$item['quantity_ordered']) throw new RuntimeException('Jumlah diterima tidak boleh melebihi jumlah dipesan.');
            if ($acc > $rec) throw new RuntimeException('Jumlah lolos kualitas tidak boleh melebihi jumlah diterima.');
            $delta = $acc - (int)$item['quantity_accepted'];
            if ($rec !== (int)$item['quantity_received'] || $acc !== (int)$item['quantity_accepted']) $changes[] = $iid;
            $upd->execute([$rec, $acc, $iid]);
            if ($delta > 0) {
                $stockSel->execute([(int)$item['variation_id']]); $before = (int)$stockSel->fetchColumn();
                $stockUpd->execute([$before + $delta, (int)$item['variation_id']]);
                $mov->execute([(int)$item['variation_id'], 'purchase', $delta, $before, $before + $delta, 'supplier_po', $poId, 'Penerimaan ' . $po['po_number'], $userId]);
                $stockAdded += $delta;
            }
            if ($rec > 0) $anyReceived = true;
            if ($rec < (int)$item['quantity_ordered']) $allFull = false;
        }
        if (!$changes) throw new RuntimeException('Tidak ada perubahan jumlah penerimaan.');
        $newStatus = $allFull ? 'received' : ($anyReceived ? 'partially_received' : $po['status']);
        $pdo->prepare('UPDATE supplier_purchase_orders SET status=?, received_date=? WHERE id=?')->execute([$newStatus, $receivedDate, $poId]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    dss_audit($pdo, $userId, 'po_receive', 'supplier_purchase_orders', $poId, ['status' => $po['status']], ['status' => $newStatus, 'received_date' => $receivedDate, 'stock_added' => $stockAdded]);
    if ($newStatus === 'received') dss_notify_managers($pdo, 'PO diterima penuh', $po['po_number'] . ' telah diterima penuh; stok bertambah ' . $stockAdded . ' unit (lolos kualitas).', 'supplier_po', $poId);
}
