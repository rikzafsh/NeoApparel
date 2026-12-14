<?php
defined('OAS') || exit;
$cid = (int)($_GET['c'] ?? 0);
$compose = isset($_GET['new']);
$staff = array_values(array_filter(oas_staff_users($pdo), fn($x) => (int)$x['id'] !== $uid));
$convs = $pdo->prepare("SELECT c.id, c.subject, c.updated_at,
        (SELECT body FROM messages WHERE conversation_id = c.id ORDER BY id DESC LIMIT 1) last_body,
        (SELECT sender_id FROM messages WHERE conversation_id = c.id ORDER BY id DESC LIMIT 1) last_sender,
        (SELECT COUNT(*) FROM messages m WHERE m.conversation_id = c.id AND m.sender_id <> ? AND m.id > COALESCE(p.last_read_id, 0)) unread,
        (SELECT GROUP_CONCAT(u.name ORDER BY u.name SEPARATOR ', ') FROM conversation_participants q JOIN users u ON u.id = q.user_id WHERE q.conversation_id = c.id AND q.user_id <> ?) others
    FROM conversations c JOIN conversation_participants p ON p.conversation_id = c.id AND p.user_id = ?
    WHERE EXISTS (SELECT 1 FROM messages WHERE conversation_id = c.id) ORDER BY c.updated_at DESC, c.id DESC LIMIT 60");
$convs->execute([$uid, $uid, $uid]); $convs = $convs->fetchAll();
$cur = null; $thread = [];
if ($cid) {
    foreach ($convs as $c) { if ((int)$c['id'] === $cid) { $cur = $c; } }
    if ($cur) {
        $m = $pdo->prepare('SELECT m.*, u.name uname FROM messages m JOIN users u ON u.id = m.sender_id WHERE m.conversation_id = ? ORDER BY m.id DESC LIMIT 100');
        $m->execute([$cid]); $thread = array_reverse($m->fetchAll());
        if ($thread) { $pdo->prepare('UPDATE conversation_participants SET last_read_id = ? WHERE conversation_id = ? AND user_id = ?')->execute([end($thread)['id'], $cid, $uid]); }
        $pdo->prepare("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE user_id = ? AND type = 'message' AND related_id = ? AND is_read = 0")->execute([$uid, $cid]);
    }
}
?>
<div class="oas-msg">
    <aside class="card oas-msg-list">
        <a class="btn-sm primary" href="office.php?tab=messages&amp;new=1">+ Pesan baru</a>
        <?php if (!$convs): ?><p class="muted" style="margin-top:14px">Belum ada percakapan.</p><?php endif; ?>
        <?php foreach ($convs as $c): ?>
            <a class="oas-msg-item <?= (int)$c['id'] === $cid ? 'on' : '' ?>" href="office.php?tab=messages&amp;c=<?= (int)$c['id'] ?>">
                <b><?= e($c['subject'] ?: $c['others']) ?></b><?php if ((int)$c['unread']): ?><span class="oas-count"><?= (int)$c['unread'] ?></span><?php endif; ?>
                <small class="muted"><?= $c['subject'] ? e($c['others']) . ' · ' : '' ?><?= e(time_ago($c['updated_at'])) ?></small>
                <span class="oas-msg-snip"><?= (int)$c['last_sender'] === $uid ? 'Anda: ' : '' ?><?= e(mb_strimwidth((string)$c['last_body'], 0, 70, '…')) ?></span>
            </a>
        <?php endforeach; ?>
    </aside>
    <section class="card oas-msg-main">
    <?php if ($cur): ?>
        <h3 style="margin:0 0 4px"><?= e($cur['subject'] ?: $cur['others']) ?></h3>
        <p class="oas-meta" style="margin-top:0">Peserta: <?= e($cur['others']) ?> dan Anda</p>
        <div class="oas-thread" id="thread">
        <?php foreach ($thread as $m): $mine = (int)$m['sender_id'] === $uid; ?>
            <div class="oas-bubble <?= $mine ? 'mine' : '' ?>"><small><b><?= $mine ? 'Anda' : e($m['uname']) ?></b> · <?= e(fmt_dt($m['created_at'])) ?></small><p><?= nl2br(e($m['body'])) ?></p></div>
        <?php endforeach; ?>
        </div>
        <form method="post" class="oas-form" style="margin-top:12px"><?= csrf_field() ?><input type="hidden" name="action" value="msg_send"><input type="hidden" name="conversation_id" value="<?= (int)$cid ?>"><input type="hidden" name="back" value="office.php?tab=messages&amp;c=<?= (int)$cid ?>">
            <div class="wide"><label for="mb">Balas</label><textarea id="mb" name="body" rows="3" required maxlength="4000" placeholder="Tulis pesan…"></textarea></div>
            <div class="wide"><button class="btn-sm primary">Kirim</button></div></form>
        <script>var t=document.getElementById('thread');if(t){t.scrollTop=t.scrollHeight;}</script>
    <?php elseif ($compose || !$convs): ?>
        <h3 style="margin-top:0">Pesan baru</h3>
        <form method="post" class="oas-form"><?= csrf_field() ?><input type="hidden" name="action" value="msg_send"><input type="hidden" name="back" value="office.php?tab=messages">
            <div class="wide"><label for="mr">Penerima (pilih satu atau lebih)</label>
                <select id="mr" name="recipients[]" multiple size="6" required><?php foreach ($staff as $x): ?><option value="<?= (int)$x['id'] ?>"><?= e($x['name']) ?> (<?= e($x['roles']) ?>)</option><?php endforeach; ?></select>
                <small class="muted">Tahan Ctrl / Cmd untuk memilih lebih dari satu. Satu penerima tanpa subjek memakai percakapan langsung yang ada.</small></div>
            <div class="wide"><label for="ms">Subjek (opsional)</label><input id="ms" name="subject" maxlength="200"></div>
            <div class="wide"><label for="mbb">Pesan</label><textarea id="mbb" name="body" rows="5" required maxlength="4000"></textarea></div>
            <div class="wide"><button class="btn-sm primary">Kirim</button></div></form>
    <?php else: ?>
        <p class="muted" style="padding:30px 0;text-align:center"><?= $cid ? 'Percakapan tidak ditemukan.' : 'Pilih percakapan di sebelah kiri atau buat pesan baru.' ?></p>
    <?php endif; ?>
    </section>
</div>
