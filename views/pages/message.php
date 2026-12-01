<?php
/* One conversation: every message in order, attachments, and Reply (with an attachment).
   Only the two people in it can open it; opening it marks their unread messages as read. */
$meId = (int) $user['id'];
$thread = message_thread($meId, (int) ($_GET['id'] ?? 0));
if (!$thread): ?>
    <div class="page-head"><div><h1>Message</h1></div></div>
    <p class="card web-message">This conversation was not found, or you are not part of it. <a href="<?= h(page_url('messages')) ?>">Back to Messages</a></p>
    <?php return;
endif;
$other = message_person($thread['other']);
$canReply = isset(message_contacts($meId)[$thread['other']]);
?>
<div class="employee-dashboard">
    <div class="page-head">
        <div><h1><?= h($thread['root']['subject']) ?></h1><p>Conversation with <strong><?= h($other['name']) ?></strong><?= $other['role'] ? ' · ' . h($other['role']) : '' ?></p></div>
        <div class="actions"><a class="btn" href="<?= h(page_url('messages')) ?>">Back to Messages</a></div>
    </div>
    <section class="card web-card msg-thread">
        <?php foreach ($thread['messages'] as $m):
            $mine = (int) $m['sender_id'] === $meId;
            $from = $mine ? ['name' => 'You', 'role' => ''] : message_person((int) $m['sender_id']);
            ?>
            <article class="msg<?= $mine ? ' msg-mine' : '' ?>">
                <header class="msg-head">
                    <span class="avatar sm"><?= h(initials($mine ? $user['name'] : $from['name'])) ?></span>
                    <strong><?= h($from['name']) ?></strong>
                    <span class="muted"><?= h((new DateTimeImmutable($m['created_at']))->format('M j, Y g:i A')) ?></span>
                    <?php if ($mine): ?><span class="muted msg-status"><?= $m['read_at'] ? 'Read' : 'Delivered' ?></span><?php endif; ?>
                </header>
                <?php if (trim($m['body']) !== ''): ?><div class="msg-body"><?= nl2br(h($m['body'])) ?></div><?php endif; ?>
                <?php if ($m['attachment_path']): ?>
                    <a class="msg-file" href="<?= h(page_url('message-file', ['id' => $m['id']])) ?>" target="_blank" rel="noopener">
                        <?= icon('file', 18) ?><span><strong><?= h($m['attachment_name']) ?></strong><small class="muted"><?= h(message_file_size((int) $m['attachment_size'])) ?></small></span>
                    </a>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </section>
    <?php if ($canReply): ?>
        <section class="card web-card msg-reply">
            <h2>Reply</h2>
            <?php post_form('message.send', ['threadId' => $thread['root']['id']], false, 'multipart/form-data'); ?>
            <label class="field full"><span>Message</span><textarea class="input" name="body" rows="4" maxlength="5000" placeholder="Write a reply to <?= h($other['name']) ?>"></textarea></label>
            <label class="field full"><span>Attachment (optional)</span>
                <input class="input" type="file" name="attachment" accept=".pdf,.jpg,.jpeg,.png,.docx,.doc,.xlsx,.xls">
                <small class="hint">PDF, JPG, PNG, Word or Excel, up to <?= MESSAGE_ATTACHMENT_MAX_MB ?> MB.</small>
            </label>
            <?php end_form('Send reply'); ?>
        </section>
    <?php else: ?>
        <p class="card web-message"><?= h($other['name']) ?> can no longer receive messages (their account is inactive).</p>
    <?php endif; ?>
</div>
