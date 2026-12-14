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
            $recur = (string)($_POST['recur'] ?? 'none'); if (!isset(OAS_RECUR[$recur])) { $recur = 'none'; }
            $untilRaw = trim((string)($_POST['recur_until'] ?? ''));
            $until = $recur !== 'none' && $untilRaw !== '' && strtotime($untilRaw) ? date('Y-m-d', strtotime($untilRaw)) : null;
            if ($recur !== 'none' && !$due) { $fail('Tugas berulang wajib memiliki tenggat.'); }
            if ($until && $due && $until < substr($due, 0, 10)) { $fail('Batas pengulangan tidak boleh sebelum tenggat pertama.'); }
            if ($act === 'task_create') {
                $pdo->prepare("INSERT INTO tasks(assigner_id,assignee_id,related_order_id,title,description,priority,status,due_date,recur,recur_until) VALUES(?,?,?,?,?,?,'pending',?,?,?)")
                    ->execute([$uid, $ass ?: null, $relOrder, $title, $desc ?: null, $pri, $due, $recur, $until]);
                $tid = (int)$pdo->lastInsertId();
                if ($ass && $ass !== $uid) { notify($pdo, $ass, 'task', 'Tugas baru untuk Anda', "{$u['name']} menugaskan: {$title}" . ($due ? ' (tenggat ' . date('d M H:i', strtotime($due)) . ')' : '') . '.', 'task', $tid); }
                audit($pdo, $uid, 'CREATE', 'tasks', $tid, null, ['title' => $title, 'assignee' => $ass]);
                $ok('Tugas dibuat.');
            }
            $tid = (int)($_POST['task_id'] ?? 0);
            $st = $pdo->prepare('SELECT * FROM tasks WHERE id = ?'); $st->execute([$tid]); $t = $st->fetch();
            if (!$t) { $fail('Tugas tidak ditemukan.'); }
            if (!$mgmt && (int)$t['assigner_id'] !== $uid) { $fail('Hanya pembuat tugas atau manager yang dapat mengubah detail tugas.'); }
            $pdo->prepare('UPDATE tasks SET title=?, description=?, assignee_id=?, related_order_id=?, priority=?, due_date=?, recur=?, recur_until=?, reminded_at=NULL WHERE id=?')->execute([$title, $desc ?: null, $ass ?: null, $relOrder, $pri, $due, $recur, $until, $tid]);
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
            $spawned = null;
            if ($to === 'completed') { $spawned = oas_task_spawn_next($pdo, $t); }
            $ok('Status tugas: ' . status_label($to) . '.' . ($spawned ? ' Tugas berulang berikutnya sudah dijadwalkan.' : ''));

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
            $cat = (string)($_POST['category'] ?? 'Umum');
            $chain = array_values(array_filter(array_map('intval', (array)($_POST['approver_ids'] ?? []))));
            if ($title === '' || mb_strlen($title) > 200) { $fail('Judul dokumen wajib diisi (maks. 200 karakter).'); }
            if (!in_array($cat, OAS_DOC_CATEGORIES, true)) { $cat = 'Umum'; }
            if (in_array($uid, $chain, true)) { $fail('Anda tidak dapat menyetujui dokumen Anda sendiri.'); }
            $tags = oas_parse_tags((string)($_POST['tags'] ?? ''));
            $retention = oas_parse_retention((string)($_POST['retention_until'] ?? ''));
            $f = oas_doc_store($_FILES['document'] ?? []);
            $pdo->beginTransaction();
            try {
                $pdo->prepare('INSERT INTO documents(owner_id,title,category,file_path,file_name,mime_type,file_size,status,retention_until) VALUES(?,?,?,?,?,?,?,?,?)')
                    ->execute([$uid, $title, $cat, $f['path'], $f['name'], $f['mime'], $f['size'], $chain ? 'under_review' : 'draft', $retention]);
                $did = (int)$pdo->lastInsertId();
                oas_doc_set_tags($pdo, $did, $tags);
                $steps = $chain ? oas_approval_chain_create($pdo, $did, $chain, $uid) : 0;
                audit($pdo, $uid, 'CREATE', 'documents', $did, null, ['title' => $title, 'category' => $cat, 'approvers' => $chain]);
                $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } if ($p = oas_doc_file(['file_path' => $f['path']])) { @unlink($p); } throw $e; }
            $ok($steps ? "Dokumen diunggah dan diajukan ($steps tingkat persetujuan)." : 'Dokumen disimpan sebagai draf.');

        case 'doc_resubmit':
            $did = (int)($_POST['document_id'] ?? 0);
            $chain = array_values(array_filter(array_map('intval', (array)($_POST['approver_ids'] ?? []))));
            $st = $pdo->prepare('SELECT * FROM documents WHERE id = ? AND owner_id = ?'); $st->execute([$did, $uid]); $d = $st->fetch();
            if (!$d || $d['status'] !== 'draft') { $fail('Hanya dokumen draf milik Anda yang dapat diajukan.'); }
            if (!$chain) { $fail('Pilih minimal satu approver (manager/admin).'); }
            $newFile = null;
            if (($_FILES['document']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) { $newFile = oas_doc_store($_FILES['document']); }
            $pdo->beginTransaction();
            try {
                if ($newFile) { oas_doc_new_version($pdo, $d, $newFile, $uid, trim((string)($_POST['note'] ?? '')), 'under_review'); }
                else { $pdo->prepare("UPDATE documents SET status='under_review' WHERE id=?")->execute([$did]); }
                $steps = oas_approval_chain_create($pdo, $did, $chain, $uid);
                audit($pdo, $uid, 'RESUBMIT', 'documents', $did, ['status' => $d['status']], ['status' => 'under_review', 'new_file' => (bool)$newFile, 'approvers' => $chain]);
                $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } if ($newFile && ($p = oas_doc_file(['file_path' => $newFile['path']]))) { @unlink($p); } throw $e; }
            $ok("Dokumen diajukan ulang ($steps tingkat persetujuan).");

        case 'doc_new_version':
            $did = (int)($_POST['document_id'] ?? 0);
            $st = $pdo->prepare('SELECT * FROM documents WHERE id = ? AND owner_id = ?'); $st->execute([$did, $uid]); $d = $st->fetch();
            if (!$d || !in_array($d['status'], ['draft', 'approved'], true)) { $fail('Versi baru hanya dapat diunggah untuk dokumen draf atau yang sudah disetujui milik Anda.'); }
            $f = oas_doc_store($_FILES['document'] ?? []);
            $pdo->beginTransaction();
            try {
                $v = oas_doc_new_version($pdo, $d, $f, $uid, trim((string)($_POST['note'] ?? '')), 'draft');
                audit($pdo, $uid, 'NEW_VERSION', 'documents', $did, ['version' => (int)$d['version_no'], 'status' => $d['status']], ['version' => $v, 'status' => 'draft']);
                $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } if ($p = oas_doc_file(['file_path' => $f['path']])) { @unlink($p); } throw $e; }
            $ok("Versi $v diunggah. Dokumen kembali ke draf; ajukan ulang bila perlu persetujuan.");

        case 'doc_meta':
            $did = (int)($_POST['document_id'] ?? 0);
            $title = trim((string)($_POST['title'] ?? '')); $cat = (string)($_POST['category'] ?? 'Umum');
            $st = $pdo->prepare('SELECT * FROM documents WHERE id = ?'); $st->execute([$did]); $d = $st->fetch();
            if (!$d || ((int)$d['owner_id'] !== $uid && !$mgmt)) { $fail('Dokumen tidak ditemukan atau bukan milik Anda.'); }
            if ($title === '' || mb_strlen($title) > 200 || !in_array($cat, OAS_DOC_CATEGORIES, true)) { $fail('Judul/kategori tidak valid.'); }
            $tags = oas_parse_tags((string)($_POST['tags'] ?? ''));
            $retRaw = trim((string)($_POST['retention_until'] ?? ''));
            $retention = $retRaw === (string)$d['retention_until'] ? $d['retention_until'] : oas_parse_retention($retRaw);
            $pdo->prepare('UPDATE documents SET retention_notified=IF(retention_until <=> ?, retention_notified, 0), title=?, category=?, retention_until=? WHERE id=?')->execute([$retention, $title, $cat, $retention, $did]);
            oas_doc_set_tags($pdo, $did, $tags);
            audit($pdo, $uid, 'UPDATE', 'documents', $did, ['title' => $d['title'], 'category' => $d['category'], 'retention' => $d['retention_until']], ['title' => $title, 'category' => $cat, 'tags' => $tags, 'retention' => $retention]);
            $ok('Informasi dokumen diperbarui.');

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
            $msg = oas_approval_decide($pdo, (int)($_POST['approval_id'] ?? 0), $u, (string)($_POST['status'] ?? ''), trim((string)($_POST['comments'] ?? '')));
            $ok($msg);

        case 'delegation_create':
            if (!$mgmt) { $fail('Hanya manager/admin yang dapat mendelegasikan persetujuan.'); }
            $moved = oas_delegation_create($pdo, $u, (int)($_POST['delegate_id'] ?? 0), (string)($_POST['start_date'] ?? ''), (string)($_POST['end_date'] ?? ''), trim((string)($_POST['note'] ?? '')));
            $ok('Delegasi disimpan' . ($moved ? "; $moved persetujuan yang menunggu dialihkan." : '.'));

        case 'delegation_delete':
            $del = $pdo->prepare('DELETE FROM approval_delegations WHERE id = ? AND user_id = ?'); $del->execute([(int)($_POST['id'] ?? 0), $uid]);
            if (!$del->rowCount()) { $fail('Delegasi tidak ditemukan.'); }
            audit($pdo, $uid, 'DELEGATE_REMOVE', 'approval_delegations', (int)$_POST['id'], null, null);
            $ok('Delegasi dihapus. Persetujuan yang sudah dialihkan tetap pada penggantinya.');

        /* ---------- KALENDER ---------- */
        case 'event_save':
            $eid = (int)($_POST['event_id'] ?? 0);
            $title = trim((string)($_POST['title'] ?? '')); $kind = (string)($_POST['kind'] ?? 'meeting');
            $date = (string)($_POST['date'] ?? ''); $date2 = (string)($_POST['date_end'] ?? '') ?: $date;
            $allDay = !empty($_POST['all_day']);
            $t1 = (string)($_POST['start_time'] ?? '09:00'); $t2 = (string)($_POST['end_time'] ?? '10:00');
            $vis = ($_POST['visibility'] ?? 'team') === 'private' ? 'private' : 'team';
            $rm = (int)($_POST['remind_minutes'] ?? 0); if (!isset(OAS_REMIND_CHOICES[$rm])) { $rm = 0; }
            $att = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['attendees'] ?? [])))));
            if ($title === '' || mb_strlen($title) > 200) { $fail('Judul acara wajib diisi (maks. 200 karakter).'); }
            if (!isset(OAS_EVENT_KINDS[$kind])) { $kind = 'other'; }
            if (!preg_match('~^\d{4}-\d{2}-\d{2}$~', $date) || !preg_match('~^\d{4}-\d{2}-\d{2}$~', $date2) || !strtotime($date) || !strtotime($date2)) { $fail('Tanggal tidak valid.'); }
            if ($allDay) { $t1 = '00:00'; $t2 = '23:59'; }
            if (!preg_match('~^([01]\d|2[0-3]):[0-5]\d$~', $t1) || !preg_match('~^([01]\d|2[0-3]):[0-5]\d$~', $t2)) { $fail('Jam tidak valid.'); }
            $start = "$date $t1:00"; $end = "$date2 $t2:00";
            if (strtotime($end) < strtotime($start)) { $fail('Waktu selesai tidak boleh sebelum waktu mulai.'); }
            if (strtotime($end) - strtotime($start) > 31 * 86400) { $fail('Acara maksimal 31 hari.'); }
            $staffIds = array_map('intval', array_column(oas_staff_users($pdo), 'id'));
            $att = array_values(array_filter($att, fn($i) => in_array($i, $staffIds, true) && $i !== $uid));
            $loc = trim((string)($_POST['location'] ?? '')); $desc = trim((string)($_POST['description'] ?? ''));
            if (mb_strlen($loc) > 200) { $fail('Lokasi terlalu panjang.'); }
            if ($eid) {
                $st = $pdo->prepare('SELECT * FROM calendar_events WHERE id = ?'); $st->execute([$eid]); $ev = $st->fetch();
                if (!$ev || ((int)$ev['creator_id'] !== $uid && !$mgmt)) { $fail('Acara tidak ditemukan atau bukan milik Anda.'); }
                $pdo->prepare('UPDATE calendar_events SET title=?, description=?, location=?, kind=?, start_at=?, end_at=?, all_day=?, visibility=?, remind_minutes=?, reminded_at=NULL WHERE id=?')
                    ->execute([$title, $desc ?: null, $loc ?: null, $kind, $start, $end, $allDay ? 1 : 0, $vis, $rm ?: null, $eid]);
                $old = $pdo->prepare('SELECT user_id FROM calendar_attendees WHERE event_id = ?'); $old->execute([$eid]); $oldIds = array_map('intval', $old->fetchAll(PDO::FETCH_COLUMN));
                $pdo->prepare('DELETE FROM calendar_attendees WHERE event_id = ?' . ($att ? ' AND user_id NOT IN (' . implode(',', $att) . ')' : ''))->execute([$eid]);
                $new = array_diff($att, $oldIds);
                audit($pdo, $uid, 'UPDATE', 'calendar_events', $eid, ['start' => $ev['start_at']], ['start' => $start, 'title' => $title]);
            } else {
                $pdo->prepare('INSERT INTO calendar_events(creator_id,title,description,location,kind,start_at,end_at,all_day,visibility,remind_minutes) VALUES(?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$uid, $title, $desc ?: null, $loc ?: null, $kind, $start, $end, $allDay ? 1 : 0, $vis, $rm ?: null]);
                $eid = (int)$pdo->lastInsertId(); $new = $att;
                audit($pdo, $uid, 'CREATE', 'calendar_events', $eid, null, ['title' => $title, 'start' => $start]);
            }
            foreach ($att as $a) { $pdo->prepare('INSERT IGNORE INTO calendar_attendees(event_id,user_id) VALUES(?,?)')->execute([$eid, $a]); }
            foreach ($new as $a) { notify($pdo, (int)$a, 'event', 'Undangan: ' . $title, "{$u['name']} mengundang Anda pada " . date('d M Y H:i', strtotime($start)) . ($loc ? " di $loc" : '') . '.', 'event', $eid); }
            $ok('Acara disimpan.');

        case 'event_delete':
            $eid = (int)($_POST['event_id'] ?? 0);
            $st = $pdo->prepare('SELECT * FROM calendar_events WHERE id = ?'); $st->execute([$eid]); $ev = $st->fetch();
            if (!$ev || ((int)$ev['creator_id'] !== $uid && !$mgmt)) { $fail('Acara tidak ditemukan atau bukan milik Anda.'); }
            $at = $pdo->prepare('SELECT user_id FROM calendar_attendees WHERE event_id = ?'); $at->execute([$eid]);
            foreach ($at->fetchAll(PDO::FETCH_COLUMN) as $a) { if ((int)$a !== $uid) { notify($pdo, (int)$a, 'event', 'Acara dibatalkan', "\"{$ev['title']}\" pada " . date('d M Y H:i', strtotime($ev['start_at'])) . ' dibatalkan.', null, null); } }
            $pdo->prepare('DELETE FROM calendar_events WHERE id = ?')->execute([$eid]);
            audit($pdo, $uid, 'DELETE', 'calendar_events', $eid, ['title' => $ev['title']], null);
            $ok('Acara dihapus.');

        case 'event_rsvp':
            $eid = (int)($_POST['event_id'] ?? 0); $resp = (string)($_POST['response'] ?? '');
            if (!in_array($resp, ['yes', 'no'], true)) { $fail('Respons tidak valid.'); }
            $up = $pdo->prepare('UPDATE calendar_attendees SET response = ? WHERE event_id = ? AND user_id = ?'); $up->execute([$resp, $eid, $uid]);
            $chk = $pdo->prepare('SELECT 1 FROM calendar_attendees WHERE event_id = ? AND user_id = ?'); $chk->execute([$eid, $uid]);
            if (!$chk->fetchColumn()) { $fail('Anda bukan peserta acara ini.'); }
            $ev = $pdo->prepare('SELECT creator_id, title FROM calendar_events WHERE id = ?'); $ev->execute([$eid]); $ev = $ev->fetch();
            if ($ev && (int)$ev['creator_id'] !== $uid) { notify($pdo, (int)$ev['creator_id'], 'event', $resp === 'yes' ? 'Peserta akan hadir' : 'Peserta tidak hadir', "{$u['name']} " . ($resp === 'yes' ? 'akan hadir di' : 'tidak dapat hadir di') . " \"{$ev['title']}\".", 'event', $eid); }
            $ok($resp === 'yes' ? 'Anda menyatakan hadir.' : 'Anda menyatakan tidak hadir.');

        /* ---------- PESAN INTERNAL ---------- */
        case 'msg_send':
            $cid = (int)($_POST['conversation_id'] ?? 0);
            $body = trim((string)($_POST['body'] ?? ''));
            if ($body === '' || mb_strlen($body) > 4000) { $fail('Pesan wajib diisi (maks. 4000 karakter).'); }
            $staffIds = array_map('intval', array_column(oas_staff_users($pdo), 'id'));
            $subject = trim((string)($_POST['subject'] ?? ''));
            if ($cid) {
                $chk = $pdo->prepare('SELECT 1 FROM conversation_participants WHERE conversation_id = ? AND user_id = ?'); $chk->execute([$cid, $uid]);
                if (!$chk->fetchColumn()) { $fail('Percakapan tidak ditemukan.'); }
            } else {
                $to = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['recipients'] ?? [])))));
                $to = array_values(array_filter($to, fn($i) => $i !== $uid));
                if (!$to) { $fail('Pilih minimal satu penerima.'); }
                if (count($to) > 20 || array_diff($to, $staffIds)) { $fail('Penerima tidak valid (maks. 20 pegawai).'); }
                if (mb_strlen($subject) > 200) { $fail('Subjek terlalu panjang.'); }
                if (count($to) === 1 && $subject === '') {   // pakai ulang percakapan langsung yang sudah ada
                    $ex = $pdo->prepare('SELECT c.id FROM conversations c JOIN conversation_participants p ON p.conversation_id = c.id WHERE c.subject IS NULL GROUP BY c.id HAVING COUNT(*) = 2 AND SUM(p.user_id IN (?, ?)) = 2 LIMIT 1');
                    $ex->execute([$uid, $to[0]]); $cid = (int)$ex->fetchColumn();
                }
                if (!$cid) {
                    $pdo->prepare('INSERT INTO conversations(subject) VALUES(?)')->execute([$subject ?: null]);
                    $cid = (int)$pdo->lastInsertId();
                    foreach (array_merge([$uid], $to) as $pid) { $pdo->prepare('INSERT INTO conversation_participants(conversation_id,user_id) VALUES(?,?)')->execute([$cid, $pid]); }
                }
            }
            $pdo->prepare('INSERT INTO messages(conversation_id,sender_id,body) VALUES(?,?,?)')->execute([$cid, $uid, $body]);
            $mid = (int)$pdo->lastInsertId();
            $pdo->prepare('UPDATE conversation_participants SET last_read_id = ? WHERE conversation_id = ? AND user_id = ?')->execute([$mid, $cid, $uid]);
            $pdo->prepare('UPDATE conversations SET updated_at = NOW() WHERE id = ?')->execute([$cid]);
            $sub = $pdo->prepare('SELECT subject FROM conversations WHERE id = ?'); $sub->execute([$cid]); $subj = (string)$sub->fetchColumn();
            $rcp = $pdo->prepare('SELECT user_id FROM conversation_participants WHERE conversation_id = ? AND user_id <> ?'); $rcp->execute([$cid, $uid]);
            foreach ($rcp->fetchAll(PDO::FETCH_COLUMN) as $r) {
                // satu notifikasi belum-dibaca per percakapan agar tidak membanjiri
                $dup = $pdo->prepare("SELECT 1 FROM notifications WHERE user_id = ? AND type = 'message' AND related_id = ? AND is_read = 0 LIMIT 1"); $dup->execute([$r, $cid]);
                if (!$dup->fetchColumn()) { notify($pdo, (int)$r, 'message', 'Pesan baru dari ' . $u['name'], mb_strimwidth(($subj ? "[$subj] " : '') . $body, 0, 120, '…'), 'conversation', $cid); }
            }
            $back = 'office.php?tab=messages&c=' . $cid;
            $ok('Pesan terkirim.');

        /* ---------- ABSENSI & CUTI ---------- */
        case 'att_in':
            oas_clock_in($pdo, $u, (string)($_POST['note'] ?? ''));
            $ok('Absen masuk tercatat pukul ' . date('H:i') . '.');

        case 'att_out':
            oas_clock_out($pdo, $u);
            $ok('Absen pulang tercatat pukul ' . date('H:i') . '.');

        case 'leave_request':
            oas_leave_request($pdo, $u, (string)($_POST['kind'] ?? ''), (string)($_POST['start_date'] ?? ''), (string)($_POST['end_date'] ?? ''), (string)($_POST['reason'] ?? ''));
            $ok('Pengajuan dikirim ke manager/admin.');

        case 'leave_decide':
            $ok(oas_leave_decide($pdo, (int)($_POST['id'] ?? 0), $u, (string)($_POST['status'] ?? ''), (string)($_POST['note'] ?? '')));

        case 'leave_cancel':
            oas_leave_cancel($pdo, (int)($_POST['id'] ?? 0), $u);
            $ok('Pengajuan dibatalkan.');

        /* ---------- PENGUMUMAN ---------- */
        case 'ann_save':
            if (!$mgmt) { $fail('Hanya manager/admin yang dapat membuat pengumuman.'); }
            $aid = (int)($_POST['announcement_id'] ?? 0);
            $title = trim((string)($_POST['title'] ?? '')); $body = trim((string)($_POST['body'] ?? ''));
            $pin = !empty($_POST['pinned']) ? 1 : 0;
            $expRaw = trim((string)($_POST['expires_at'] ?? ''));
            $exp = $expRaw !== '' && strtotime($expRaw) ? date('Y-m-d 23:59:59', strtotime($expRaw)) : null;
            if ($title === '' || mb_strlen($title) > 200 || $body === '' || mb_strlen($body) > 5000) { $fail('Judul (maks. 200) dan isi (maks. 5000 karakter) wajib diisi.'); }
            if ($exp && strtotime($exp) < time()) { $fail('Tanggal kedaluwarsa sudah lewat.'); }
            if ($aid) {
                $st = $pdo->prepare('SELECT * FROM announcements WHERE id = ?'); $st->execute([$aid]); $an = $st->fetch();
                if (!$an || ((int)$an['author_id'] !== $uid && !has_any(['admin']))) { $fail('Pengumuman tidak ditemukan atau bukan milik Anda.'); }
                $pdo->prepare('UPDATE announcements SET title=?, body=?, pinned=?, expires_at=? WHERE id=?')->execute([$title, $body, $pin, $exp, $aid]);
                audit($pdo, $uid, 'UPDATE', 'announcements', $aid, ['title' => $an['title']], ['title' => $title]);
                $ok('Pengumuman diperbarui.');
            }
            $pdo->prepare('INSERT INTO announcements(author_id,title,body,pinned,expires_at) VALUES(?,?,?,?,?)')->execute([$uid, $title, $body, $pin, $exp]);
            $aid = (int)$pdo->lastInsertId();
            $n = 0;
            foreach (oas_staff_users($pdo) as $emp) { if ((int)$emp['id'] !== $uid) { notify($pdo, (int)$emp['id'], 'announcement', 'Pengumuman: ' . $title, mb_strimwidth($body, 0, 120, '…'), 'announcement', $aid); $n++; } }
            audit($pdo, $uid, 'CREATE', 'announcements', $aid, null, ['title' => $title, 'notified' => $n]);
            $ok("Pengumuman dipublikasikan ke $n pegawai.");

        case 'ann_delete':
            $aid = (int)($_POST['announcement_id'] ?? 0);
            $st = $pdo->prepare('SELECT * FROM announcements WHERE id = ?'); $st->execute([$aid]); $an = $st->fetch();
            if (!$an || ((int)$an['author_id'] !== $uid && !has_any(['admin']))) { $fail('Pengumuman tidak ditemukan atau bukan milik Anda.'); }
            $pdo->prepare('DELETE FROM announcements WHERE id = ?')->execute([$aid]);
            audit($pdo, $uid, 'DELETE', 'announcements', $aid, ['title' => $an['title']], null);
            $ok('Pengumuman dihapus.');
    }
} catch (RuntimeException $e) {
    $fail($e->getMessage());
}
$fail('Aksi tidak dikenal.');
