<?php
/**
 * OAS v2.7 — tag & retensi dokumen, cuti, absensi.
 * Dimuat oleh office.php dan oas_cron.php (butuh functions.php + oas_functions.php lebih dulu).
 */

const OAS_LEAVE_KINDS = ['annual' => 'Cuti tahunan', 'sick' => 'Sakit', 'other' => 'Lainnya'];
const OAS_LEAVE_QUOTA = 12;          // jatah cuti tahunan (hari kerja) per tahun
const OAS_LEAVE_MAX_DAYS = 30;       // maksimal satu pengajuan
const OAS_WORK_START = '09:00';      // jam masuk
const OAS_LATE_GRACE_MIN = 15;       // toleransi keterlambatan (menit)
const OAS_MAX_TAGS = 6;

/* ================================================================== */
/* TAG & RETENSI DOKUMEN                                               */
/* ================================================================== */

/** "Keuangan, SOP  retur" → ['keuangan','sop-retur'] (huruf kecil, a-z0-9 dan '-', maks. 30 karakter, maks. 6 tag). */
function oas_parse_tags(string $raw): array
{
    $out = [];
    foreach (explode(',', $raw) as $t) {
        $t = mb_strtolower(trim($t));
        $t = trim((string)preg_replace('~[^a-z0-9]+~', '-', $t), '-');
        $t = substr($t, 0, 30);
        if ($t !== '' && !in_array($t, $out, true)) { $out[] = $t; }
    }
    return array_slice($out, 0, OAS_MAX_TAGS);
}

function oas_doc_set_tags(PDO $pdo, int $docId, array $tags): void
{
    $pdo->prepare('DELETE FROM document_tags WHERE document_id = ?')->execute([$docId]);
    $ins = $pdo->prepare('INSERT INTO document_tags(document_id, tag) VALUES(?, ?)');
    foreach ($tags as $t) { $ins->execute([$docId, $t]); }
}

/** Validasi tanggal retensi (Y-m-d, tidak di masa lalu, maks. 30 tahun) atau null. */
function oas_parse_retention(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') { return null; }
    $t = strtotime($raw);
    if (!$t || !preg_match('~^\d{4}-\d{2}-\d{2}$~', $raw)) { throw new RuntimeException('Tanggal masa simpan tidak valid.'); }
    $d = date('Y-m-d', $t);
    if ($d < date('Y-m-d')) { throw new RuntimeException('Masa simpan tidak boleh di masa lalu.'); }
    if ($d > date('Y-m-d', strtotime('+30 years'))) { throw new RuntimeException('Masa simpan maksimal 30 tahun.'); }
    return $d;
}

/** 'expired' | 'soon' (≤30 hari) | null */
function oas_retention_state(?string $until): ?string
{
    if (!$until) { return null; }
    $today = date('Y-m-d');
    if ($until < $today) { return 'expired'; }
    return $until <= date('Y-m-d', strtotime('+30 days')) ? 'soon' : null;
}

/* ================================================================== */
/* CUTI                                                                */
/* ================================================================== */

/** Jumlah hari kerja (Sen–Jum) pada rentang tanggal inklusif. */
function oas_workdays(string $from, string $to): int
{
    $n = 0;
    for ($d = strtotime($from), $e = strtotime($to); $d <= $e; $d = strtotime('+1 day', $d)) { if ((int)date('N', $d) <= 5) { $n++; } }
    return $n;
}

/** Hari cuti tahunan terpakai/dipesan (disetujui + menunggu) pada tahun tertentu. */
function oas_leave_used(PDO $pdo, int $uid, int $year): int
{
    $s = $pdo->prepare("SELECT COALESCE(SUM(days),0) FROM leave_requests WHERE user_id = ? AND kind = 'annual' AND status IN ('pending','approved') AND YEAR(start_date) = ?");
    $s->execute([$uid, $year]);
    return (int)$s->fetchColumn();
}

function oas_leave_request(PDO $pdo, array $user, string $kind, string $start, string $end, string $reason): int
{
    $uid = (int)$user['id'];
    if (!isset(OAS_LEAVE_KINDS[$kind])) { throw new RuntimeException('Jenis cuti tidak valid.'); }
    if (!preg_match('~^\d{4}-\d{2}-\d{2}$~', $start) || !preg_match('~^\d{4}-\d{2}-\d{2}$~', $end) || !strtotime($start) || !strtotime($end)) { throw new RuntimeException('Tanggal tidak valid.'); }
    if ($end < $start) { throw new RuntimeException('Tanggal selesai tidak boleh sebelum tanggal mulai.'); }
    $minStart = $kind === 'sick' ? date('Y-m-d', strtotime('-7 days')) : date('Y-m-d');
    if ($start < $minStart) { throw new RuntimeException($kind === 'sick' ? 'Izin sakit hanya dapat diajukan mundur maksimal 7 hari.' : 'Tanggal mulai tidak boleh di masa lalu.'); }
    if (substr($start, 0, 4) !== substr($end, 0, 4)) { throw new RuntimeException('Pengajuan tidak boleh melewati pergantian tahun; ajukan terpisah.'); }
    $days = oas_workdays($start, $end);
    if ($days < 1) { throw new RuntimeException('Rentang tanggal tidak mencakup hari kerja.'); }
    if ($days > OAS_LEAVE_MAX_DAYS) { throw new RuntimeException('Maksimal ' . OAS_LEAVE_MAX_DAYS . ' hari kerja per pengajuan.'); }
    $reason = trim($reason);
    if (mb_strlen($reason) > 300) { throw new RuntimeException('Alasan terlalu panjang (maks. 300 karakter).'); }
    if ($kind !== 'annual' && mb_strlen($reason) < 5) { throw new RuntimeException('Jelaskan alasan (minimal 5 karakter).'); }
    $ov = $pdo->prepare("SELECT 1 FROM leave_requests WHERE user_id = ? AND status IN ('pending','approved') AND start_date <= ? AND end_date >= ? LIMIT 1");
    $ov->execute([$uid, $end, $start]);
    if ($ov->fetchColumn()) { throw new RuntimeException('Tanggal tersebut bertabrakan dengan pengajuan cuti Anda yang lain.'); }
    if ($kind === 'annual') {
        $left = OAS_LEAVE_QUOTA - oas_leave_used($pdo, $uid, (int)substr($start, 0, 4));
        if ($days > $left) { throw new RuntimeException("Sisa cuti tahunan tidak cukup (sisa $left hari, diminta $days hari)."); }
    }
    $pdo->prepare('INSERT INTO leave_requests(user_id,kind,start_date,end_date,days,reason) VALUES(?,?,?,?,?,?)')->execute([$uid, $kind, $start, $end, $days, $reason ?: null]);
    $id = (int)$pdo->lastInsertId();
    audit($pdo, $uid, 'CREATE', 'leave_requests', $id, null, ['kind' => $kind, 'start' => $start, 'end' => $end, 'days' => $days]);
    foreach (oas_approvers($pdo) as $m) {
        if ((int)$m['id'] !== $uid) { notify($pdo, (int)$m['id'], 'leave', 'Pengajuan ' . strtolower(OAS_LEAVE_KINDS[$kind]), "{$user['name']} mengajukan $days hari kerja (" . date('d M', strtotime($start)) . ' – ' . date('d M Y', strtotime($end)) . ').', 'leave_request', $id); }
    }
    return $id;
}

function oas_leave_decide(PDO $pdo, int $id, array $user, string $to, string $note): string
{
    $uid = (int)$user['id'];
    if (!has_any(['manager', 'admin'])) { throw new RuntimeException('Hanya manager/admin yang dapat memutuskan cuti.'); }
    if (!in_array($to, ['approved', 'rejected'], true)) { throw new RuntimeException('Keputusan tidak valid.'); }
    $s = $pdo->prepare("SELECT * FROM leave_requests WHERE id = ? AND status = 'pending'"); $s->execute([$id]); $r = $s->fetch();
    if (!$r) { throw new RuntimeException('Pengajuan tidak ditemukan atau sudah diproses.'); }
    if ((int)$r['user_id'] === $uid) { throw new RuntimeException('Anda tidak dapat memutuskan pengajuan cuti Anda sendiri.'); }
    $note = trim($note);
    if ($to === 'rejected' && $note === '') { throw new RuntimeException('Alasan penolakan wajib diisi.'); }
    $pdo->prepare('UPDATE leave_requests SET status=?, decided_by=?, decided_at=NOW(), decision_note=? WHERE id=?')->execute([$to, $uid, mb_substr($note, 0, 300) ?: null, $id]);
    audit($pdo, $uid, 'LEAVE_' . strtoupper($to), 'leave_requests', $id, ['status' => 'pending'], ['status' => $to, 'note' => $note]);
    notify($pdo, (int)$r['user_id'], 'leave', $to === 'approved' ? 'Cuti disetujui' : 'Cuti ditolak',
        'Pengajuan ' . date('d M', strtotime($r['start_date'])) . ' – ' . date('d M Y', strtotime($r['end_date'])) . ($to === 'approved' ? ' disetujui' : ' ditolak') . " oleh {$user['name']}." . ($note ? " Catatan: $note" : ''), 'leave_request', $id);
    return $to === 'approved' ? 'Cuti disetujui.' : 'Cuti ditolak.';
}

function oas_leave_cancel(PDO $pdo, int $id, array $user): void
{
    $uid = (int)$user['id'];
    $s = $pdo->prepare("SELECT * FROM leave_requests WHERE id = ? AND user_id = ? AND status IN ('pending','approved')"); $s->execute([$id, $uid]); $r = $s->fetch();
    if (!$r) { throw new RuntimeException('Pengajuan tidak ditemukan.'); }
    if ($r['status'] === 'approved' && $r['start_date'] <= date('Y-m-d')) { throw new RuntimeException('Cuti yang sudah berjalan tidak dapat dibatalkan.'); }
    $pdo->prepare("UPDATE leave_requests SET status='cancelled' WHERE id=?")->execute([$id]);
    audit($pdo, $uid, 'LEAVE_CANCEL', 'leave_requests', $id, ['status' => $r['status']], ['status' => 'cancelled']);
    if ($r['status'] === 'approved') {
        foreach (oas_approvers($pdo) as $m) { if ((int)$m['id'] !== $uid) { notify($pdo, (int)$m['id'], 'leave', 'Cuti dibatalkan', "{$user['name']} membatalkan cuti " . date('d M', strtotime($r['start_date'])) . ' – ' . date('d M Y', strtotime($r['end_date'])) . '.', 'leave_request', $id); } }
    }
}

function oas_on_leave_today(PDO $pdo, int $uid): bool
{
    $s = $pdo->prepare("SELECT 1 FROM leave_requests WHERE user_id = ? AND status = 'approved' AND CURDATE() BETWEEN start_date AND end_date LIMIT 1");
    $s->execute([$uid]);
    return (bool)$s->fetchColumn();
}

/* ================================================================== */
/* ABSENSI                                                             */
/* ================================================================== */

function oas_clock_in(PDO $pdo, array $user, string $note): void
{
    $uid = (int)$user['id'];
    if (oas_on_leave_today($pdo, $uid)) { throw new RuntimeException('Hari ini Anda tercatat cuti; absen masuk tidak diperlukan.'); }
    $note = trim($note);
    if (mb_strlen($note) > 200) { throw new RuntimeException('Catatan terlalu panjang.'); }
    $ins = $pdo->prepare('INSERT IGNORE INTO attendance(user_id, work_date, clock_in, note) VALUES(?, CURDATE(), NOW(), ?)');
    $ins->execute([$uid, $note ?: null]);
    if (!$ins->rowCount()) { throw new RuntimeException('Anda sudah absen masuk hari ini.'); }
    audit($pdo, $uid, 'CLOCK_IN', 'attendance', (int)$pdo->lastInsertId(), null, ['at' => date('H:i:s')]);
}

function oas_clock_out(PDO $pdo, array $user): void
{
    $uid = (int)$user['id'];
    $up = $pdo->prepare('UPDATE attendance SET clock_out = NOW() WHERE user_id = ? AND work_date = CURDATE() AND clock_out IS NULL');
    $up->execute([$uid]);
    if (!$up->rowCount()) { throw new RuntimeException('Belum ada absen masuk hari ini, atau Anda sudah absen pulang.'); }
    $id = $pdo->prepare('SELECT id FROM attendance WHERE user_id = ? AND work_date = CURDATE()'); $id->execute([$uid]);
    audit($pdo, $uid, 'CLOCK_OUT', 'attendance', (int)$id->fetchColumn(), null, ['at' => date('H:i:s')]);
}

function oas_is_late(string $clockIn): bool
{
    return strtotime(substr($clockIn, 11, 8)) > strtotime(OAS_WORK_START) + OAS_LATE_GRACE_MIN * 60;
}

function oas_duration(?string $in, ?string $out): string
{
    if (!$in || !$out) { return '-'; }
    $m = max(0, (int)round((strtotime($out) - strtotime($in)) / 60));
    return intdiv($m, 60) . ' j ' . ($m % 60) . ' m';
}

/* ================================================================== */
/* PENGINGAT v2.7 (cron)                                               */
/* ================================================================== */

function oas_run_reminders_v27(PDO $pdo): array
{
    $n = 0;
    // retensi: ≤30 hari lagi atau sudah lewat, diingatkan sekali
    $q = $pdo->query("SELECT d.id, d.title, d.owner_id, d.retention_until FROM documents d WHERE d.retention_until IS NOT NULL AND d.retention_notified = 0 AND d.status <> 'archived' AND d.retention_until <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)");
    foreach ($q->fetchAll() as $d) {
        $when = $d['retention_until'] < date('Y-m-d') ? 'telah berakhir' : 'berakhir ' . date('d M Y', strtotime($d['retention_until']));
        $to = [(int)$d['owner_id']];
        foreach (oas_approvers($pdo) as $m) { $to[] = (int)$m['id']; }
        foreach (array_unique($to) as $uid) { notify($pdo, $uid, 'approval', 'Masa simpan dokumen', "Masa simpan \"{$d['title']}\" $when. Tinjau: arsipkan atau perpanjang.", 'document', (int)$d['id']); }
        $pdo->prepare('UPDATE documents SET retention_notified = 1 WHERE id = ?')->execute([$d['id']]);
        $n++;
    }
    return ['retention' => $n];
}
