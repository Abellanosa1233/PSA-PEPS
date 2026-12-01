<?php
/* One conversation, laid out as a chat: the other person's messages on the left, yours on the right,
   a separator for each day, attachments (with a preview for pictures), and Reply at the bottom.
   Only the two people in it can open it; opening it marks their unread messages as read.
   Parts marked data-live="…" update by themselves (assets/js/messages-live.js). */
$meId = (int) $user['id'];
$thread = message_thread($meId, (int) ($_GET['id'] ?? 0));
if (!$thread): ?>
    <div class="page-head"><div><h1>Message</h1></div></div>
    <p class="card web-message">This conversation was not found, or you are not part of it. <a href="<?= h(page_url('messages')) ?>">Back to Messages</a></p>
    <?php return;
endif;
$other = message_person($thread['other']);
$canReply = isset(message_contacts($meId)[$thread['other']]);
$fileLabels = ['pdf' => 'PDF', 'image' => 'Image', 'word' => 'Word', 'excel' => 'Excel', 'file' => 'File'];
?>
<div class="employee-dashboard msg-page" data-msg-sig="<?= h(message_live_state($meId)['sig']) ?>">
    <section class="card msg-chat">
        <header class="msg-chat-head">
            <a class="msg-back" href="<?= h(page_url('messages')) ?>" title="Back to Messages" aria-label="Back to Messages"><?= icon('arrowLeft', 18) ?></a>
            <?= message_avatar($other['name'], 'lg') ?>
            <div class="msg-chat-title">
                <h1><?= h($thread['root']['subject']) ?></h1>
                <p><strong><?= h($other['name']) ?></strong><?= $other['role'] ? ' · ' . h($other['role']) : '' ?></p>
            </div>
        </header>

        <div class="msg-thread" data-live="thread" aria-live="polite">
            <?php $day = null;
            foreach ($thread['messages'] as $m):
                $mine = (int) $m['sender_id'] === $meId;
                $label = message_day_label($m['created_at']);
                if ($label !== $day): $day = $label; ?>
                    <div class="msg-day"><span><?= h($label) ?></span></div>
                <?php endif;
                $senderName = $mine ? $user['name'] : $other['name'];
                ?>
                <article class="msg<?= $mine ? ' msg-mine' : '' ?>" data-msg-id="<?= (int) $m['id'] ?>">
                    <?= $mine ? '' : message_avatar($senderName) ?>
                    <div class="msg-stack">
                        <div class="msg-bubble">
                            <?php if (trim($m['body']) !== ''): ?><div class="msg-body"><?= nl2br(h($m['body'])) ?></div><?php endif; ?>
                            <?php if ($m['attachment_path']):
                                $kind = message_file_kind((string) $m['attachment_type'], (string) $m['attachment_name']);
                                $fileUrl = page_url('message-file', ['id' => $m['id']]); ?>
                                <?php if ($kind === 'image'): ?>
                                    <a class="msg-photo" href="<?= h($fileUrl) ?>" target="_blank" rel="noopener"><img src="<?= h($fileUrl) ?>" alt="<?= h($m['attachment_name']) ?>" loading="lazy"></a>
                                <?php endif; ?>
                                <a class="msg-file" href="<?= h($fileUrl) ?>" target="_blank" rel="noopener">
                                    <span class="msg-file-badge kind-<?= $kind ?>"><?= icon($kind === 'image' ? 'image' : 'file', 18) ?></span>
                                    <span class="msg-file-text"><strong><?= h($m['attachment_name']) ?></strong><small><?= $fileLabels[$kind] ?> · <?= h(message_file_size((int) $m['attachment_size'])) ?></small></span>
                                    <span class="msg-file-get"><?= icon('download', 16) ?></span>
                                </a>
                            <?php endif; ?>
                        </div>
                        <div class="msg-meta">
                            <time datetime="<?= h((new DateTimeImmutable($m['created_at']))->format('c')) ?>"><?= h((new DateTimeImmutable($m['created_at']))->format('g:i A')) ?></time>
                            <?php if ($mine): ?>
                                <span class="msg-status<?= $m['read_at'] ? ' is-read' : '' ?>"><?= icon($m['read_at'] ? 'checkCheck' : 'check', 14) ?><?= $m['read_at'] ? 'Read' : 'Delivered' ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>

        <?php if ($canReply): ?>
            <form method="post" enctype="multipart/form-data" class="msg-composer">
                <?php hidden_inputs(['_action' => 'message.send', '_token' => $_SESSION['web_csrf'] ?? '', 'threadId' => $thread['root']['id']]); ?>
                <div class="msg-composer-box">
                    <textarea class="msg-input" name="body" rows="2" maxlength="5000" placeholder="Write a reply to <?= h($other['name']) ?>…" aria-label="Reply"></textarea>
                    <div class="msg-composer-bar">
                        <label class="msg-attach" title="Attach a file (PDF, JPG, PNG, Word or Excel, up to <?= MESSAGE_ATTACHMENT_MAX_MB ?> MB)">
                            <?= icon('paperclip', 18) ?><span data-attach-name>Attach file</span>
                            <input type="file" name="attachment" accept=".pdf,.jpg,.jpeg,.png,.docx,.doc,.xlsx,.xls">
                        </label>
                        <span class="msg-hint">Enter for a new line · Ctrl+Enter to send</span>
                        <button class="btn primary msg-send" type="submit"><?= icon('send', 16) ?>Send</button>
                    </div>
                </div>
            </form>
        <?php else: ?>
            <p class="msg-closed"><?= h($other['name']) ?> can no longer receive messages (their account is inactive).</p>
        <?php endif; ?>
    </section>
</div>
<script>
    (function () {
        // Start at the newest message.
        var thread = document.querySelector('.msg-thread');
        if (thread) thread.scrollTop = thread.scrollHeight;
        var form = document.querySelector('.msg-composer');
        if (!form) return;
        var input = form.querySelector('textarea');
        var file = form.querySelector('input[type=file]');
        var name = form.querySelector('[data-attach-name]');
        // Grow the reply box as you type (up to a limit).
        input.addEventListener('input', function () {
            input.style.height = 'auto';
            input.style.height = Math.min(input.scrollHeight, 220) + 'px';
        });
        input.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) { event.preventDefault(); form.requestSubmit(); }
        });
        file.addEventListener('change', function () {
            name.textContent = file.files.length ? file.files[0].name : 'Attach file';
            name.parentElement.classList.toggle('has-file', file.files.length > 0);
        });
        form.addEventListener('submit', function (event) {
            if (!input.value.trim() && !file.files.length) { event.preventDefault(); input.focus(); }
        });
    }());
</script>
