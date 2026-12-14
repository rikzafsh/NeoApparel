<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/db_kms.php';

function kms_require_role(array $roles): array
{
    global $pdo;
    return need_role($pdo, $roles);
}

function kms_user_name(PDO $pdo, int $id): string
{
    $stmt = $pdo->prepare('SELECT name FROM users WHERE id = ?');
    $stmt->execute([$id]);
    return (string)($stmt->fetchColumn() ?: 'Unknown');
}

function kms_can_view(array $user, array $item): bool
{
    if ($item['status'] !== 'published') {
        return user_has_any_role(['manager','admin']);
    }

    if (user_has_any_role(['manager','admin'])) {
        return true;
    }

    if ($item['visibility'] === 'public') {
        return true;
    }

    return $item['visibility'] === 'employees'
        && user_has_any_role(['seller','staff']);
}

/** Notifikasi ke pemohon/penanggung jawab request pengetahuan (basis data utama). */
function kms_request_notify(int $userId, string $title, string $msg, int $requestId): void
{
    global $pdo;
    if ($userId > 0) { notify($pdo, $userId, 'knowledge_request', $title, $msg, 'kms_request', $requestId); }
}

/** Saat artikel terbit: semua request yang tertaut ke artikel itu otomatis menjadi "fulfilled". */
function kms_fulfil_requests(PDO $kms, int $knowledgeId, int $byUser): int
{
    $s = $kms->prepare("SELECT id, requester_user_id, title FROM kms_knowledge_requests WHERE resolved_knowledge_id = ? AND status IN ('open','in_progress')");
    $s->execute([$knowledgeId]);
    $n = 0;
    foreach ($s->fetchAll() as $r) {
        $kms->prepare("UPDATE kms_knowledge_requests SET status = 'fulfilled', resolved_at = NOW(), resolution_note = NULL WHERE id = ?")->execute([$r['id']]);
        kms_request_notify((int)$r['requester_user_id'], 'Permintaan pengetahuan terpenuhi', 'Jawaban untuk "' . $r['title'] . '" sudah terbit di pustaka pengetahuan.', (int)$r['id']);
        audit($GLOBALS['pdo'], $byUser, 'kms_request_fulfilled', 'kms_knowledge_requests', (int)$r['id'], null, ['knowledge_id' => $knowledgeId]);
        $n++;
    }
    return $n;
}

/** Ubah judul menjadi slug URL (huruf kecil, tanda hubung). */
function kms_slugify(string $text): string
{
    $t = mb_strtolower(trim($text));
    if (function_exists('iconv')) { $c = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $t); if ($c !== false && $c !== '') { $t = $c; } }
    $t = trim((string)preg_replace('~[^a-z0-9]+~', '-', $t), '-');
    return mb_substr($t !== '' ? $t : 'pengetahuan', 0, 120);
}

/** Pastikan slug unik di kms_knowledge_items; $ignoreId = id artikel yang sedang diedit. */
function kms_unique_slug(PDO $kms, string $slug, int $ignoreId = 0): string
{
    $base = $slug; $i = 1;
    $s = $kms->prepare('SELECT COUNT(*) FROM kms_knowledge_items WHERE slug = ? AND id <> ?');
    while (true) {
        $s->execute([$slug, $ignoreId]);
        if ((int)$s->fetchColumn() === 0) { return $slug; }
        $slug = mb_substr($base, 0, 110) . '-' . (++$i);
    }
}
