<?php
/**
 * OAS v2.6 — fungsi tambahan: persetujuan bertingkat + delegasi + eskalasi, tugas berulang,
 * kalender, pesan internal, pengumuman, dan jejak audit.
 * Dimuat oleh office.php, oas_cron.php (butuh oas_functions.php + functions.php lebih dulu).
 */

const OAS_DOC_CATEGORIES = ['Umum', 'Keuangan', 'Operasional', 'Pemasaran', 'SDM', 'Pemasok', 'Hukum'];
const OAS_EVENT_KINDS = ['meeting' => 'Rapat', 'reminder' => 'Pengingat', 'deadline' => 'Tenggat', 'other' => 'Lainnya'];
const OAS_RECUR = ['none' => 'Tidak berulang', 'daily' => 'Harian', 'weekly' => 'Mingguan', 'monthly' => 'Bulanan'];
const OAS_APPROVAL_SLA_HOURS = 48;          // batas waktu keputusan per langkah
const OAS_APPROVAL_ESCALATE_AFTER = 24;     // jam setelah batas → eskalasi ke admin
const OAS_APPROVAL_MAX_STEPS = 4;
const OAS_REMIND_CHOICES = [0 => 'Tanpa pengingat', 15 => '15 menit sebelumnya', 60 => '1 jam sebelumnya', 1440 => '1 hari sebelumnya'];

/** Pegawai yang dapat memakai OAS (staff/manager/admin). */
function oas_staff_users(PDO $pdo): array
{
    return array_values(array_filter(employee_users($pdo), fn($e) => (bool)preg_match('~staff|manager|admin~', $e['roles'])));
}

/* ================================================================== */
/* PERSETUJUAN BERTINGKAT                                              */
/* ================================================================== */

/** Delegasi aktif hari ini untuk approver; null bila tidak ada / tidak valid / delegasi = pemilik dokumen. */
function oas_active_delegate(PDO $pdo, int $userId, int $ownerId): ?int
{
    $s = $pdo->prepare('SELECT delegate_id FROM approval_delegations WHERE user_id = ? AND CURDATE() BETWEEN start_date AND end_date ORDER BY id DESC LIMIT 1');
    $s->execute([$userId]);
    $d = (int)$s->fetchColumn();
    if (!$d || $d === $ownerId || $d === $userId) { return null; }
    return in_array($d, array_map('intval', array_column(oas_approvers($pdo), 'id')), true) ? $d : null;
}

/** Aktifkan satu langkah persetujuan (waiting → pending), terapkan delegasi, set tenggat, beri tahu. */
function oas_approval_activate(PDO $pdo, int $approvalId): void
{
    $s = $pdo->prepare('SELECT a.*, d.title, d.owner_id, o.name owner_name FROM approvals a JOIN documents d ON d.id = a.document_id JOIN users o ON o.id = d.owner_id WHERE a.id = ?');
    $s->execute([$approvalId]);
    $a = $s->fetch();
    if (!$a) { return; }
    $to = (int)$a['approver_id']; $from = null;
    $del = oas_active_delegate($pdo, $to, (int)$a['owner_id']);
    if ($del) { $from = $to; $to = $del; }
    $pdo->prepare("UPDATE approvals SET status='pending', approver_id=?, delegated_from=?, due_at=DATE_ADD(NOW(), INTERVAL " . OAS_APPROVAL_SLA_HOURS . " HOUR), reminded_at=NULL, escalated_at=NULL WHERE id=?")
        ->execute([$to, $from, $approvalId]);
    $st = $pdo->prepare('SELECT MAX(id) FROM approvals WHERE document_id = ? AND step = 1 AND id <= ?');
    $st->execute([$a['document_id'], $approvalId]);
    $cnt = $pdo->prepare('SELECT COUNT(*) FROM approvals WHERE document_id = ? AND id >= ?');
    $cnt->execute([$a['document_id'], (int)$st->fetchColumn()]);
    $total = max((int)$cnt->fetchColumn(), (int)$a['step']);
    $who = $from ? $pdo->query('SELECT name FROM users WHERE id = ' . (int)$from)->fetchColumn() : null;
    notify($pdo, $to, 'approval', 'Dokumen menunggu persetujuan',
        "{$a['owner_name']} mengajukan \"{$a['title']}\"" . ($total > 1 ? " (langkah {$a['step']} dari $total)" : '') . ($who ? ". Dialihkan dari $who (delegasi)" : '') . '.', 'approval', (int)$a['document_id']);
}

/** Buat rantai persetujuan berurutan untuk dokumen (panggil di dalam transaksi). */
function oas_approval_chain_create(PDO $pdo, int $docId, array $approverIds, int $ownerId): int
{
    $valid = array_map('intval', array_column(oas_approvers($pdo), 'id'));
    $ids = [];
    foreach ($approverIds as $a) {
        $a = (int)$a;
        if ($a <= 0) { continue; }
        if ($a === $ownerId) { throw new RuntimeException('Anda tidak dapat menyetujui dokumen Anda sendiri.'); }
        if (!in_array($a, $valid, true)) { throw new RuntimeException('Approver harus manager atau admin.'); }
        if (!in_array($a, $ids, true)) { $ids[] = $a; }
    }
    if (!$ids) { throw new RuntimeException('Pilih minimal satu approver.'); }
    if (count($ids) > OAS_APPROVAL_MAX_STEPS) { throw new RuntimeException('Maksimal ' . OAS_APPROVAL_MAX_STEPS . ' tingkat persetujuan.'); }
    $ins = $pdo->prepare("INSERT INTO approvals(document_id,approver_id,status,step) VALUES(?,?,'waiting',?)");
    $first = 0;
    foreach ($ids as $i => $a) { $ins->execute([$docId, $a, $i + 1]); if ($i === 0) { $first = (int)$pdo->lastInsertId(); } }
    oas_approval_activate($pdo, $first);
    return count($ids);
}

/** Keputusan atas satu langkah. Mengembalikan pesan hasil. */
function oas_approval_decide(PDO $pdo, int $aid, array $user, string $to, string $comment): string
{
    $uid = (int)$user['id'];
    if (!in_array($to, ['approved', 'rejected'], true)) { throw new RuntimeException('Keputusan tidak valid.'); }
    $s = $pdo->prepare("SELECT a.*, d.title, d.owner_id FROM approvals a JOIN documents d ON d.id = a.document_id WHERE a.id = ? AND a.status = 'pending'");
    $s->execute([$aid]);
    $a = $s->fetch();
    $isAdmin = has_any(['admin']);
    $escalatedTakeover = $a && (int)$a['approver_id'] !== $uid && $isAdmin && $a['escalated_at'] !== null;
    if (!$a || ((int)$a['approver_id'] !== $uid && !$escalatedTakeover)) { throw new RuntimeException('Persetujuan tidak valid atau sudah diproses.'); }
    if ((int)$a['owner_id'] === $uid) { throw new RuntimeException('Anda tidak dapat memutuskan dokumen Anda sendiri.'); }
    if ($to === 'rejected' && $comment === '') { throw new RuntimeException('Alasan penolakan wajib diisi agar pemilik dokumen dapat memperbaiki.'); }
    $note = ($escalatedTakeover ? '[Diputuskan admin atas eskalasi] ' : '') . $comment;
    $next = null; $step = (int)$a['step'];
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE approvals SET status=?, comments=?, decided_at=NOW(), approver_id=?, delegated_from=COALESCE(delegated_from, ?) WHERE id=?')
            ->execute([$to, trim($note) ?: null, $uid, $escalatedTakeover ? (int)$a['approver_id'] : null, $aid]);
        if ($to === 'rejected') {
            $pdo->prepare("UPDATE approvals SET status='cancelled' WHERE document_id=? AND status='waiting'")->execute([$a['document_id']]);
            $pdo->prepare("UPDATE documents SET status='draft' WHERE id=?")->execute([$a['document_id']]);
        } else {
            $n = $pdo->prepare("SELECT id FROM approvals WHERE document_id=? AND status='waiting' ORDER BY step, id LIMIT 1");
            $n->execute([$a['document_id']]);
            $next = (int)$n->fetchColumn() ?: null;
            if ($next) { oas_approval_activate($pdo, $next); }
            else { $pdo->prepare("UPDATE documents SET status='approved' WHERE id=?")->execute([$a['document_id']]); }
        }
        audit($pdo, $uid, 'APPROVAL_' . strtoupper($to), 'documents', (int)$a['document_id'], ['status' => 'under_review', 'step' => $step], ['status' => $to, 'comment' => $comment, 'takeover' => $escalatedTakeover]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $e; }
    $c = $comment ? " Catatan: {$comment}" : '';
    if ($to === 'rejected') {
        notify($pdo, (int)$a['owner_id'], 'approval', 'Dokumen perlu revisi', "\"{$a['title']}\" ditolak oleh {$user['name']}.$c", 'document', (int)$a['document_id']);
        return 'Dokumen ditolak dan dikembalikan ke pemilik.';
    }
    if ($next) {
        notify($pdo, (int)$a['owner_id'], 'approval', 'Persetujuan langkah ' . $step . ' selesai', "\"{$a['title']}\" disetujui {$user['name']}; diteruskan ke approver berikutnya.$c", 'document', (int)$a['document_id']);
        return "Langkah $step disetujui dan diteruskan ke approver berikutnya.";
    }
    notify($pdo, (int)$a['owner_id'], 'approval', 'Dokumen disetujui', "\"{$a['title']}\" disetujui oleh {$user['name']}.$c", 'document', (int)$a['document_id']);
    return 'Dokumen disetujui.';
}

/** Buat delegasi; alihkan persetujuan yang sedang menunggu bila periodenya mencakup hari ini. */
function oas_delegation_create(PDO $pdo, array $user, int $delegateId, string $start, string $end, string $note): int
{
    $uid = (int)$user['id'];
    $ts = strtotime($start); $te = strtotime($end);
    if (!$ts || !$te || $te < $ts) { throw new RuntimeException('Rentang tanggal delegasi tidak valid.'); }
    if ($te - $ts > 90 * 86400) { throw new RuntimeException('Delegasi maksimal 90 hari.'); }
    if ($delegateId === $uid || !in_array($delegateId, array_map('intval', array_column(oas_approvers($pdo), 'id')), true)) { throw new RuntimeException('Pengganti harus manager/admin lain.'); }
    $pdo->prepare('INSERT INTO approval_delegations(user_id,delegate_id,start_date,end_date,note) VALUES(?,?,?,?,?)')
        ->execute([$uid, $delegateId, date('Y-m-d', $ts), date('Y-m-d', $te), mb_substr($note, 0, 200) ?: null]);
    $moved = 0;
    if (date('Y-m-d') >= date('Y-m-d', $ts) && date('Y-m-d') <= date('Y-m-d', $te)) {
        $q = $pdo->prepare("SELECT a.id, a.document_id, d.title FROM approvals a JOIN documents d ON d.id = a.document_id WHERE a.approver_id = ? AND a.status = 'pending' AND d.owner_id <> ?");
        $q->execute([$uid, $delegateId]);
        foreach ($q->fetchAll() as $r) {
            $pdo->prepare('UPDATE approvals SET approver_id=?, delegated_from=? WHERE id=?')->execute([$delegateId, $uid, $r['id']]);
            notify($pdo, $delegateId, 'approval', 'Persetujuan dialihkan kepada Anda', "{$user['name']} mendelegasikan \"{$r['title']}\" kepada Anda.", 'approval', (int)$r['document_id']);
            $moved++;
        }
    }
    notify($pdo, $delegateId, 'approval', 'Anda ditunjuk sebagai pengganti approver', "{$user['name']} mendelegasikan persetujuan kepada Anda pada " . date('d M', $ts) . '–' . date('d M Y', $te) . '.', 'approval', null);
    audit($pdo, $uid, 'DELEGATE', 'approval_delegations', (int)$pdo->lastInsertId(), null, ['delegate' => $delegateId, 'start' => $start, 'end' => $end, 'moved' => $moved]);
    return $moved;
}

/** Jumlah persetujuan menunggu untuk pengguna (admin juga melihat yang tereskalasi). */
function oas_pending_approval_count(PDO $pdo, int $uid): int
{
    $esc = has_any(['admin']) ? ' OR a.escalated_at IS NOT NULL' : '';
    $s = $pdo->prepare("SELECT COUNT(*) FROM approvals a JOIN documents d ON d.id = a.document_id WHERE a.status = 'pending' AND d.owner_id <> ? AND (a.approver_id = ?$esc)");
    $s->execute([$uid, $uid]);
    return (int)$s->fetchColumn();
}

/* ================================================================== */
/* VERSI DOKUMEN                                                       */
/* ================================================================== */

/** Simpan versi saat ini ke riwayat lalu ganti dengan berkas baru. Panggil di dalam transaksi. */
function oas_doc_new_version(PDO $pdo, array $doc, array $file, int $userId, string $note, ?string $newStatus = null): int
{
    $pdo->prepare('INSERT INTO document_versions(document_id,version_no,file_path,file_name,mime_type,file_size,uploaded_by,note) VALUES(?,?,?,?,?,?,?,?)')
        ->execute([$doc['id'], $doc['version_no'], $doc['file_path'], $doc['file_name'], $doc['mime_type'], $doc['file_size'], $doc['owner_id'], null]);
    $v = (int)$doc['version_no'] + 1;
    $pdo->prepare('UPDATE documents SET file_path=?, file_name=?, mime_type=?, file_size=?, version_no=?, status=COALESCE(?, status) WHERE id=?')
        ->execute([$file['path'], $file['name'], $file['mime'], $file['size'], $v, $newStatus, $doc['id']]);
    if ($note !== '') { $pdo->prepare('UPDATE document_versions SET note=? WHERE document_id=? AND version_no=?')->execute([mb_substr($note, 0, 300), $doc['id'], $doc['version_no']]); }
    return $v;
}

/** Cari berkas versi tertentu. Mengembalikan baris bergaya documents (file_path, file_name, mime_type) atau null. */
function oas_doc_version_row(PDO $pdo, array $doc, int $v): ?array
{
    if ($v === (int)$doc['version_no']) { return $doc; }
    $s = $pdo->prepare('SELECT * FROM document_versions WHERE document_id = ? AND version_no = ?');
    $s->execute([$doc['id'], $v]);
    $r = $s->fetch();
    return $r ? array_merge($doc, ['file_path' => $r['file_path'], 'file_name' => $r['file_name'], 'mime_type' => $r['mime_type'], 'file_size' => $r['file_size']]) : null;
}

/* ================================================================== */
/* TUGAS BERULANG                                                      */
/* ================================================================== */

function oas_next_due(string $due, string $recur): string
{
    $d = new DateTime($due);
    if ($recur === 'daily') { $d->modify('+1 day'); }
    elseif ($recur === 'weekly') { $d->modify('+7 days'); }
    elseif ($recur === 'monthly') {
        $day = (int)$d->format('j'); $h = (int)$d->format('G'); $i = (int)$d->format('i');
        $d->modify('first day of next month');
        $d->setDate((int)$d->format('Y'), (int)$d->format('n'), min($day, (int)$d->format('t')));
        $d->setTime($h, $i);
    }
    return $d->format('Y-m-d H:i:s');
}

/** Saat tugas berulang selesai, buat kemunculan berikutnya (sekali). Mengembalikan id tugas baru atau null. */
function oas_task_spawn_next(PDO $pdo, array $t): ?int
{
    if (($t['recur'] ?? 'none') === 'none' || empty($t['due_date'])) { return null; }
    $c = $pdo->prepare('SELECT 1 FROM tasks WHERE recur_parent_id = ? LIMIT 1');
    $c->execute([$t['id']]);
    if ($c->fetchColumn()) { return null; }
    $next = oas_next_due($t['due_date'], $t['recur']);
    for ($i = 0; $i < 400 && strtotime($next) < time(); $i++) { $next = oas_next_due($next, $t['recur']); }
    if (!empty($t['recur_until']) && substr($next, 0, 10) > $t['recur_until']) { return null; }
    $pdo->prepare("INSERT INTO tasks(assigner_id,assignee_id,title,description,priority,status,due_date,recur,recur_until,recur_parent_id) VALUES(?,?,?,?,?,'pending',?,?,?,?)")
        ->execute([$t['assigner_id'], $t['assignee_id'], $t['title'], $t['description'], $t['priority'], $next, $t['recur'], $t['recur_until'], $t['id']]);
    $id = (int)$pdo->lastInsertId();
    if ($t['assignee_id']) { notify($pdo, (int)$t['assignee_id'], 'task', 'Tugas berulang dijadwalkan', "\"{$t['title']}\" — tenggat berikutnya " . date('d M Y H:i', strtotime($next)) . '.', 'task', $id); }
    audit($pdo, null, 'RECUR_SPAWN', 'tasks', $id, null, ['from' => (int)$t['id'], 'due' => $next]);
    return $id;
}

/* ================================================================== */
/* KALENDER                                                            */
/* ================================================================== */

/** Item kalender (acara + tenggat tugas) untuk rentang [from, to] (Y-m-d), dikelompokkan per tanggal. */
function oas_calendar_items(PDO $pdo, int $uid, string $from, string $to): array
{
    $e = $pdo->prepare("SELECT e.*, u.name creator_name,
            (SELECT response FROM calendar_attendees WHERE event_id = e.id AND user_id = ?) my_resp
        FROM calendar_events e JOIN users u ON u.id = e.creator_id
        WHERE e.start_at <= ? AND e.end_at >= ?
          AND (e.visibility = 'team' OR e.creator_id = ? OR EXISTS (SELECT 1 FROM calendar_attendees x WHERE x.event_id = e.id AND x.user_id = ?))
        ORDER BY e.all_day DESC, e.start_at");
    $e->execute([$uid, $to . ' 23:59:59', $from . ' 00:00:00', $uid, $uid]);
    $by = [];
    foreach ($e->fetchAll() as $r) {
        $d = max($from, substr($r['start_at'], 0, 10)); $last = min($to, substr($r['end_at'], 0, 10));
        for ($n = 0; $d <= $last && $n < 62; $n++, $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            $by[$d][] = ['type' => 'event', 'id' => (int)$r['id'], 'title' => $r['title'], 'kind' => $r['kind'], 'start' => $r['start_at'], 'end' => $r['end_at'], 'all_day' => (bool)$r['all_day'], 'row' => $r];
        }
    }
    $t = $pdo->prepare("SELECT t.id, t.title, t.due_date, t.priority, t.status FROM tasks t WHERE t.due_date BETWEEN ? AND ? AND t.status IN ('pending','in_progress') AND (t.assignee_id = ? OR t.assigner_id = ?) ORDER BY t.due_date");
    $t->execute([$from . ' 00:00:00', $to . ' 23:59:59', $uid, $uid]);
    foreach ($t->fetchAll() as $r) {
        $by[substr($r['due_date'], 0, 10)][] = ['type' => 'task', 'id' => (int)$r['id'], 'title' => $r['title'], 'kind' => 'task', 'start' => $r['due_date'], 'end' => $r['due_date'], 'all_day' => false, 'row' => $r];
    }
    try {
        $l = $pdo->prepare("SELECT l.*, u.name uname FROM leave_requests l JOIN users u ON u.id = l.user_id WHERE l.status = 'approved' AND l.start_date <= ? AND l.end_date >= ?");
        $l->execute([$to, $from]);
        foreach ($l->fetchAll() as $r) {
            $d = max($from, $r['start_date']); $last = min($to, $r['end_date']);
            for ($n = 0; $d <= $last && $n < 62; $n++, $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
                if ((int)date('N', strtotime($d)) > 5) { continue; }
                $by[$d][] = ['type' => 'leave', 'id' => (int)$r['id'], 'title' => 'Cuti: ' . $r['uname'], 'kind' => 'leave', 'start' => $d . ' 00:00:00', 'end' => $d . ' 23:59:59', 'all_day' => true, 'row' => $r];
            }
        }
    } catch (Throwable $e) { /* tabel cuti belum dimigrasi */ }
    foreach ($by as &$list) { usort($list, fn($a, $b) => [(int)!$a['all_day'], $a['start']] <=> [(int)!$b['all_day'], $b['start']]); }
    return $by;
}

function oas_month_name(int $m): string
{
    static $n = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    return $n[$m];
}

/* ================================================================== */
/* PESAN INTERNAL & PENGUMUMAN                                         */
/* ================================================================== */

function oas_msg_unread_total(PDO $pdo, int $uid): int
{
    $s = $pdo->prepare('SELECT COUNT(*) FROM messages m JOIN conversation_participants p ON p.conversation_id = m.conversation_id AND p.user_id = ? WHERE m.sender_id <> ? AND m.id > COALESCE(p.last_read_id, 0)');
    $s->execute([$uid, $uid]);
    return (int)$s->fetchColumn();
}

function oas_ann_unread_total(PDO $pdo, int $uid): int
{
    $s = $pdo->prepare('SELECT COUNT(*) FROM announcements a WHERE (a.expires_at IS NULL OR a.expires_at > NOW()) AND a.author_id <> ? AND NOT EXISTS (SELECT 1 FROM announcement_reads r WHERE r.announcement_id = a.id AND r.user_id = ?)');
    $s->execute([$uid, $uid]);
    return (int)$s->fetchColumn();
}

/* ================================================================== */
/* JEJAK AUDIT                                                         */
/* ================================================================== */

function oas_audit_filters(array $g): array
{
    $d = fn($v) => preg_match('~^\d{4}-\d{2}-\d{2}$~', (string)$v) ? (string)$v : '';
    return ['u' => (int)($g['u'] ?? 0), 'a' => trim((string)($g['a'] ?? '')), 't' => trim((string)($g['t'] ?? '')),
        'from' => $d($g['from'] ?? ''), 'to' => $d($g['to'] ?? ''), 'q' => trim((string)($g['q'] ?? ''))];
}

function oas_audit_where(array $f): array
{
    $w = []; $p = [];
    if ($f['u']) { $w[] = 'a.user_id = ?'; $p[] = $f['u']; }
    if ($f['a'] !== '') { $w[] = 'a.action = ?'; $p[] = $f['a']; }
    if ($f['t'] !== '') { $w[] = 'a.table_name = ?'; $p[] = $f['t']; }
    if ($f['from'] !== '') { $w[] = 'a.created_at >= ?'; $p[] = $f['from'] . ' 00:00:00'; }
    if ($f['to'] !== '') { $w[] = 'a.created_at <= ?'; $p[] = $f['to'] . ' 23:59:59'; }
    if ($f['q'] !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $f['q']) . '%';
        $w[] = '(a.record_id = ? OR a.new_data LIKE ? OR a.old_data LIKE ? OR a.ip_address LIKE ?)';
        array_push($p, ctype_digit($f['q']) ? (int)$f['q'] : -1, $like, $like, $like);
    }
    return [$w ? 'WHERE ' . implode(' AND ', $w) : '', $p];
}

/** Cegah injeksi rumus spreadsheet pada sel CSV. */
function oas_csv_cell($v): string
{
    $v = (string)$v;
    return ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) ? "'" . $v : $v;
}

/* ================================================================== */
/* PENGINGAT OTOMATIS (dipanggil oas_cron.php)                         */
/* ================================================================== */

function oas_run_reminders(PDO $pdo): array
{
    $r = ['approval_reminded' => 0, 'approval_escalated' => 0, 'event_reminded' => 0, 'task_reminded' => 0];
    // tenggat untuk persetujuan lama yang belum memilikinya
    $pdo->exec("UPDATE approvals SET due_at = DATE_ADD(created_at, INTERVAL " . OAS_APPROVAL_SLA_HOURS . " HOUR) WHERE status='pending' AND due_at IS NULL");

    $q = $pdo->query("SELECT a.id, a.approver_id, a.document_id, d.title, d.owner_id FROM approvals a JOIN documents d ON d.id = a.document_id WHERE a.status='pending' AND a.reminded_at IS NULL AND a.due_at < NOW()");
    foreach ($q->fetchAll() as $a) {
        notify($pdo, (int)$a['approver_id'], 'approval', 'Persetujuan melewati batas waktu', "\"{$a['title']}\" menunggu keputusan Anda lebih dari " . OAS_APPROVAL_SLA_HOURS . ' jam.', 'approval', (int)$a['document_id']);
        $pdo->prepare('UPDATE approvals SET reminded_at = NOW() WHERE id = ?')->execute([$a['id']]); $r['approval_reminded']++;
    }
    $q = $pdo->query("SELECT a.id, a.approver_id, a.document_id, d.title, d.owner_id FROM approvals a JOIN documents d ON d.id = a.document_id WHERE a.status='pending' AND a.escalated_at IS NULL AND a.due_at < DATE_SUB(NOW(), INTERVAL " . OAS_APPROVAL_ESCALATE_AFTER . ' HOUR)');
    foreach ($q->fetchAll() as $a) {
        $pdo->prepare('UPDATE approvals SET escalated_at = NOW() WHERE id = ?')->execute([$a['id']]);
        $admins = $pdo->query("SELECT DISTINCT u.id FROM users u JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id WHERE u.is_active=1 AND r.name='admin'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($admins as $adm) {
            if ((int)$adm !== (int)$a['approver_id'] && (int)$adm !== (int)$a['owner_id']) { notify($pdo, (int)$adm, 'approval', 'Persetujuan tereskalasi', "\"{$a['title']}\" tertunda; Anda dapat memutuskannya.", 'approval', (int)$a['document_id']); }
        }
        notify($pdo, (int)$a['owner_id'], 'approval', 'Persetujuan dieskalasi ke admin', "\"{$a['title']}\" belum diputuskan tepat waktu dan telah dieskalasi.", 'document', (int)$a['document_id']);
        audit($pdo, null, 'APPROVAL_ESCALATE', 'documents', (int)$a['document_id'], null, ['approval' => (int)$a['id']]);
        $r['approval_escalated']++;
    }
    $q = $pdo->query('SELECT * FROM calendar_events WHERE remind_minutes IS NOT NULL AND remind_minutes > 0 AND reminded_at IS NULL AND start_at > NOW() AND start_at <= DATE_ADD(NOW(), INTERVAL remind_minutes MINUTE)');
    foreach ($q->fetchAll() as $e) {
        $att = $pdo->prepare("SELECT user_id FROM calendar_attendees WHERE event_id = ? AND response <> 'no'"); $att->execute([$e['id']]);
        $who = array_unique(array_merge([(int)$e['creator_id']], array_map('intval', $att->fetchAll(PDO::FETCH_COLUMN))));
        foreach ($who as $w) { notify($pdo, $w, 'event', 'Pengingat: ' . $e['title'], 'Dimulai ' . date('d M H:i', strtotime($e['start_at'])) . ($e['location'] ? ' di ' . $e['location'] : '') . '.', 'event', (int)$e['id']); }
        $pdo->prepare('UPDATE calendar_events SET reminded_at = NOW() WHERE id = ?')->execute([$e['id']]); $r['event_reminded']++;
    }
    $q = $pdo->query("SELECT id, assignee_id, title, due_date FROM tasks WHERE status IN ('pending','in_progress') AND assignee_id IS NOT NULL AND reminded_at IS NULL AND due_date > NOW() AND due_date <= DATE_ADD(NOW(), INTERVAL 24 HOUR)");
    foreach ($q->fetchAll() as $t) {
        notify($pdo, (int)$t['assignee_id'], 'task', 'Tenggat tugas segera tiba', "\"{$t['title']}\" jatuh tempo " . date('d M H:i', strtotime($t['due_date'])) . '.', 'task', (int)$t['id']);
        $pdo->prepare('UPDATE tasks SET reminded_at = NOW() WHERE id = ?')->execute([$t['id']]); $r['task_reminded']++;
    }
    return $r;
}
