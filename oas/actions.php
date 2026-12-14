<?php
/** OAS — penanganan aksi POST (dipanggil dari office.php). Semua aksi: CSRF, otorisasi, audit, lalu redirect (PRG). */
defined('OAS') || exit;

$act = (string)($_POST['action'] ?? '');
$uid = (int)$u['id'];
$mgmt = oas_is_mgmt();

$back = (string)($_POST['back'] ?? 'office.php');
if (!preg_match('~^(office\.php|order_detail\.php)(\?[A-Za-z0-9_=&%\-\.]*)?(#[A-Za-z0-9_\-]*)?$~', $back)) { $back = 'office.php'; }
$fail = function (string $m) use ($back): never { flash('error', $m); go($back); };
$ok = function (string $m) use ($back): never { flash('success', $m); go($back); };

try {
    switch ($act) {

        /* ---------- PESANAN ---------- */
        case 'order_change':
            $ok(oas_order_change($pdo, (int)($_POST['order_id'] ?? 0), (string)($_POST['to'] ?? ''), $u, [
                'reason' => $_POST['reason'] ?? '', 'courier' => $_POST['courier'] ?? '', 'service' => $_POST['service'] ?? '',
                'tracking' => $_POST['tracking'] ?? '', 'ship_note' => $_POST['ship_note'] ?? '',
            ]));
        case 'order_paid':
            $ok(oas_order_mark_paid($pdo, (int)($_POST['order_id'] ?? 0), $u, (string)($_POST['ref'] ?? '')));
        case 'orders_expire':
            if (!$mgmt) { $fail('Hanya manager/admin yang dapat menjalankan pembatalan otomatis.'); }
            $n = oas_expire_orders($pdo, 24, $u);
            audit($pdo, $uid, 'ORDERS_EXPIRE', 'orders', null, null, ['cancelled' => $n]);
            $ok($n ? "$n pesanan kedaluwarsa dibatalkan dan stoknya dikembalikan." : 'Tidak ada pesanan kedaluwarsa.');

        /* ---------- STOK ---------- */
        case 'stock_move':
            $vid = (int)($_POST['variation_id'] ?? 0);
            $mode = (string)($_POST['mode'] ?? '');
            $qty = (int)($_POST['qty'] ?? 0);
            $note = trim((string)($_POST['note'] ?? ''));
            if (!in_array($mode, ['in', 'damage', 'loss', 'set'], true)) { $fail('Jenis penyesuaian tidak valid.'); }
            if ($qty < 0 || ($mode !== 'set' && $qty === 0)) { $fail('Jumlah harus lebih dari 0.'); }
            if ($mode !== 'in' && $note === '') { $fail('Catatan/alasan wajib diisi untuk pengurangan atau stok opname.'); }
            $pdo->beginTransaction();
            try {
                $cur = $pdo->prepare('SELECT stock FROM product_variations WHERE id = ?');
                $cur->execute([$vid]);
                $stockNow = $cur->fetchColumn();
                if ($stockNow === false) { throw new RuntimeException('Variasi produk tidak ditemukan.'); }
                [$delta, $type] = match ($mode) {
                    'in' => [$qty, 'restock'],
                    'damage' => [-$qty, 'damage'],
                    'loss' => [-$qty, 'loss'],
                    default => [$qty - (int)$stockNow, 'adjustment'],
                };
                if ($delta === 0) { throw new RuntimeException('Stok sudah sama, tidak ada perubahan.'); }
                [$before, $after] = oas_stock_move($pdo, $vid, $type, $delta, $note !== '' ? $note : ($mode === 'in' ? 'Barang masuk' : ''), $uid, 'manual', null);
                audit($pdo, $uid, 'STOCK_ADJUST', 'product_variations', $vid, ['stock' => $before], ['stock' => $after, 'type' => $type, 'note' => $note]);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                throw $e;
            }
            es_fire_event($pdo, 'stock.adjusted', ['variation' => [$vid]], $uid);
            $ok("Stok diperbarui: $before → $after.");

        /* ---------- TUGAS ---------- */
        case 'task_create':
        case 'task_update':
            $title = trim((string)($_POST['title'] ?? ''));
            $desc = trim((string)($_POST['description'] ?? ''));
            $ass = (int)($_POST['assignee_id'] ?? 0);
            $pri = (string)($_POST['priority'] ?? 'medium');
            $dueRaw = trim((string)($_POST['due_date'] ?? ''));
            $due = $dueRaw !== '' && strtotime($dueRaw) ? date('Y-m-d H:i:s', strtotime($dueRaw)) : null;
            $relOrder = null;
            if (trim((string)($_POST['order_number'] ?? '')) !== '') {
                $ro = $pdo->prepare('SELECT id FROM orders WHERE order_number = ?');
                $ro->execute([trim((string)$_POST['order_number'])]);
                $relOrder = $ro->fetchColumn() ?: null;
                if (!$relOrder) { $fail('Nomor pesanan terkait tidak ditemukan.'); }
            }
            if ($title === '' || mb_strlen($title) > 200) { $fail('Judul tugas wajib diisi (maks. 200 karakter).'); }
            if (!in_array($pri, ['low', 'medium', 'high', 'urgent'], true)) { $fail('Prioritas tidak valid.'); }
            if ($ass && !in_array($ass, array_map('intval', array_column($employees, 'id')), true)) { $fail('Penerima tugas harus karyawan.'); }
            if ($act === 'task_create') {
                $pdo->prepare("INSERT INTO tasks(assigner_id,assignee_id,related_order_id,title,description,priority,status,due_date) VALUES(?,?,?,?,?,?,'pending',?)")
                    ->execute([$uid, $ass ?: null, $relOrder, $title, $desc ?: null, $pri, $due]);
                $tid = (int)$pdo->lastInsertId();
                if ($ass && $ass !== $uid) { notify($pdo, $ass, 'task', 'Tugas baru untuk Anda', "{$u['name']} menugaskan: {$title}" . ($due ? ' (tenggat ' . date('d M H:i', strtotime($due)) . ')' : '') . '.', 'task', $tid); }
                audit($pdo, $uid, 'CREATE', 'tasks', $tid, null, ['title' => $title, 'assignee' => $ass]);
                $ok('Tugas dibuat.');
            }
            $tid = (int)($_POST['task_id'] ?? 0);
            $st = $pdo->prepare('SELECT * FROM tasks WHERE id = ?'); $st->execute([$tid]); $t = $st->fetch();
            if (!$t) { $fail('Tugas tidak ditemukan.'); }
            if (!$mgmt && (int)$t['assigner_id'] !== $uid) { $fail('Hanya pembuat tugas atau manager yang dapat mengubah detail tugas.'); }
            $pdo->prepare('UPDATE tasks SET title=?, description=?, assignee_id=?, related_order_id=?, priority=?, due_date=? WHERE id=?')->execute([$title, $desc ?: null, $ass ?: null, $relOrder, $pri, $due, $tid]);
            if ($ass && $ass !== (int)$t['assignee_id'] && $ass !== $uid) { notify($pdo, $ass, 'task', 'Tugas dialihkan kepada Anda', "{$u['name']} menugaskan: {$title}.", 'task', $tid); }
            audit($pdo, $uid, 'UPDATE', 'tasks', $tid, ['title' => $t['title'], 'assignee' => $t['assignee_id'], 'priority' => $t['priority']], ['title' => $title, 'assignee' => $ass, 'priority' => $pri]);
            $ok('Tugas diperbarui.');

        case 'task_status':
            $tid = (int)($_POST['task_id'] ?? 0);
            $to = (string)($_POST['status'] ?? '');
            $st = $pdo->prepare('SELECT * FROM tasks WHERE id = ?'); $st->execute([$tid]); $t = $st->fetch();
            if (!$t || !in_array($to, ['pending', 'in_progress', 'completed', 'cancelled'], true)) { $fail('Tugas/status tidak valid.'); }
            if (!$mgmt && (int)$t['assignee_id'] !== $uid && (int)$t['assigner_id'] !== $uid) { $fail('Anda tidak memiliki akses ke tugas ini.'); }
            if ($to === 'cancelled' && !$mgmt && (int)$t['assigner_id'] !== $uid) { $fail('Hanya pembuat tugas atau manager yang dapat membatalkan.'); }
            if ($t['status'] === $to) { $ok('Status tidak berubah.'); }
            $pdo->prepare('UPDATE tasks SET status=?, completed_at=? WHERE id=?')->execute([$to, $to === 'completed' ? date('Y-m-d H:i:s') : null, $tid]);
            audit($pdo, $uid, 'STATUS_CHANGE', 'tasks', $tid, ['status' => $t['status']], ['status' => $to]);
            // beri tahu pihak lain (pembuat ↔ penerima)
            foreach (array_unique(array_filter([(int)$t['assigner_id'], (int)$t['assignee_id']])) as $other) {
                if ($other !== $uid) { notify($pdo, $other, 'task', 'Status tugas berubah', "\"{$t['title']}\" → " . status_label($to) . " oleh {$u['name']}.", 'task', $tid); }
            }
            $ok('Status tugas: ' . status_label($to) . '.');

        case 'task_comment':
            $tid = (int)($_POST['task_id'] ?? 0);
            $body = trim((string)($_POST['body'] ?? ''));
            $st = $pdo->prepare('SELECT * FROM tasks WHERE id = ?'); $st->execute([$tid]); $t = $st->fetch();
            if (!$t || $body === '') { $fail('Komentar kosong atau tugas tidak ditemukan.'); }
            if (!$mgmt && (int)$t['assignee_id'] !== $uid && (int)$t['assigner_id'] !== $uid) { $fail('Anda tidak memiliki akses ke tugas ini.'); }
            $pdo->prepare('INSERT INTO task_comments(task_id,user_id,body) VALUES(?,?,?)')->execute([$tid, $uid, mb_substr($body, 0, 1000)]);
            foreach (array_unique(array_filter([(int)$t['assigner_id'], (int)$t['assignee_id']])) as $other) {
                if ($other !== $uid) { notify($pdo, $other, 'task', 'Komentar baru pada tugas', "{$u['name']} berkomentar di \"{$t['title']}\".", 'task', $tid); }
            }
            $ok('Komentar ditambahkan.');

        /* ---------- DOKUMEN ---------- */
        case 'doc_upload':
            $title = trim((string)($_POST['title'] ?? ''));
            $approver = (int)($_POST['approver_id'] ?? 0);
            if ($title === '' || mb_strlen($title) > 200) { $fail('Judul dokumen wajib diisi (maks. 200 karakter).'); }
            if ($approver && !in_array($approver, array_map('intval', array_column(oas_approvers($pdo), 'id')), true)) { $fail('Approver harus manager atau admin.'); }
            if ($approver === $uid) { $fail('Anda tidak dapat menyetujui dokumen Anda sendiri.'); }
            $f = oas_doc_store($_FILES['document'] ?? []);
            $pdo->beginTransaction();
            try {
                $pdo->prepare('INSERT INTO documents(owner_id,title,file_path,file_name,mime_type,file_size,status) VALUES(?,?,?,?,?,?,?)')
                    ->execute([$uid, $title, $f['path'], $f['name'], $f['mime'], $f['size'], $approver ? 'under_review' : 'draft']);
                $did = (int)$pdo->lastInsertId();
                if ($approver) { $pdo->prepare("INSERT INTO approvals(document_id,approver_id,status) VALUES(?,?,'pending')")->execute([$did, $approver]); }
                audit($pdo, $uid, 'CREATE', 'documents', $did, null, ['title' => $title, 'approver' => $approver]);
                $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $e; }
            if ($approver) { notify($pdo, $approver, 'approval', 'Dokumen menunggu persetujuan', "{$u['name']} mengajukan \"{$title}\".", 'approval', $did); }
            $ok($approver ? 'Dokumen diunggah dan diajukan untuk persetujuan.' : 'Dokumen disimpan sebagai draf.');

        case 'doc_resubmit':
            $did = (int)($_POST['document_id'] ?? 0);
            $approver = (int)($_POST['approver_id'] ?? 0);
            $st = $pdo->prepare('SELECT * FROM documents WHERE id = ? AND owner_id = ?'); $st->execute([$did, $uid]); $d = $st->fetch();
            if (!$d || !in_array($d['status'], ['draft'], true)) { $fail('Hanya dokumen draf milik Anda yang dapat diajukan.'); }
            if (!in_array($approver, array_map('intval', array_column(oas_approvers($pdo), 'id')), true) || $approver === $uid) { $fail('Pilih approver (manager/admin) yang valid.'); }
            $newFile = null;
            if (($_FILES['document']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) { $newFile = oas_doc_store($_FILES['document']); }
            $pdo->beginTransaction();
            try {
                if ($newFile) {
                    $pdo->prepare('UPDATE documents SET file_path=?, file_name=?, mime_type=?, file_size=?, status=? WHERE id=?')->execute([$newFile['path'], $newFile['name'], $newFile['mime'], $newFile['size'], 'under_review', $did]);
                } else { $pdo->prepare("UPDATE documents SET status='under_review' WHERE id=?")->execute([$did]); }
                $pdo->prepare("INSERT INTO approvals(document_id,approver_id,status) VALUES(?,?,'pending')")->execute([$did, $approver]);
                audit($pdo, $uid, 'RESUBMIT', 'documents', $did, ['status' => $d['status']], ['status' => 'under_review', 'new_file' => (bool)$newFile]);
                $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $e; }
            notify($pdo, $approver, 'approval', 'Dokumen diajukan ulang', "{$u['name']} mengajukan ulang \"{$d['title']}\".", 'approval', $did);
            $ok('Dokumen diajukan ulang.');

        case 'doc_archive':
        case 'doc_delete':
            $did = (int)($_POST['document_id'] ?? 0);
            $st = $pdo->prepare('SELECT * FROM documents WHERE id = ?'); $st->execute([$did]); $d = $st->fetch();
            if (!$d || ((int)$d['owner_id'] !== $uid && !$mgmt)) { $fail('Dokumen tidak ditemukan atau bukan milik Anda.'); }
            if ($act === 'doc_archive') {
                $pdo->prepare("UPDATE documents SET status='archived' WHERE id=?")->execute([$did]);
                audit($pdo, $uid, 'ARCHIVE', 'documents', $did, ['status' => $d['status']], ['status' => 'archived']);
                $ok('Dokumen diarsipkan.');
            }
            if (!in_array($d['status'], ['draft', 'archived'], true)) { $fail('Hanya dokumen draf atau arsip yang dapat dihapus.'); }
            $pdo->prepare('DELETE FROM documents WHERE id=?')->execute([$did]);
            if (str_starts_with($d['file_path'], 'storage/documents/')) { $abs = oas_doc_file($d); if ($abs) { @unlink($abs); } }
            audit($pdo, $uid, 'DELETE', 'documents', $did, ['title' => $d['title']], null);
            $ok('Dokumen dihapus.');

        /* ---------- PERSETUJUAN ---------- */
        case 'approval_decide':
            $aid = (int)($_POST['approval_id'] ?? 0);
            $to = (string)($_POST['status'] ?? '');
            $comment = trim((string)($_POST['comments'] ?? ''));
            $st = $pdo->prepare("SELECT a.*, d.title, d.owner_id FROM approvals a JOIN documents d ON d.id = a.document_id WHERE a.id = ? AND a.approver_id = ? AND a.status = 'pending'");
            $st->execute([$aid, $uid]); $a = $st->fetch();
            if (!$a || !in_array($to, ['approved', 'rejected'], true)) { $fail('Persetujuan tidak valid atau sudah diproses.'); }
            if ($to === 'rejected' && $comment === '') { $fail('Alasan penolakan wajib diisi agar pemilik dokumen dapat memperbaiki.'); }
            $pdo->beginTransaction();
            try {
                $pdo->prepare('UPDATE approvals SET status=?, comments=?, decided_at=NOW() WHERE id=?')->execute([$to, $comment ?: null, $aid]);
                // ditolak → kembali ke draf agar bisa direvisi & diajukan ulang
                $pdo->prepare('UPDATE documents SET status=? WHERE id=?')->execute([$to === 'approved' ? 'approved' : 'draft', $a['document_id']]);
                audit($pdo, $uid, 'APPROVAL_' . strtoupper($to), 'documents', (int)$a['document_id'], ['status' => 'under_review'], ['status' => $to, 'comment' => $comment]);
                $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $e; }
            notify($pdo, (int)$a['owner_id'], 'approval', $to === 'approved' ? 'Dokumen disetujui' : 'Dokumen perlu revisi',
                "\"{$a['title']}\" " . ($to === 'approved' ? 'disetujui' : 'ditolak') . " oleh {$u['name']}." . ($comment ? " Catatan: {$comment}" : ''), 'document', (int)$a['document_id']);
            $ok($to === 'approved' ? 'Dokumen disetujui.' : 'Dokumen ditolak dan dikembalikan ke pemilik.');
    }
} catch (RuntimeException $e) {
    $fail($e->getMessage());
}
$fail('Aksi tidak dikenal.');
