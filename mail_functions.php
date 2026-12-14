<?php
/** Pengiriman email notifikasi dari antrean `email_outbox` (dipanggil oas_cron.php). Memakai mail() PHP. */

function mail_send(string $to, string $subject, string $body): bool
{
    $clean = fn(string $v): string => trim(str_replace(["\r", "\n", "\0"], ' ', $v));
    $to = $clean($to);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { return false; }
    $from = $clean((string)neo_config('mail_from', 'no-reply@localhost'));
    $h = "From: " . APP_NAME . " <$from>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\nX-Auto-Response-Suppress: All\r\n";
    return (bool)@mail($to, '=?UTF-8?B?' . base64_encode($clean($subject)) . '?=', str_replace("\r\n", "\n", $body), $h);
}

/** Kirim antrean (maks. $limit, percobaan maks. 3). Mengembalikan [terkirim, gagal]. */
function mail_flush(PDO $pdo, int $limit = 50): array
{
    if (!neo_config('mail_enabled', false)) { return [0, 0]; }
    $sent = 0; $failed = 0;
    $q = $pdo->query("SELECT * FROM email_outbox WHERE status = 'pending' AND attempts < 3 ORDER BY id LIMIT " . max(1, $limit));
    foreach ($q->fetchAll() as $m) {
        $ok = mail_send($m['to_email'], $m['subject'], $m['body']);
        $att = (int)$m['attempts'] + 1;
        if ($ok) { $pdo->prepare("UPDATE email_outbox SET status='sent', attempts=?, sent_at=NOW(), error=NULL WHERE id=?")->execute([$att, $m['id']]); $sent++; }
        else { $pdo->prepare("UPDATE email_outbox SET status=?, attempts=?, error=? WHERE id=?")->execute([$att >= 3 ? 'failed' : 'pending', $att, 'mail() gagal / alamat tidak valid', $m['id']]); if ($att >= 3) { $failed++; } }
    }
    return [$sent, $failed];
}
