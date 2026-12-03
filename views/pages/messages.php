<?php
/* Messages: Inbox and Sent for the signed-in account (HR or employee), and New message. Laid out
   like COE requests. Conversations open on the Message page (views/pages/message.php). */
$box = ($_GET['box'] ?? '') === 'sent' ? 'sent' : 'inbox';
$meId = (int) $user['id'];
$threads = message_threads($meId, $box);
$contacts = message_contacts($meId);
$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
if ($search !== '') {
    $threads = array_values(array_filter($threads, function ($t) use ($search) {
        $other = message_person($t['other'] ?? 0);
        return mb_stripos(($t['subject'] ?? '') . ' ' . $other['name'] . ' ' . $t['last']['body'], $search) !== false;
    }));
}
$unread = message_unread_count($meId);
$list = paginate($threads, 'p', 10);
$to = (int) ($_GET['to'] ?? 0); // "Message" links elsewhere can preselect the recipient
?>
<div class="employee-dashboard" id="messages-dashboard" data-msg-sig="<?= h(message_live_state($meId)['sig']) ?>">
    <div class="page-head">
        <div><h1>Mail</h1><p>Formal messages with a subject and attachments. Employees also get them by email and can reply from there. For quick conversations, use <a href="<?= h(page_url('messenger')) ?>">Chat</a>. <span data-live="unread-note"><?= $unread ? $unread . ' unread.' : '' ?></span></p></div>        <div class="actions">
            <details class="form-disclosure" data-form-dialog="form"<?= $to && isset($contacts[$to]) ? ' data-open-compose' : '' ?>><summary class="btn primary"><?= icon('edit', 15) ?> New message</summary>
                <?php post_form('message.send', [], false, 'multipart/form-data'); ?>
                <label class="field"><span>To</span>
                    <select class="input" name="to" required>
                        <option value="">Choose a person</option>
                        <?php foreach (['HR administrators' => true, 'Employees' => false] as $group => $admins): ?>
                            <optgroup label="<?= h($group) ?>">
                                <?php foreach ($contacts as $c): if ($c['isAdmin'] !== $admins) continue; ?>
                                    <option value="<?= $c['id'] ?>"<?= $c['id'] === $to ? ' selected' : '' ?>><?= h($c['name'] . ' — ' . $c['role']) ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php field('subject', 'Subject', '', 'text', true, '', ['maxlength' => '160', 'placeholder' => 'e.g. Signed approval for my Special Order']); ?>
                <label class="field full"><span>Message</span><textarea class="input" name="body" rows="6" maxlength="5000" placeholder="Write your message"></textarea></label>
                <label class="field full"><span>Attachment (optional)</span>
                    <input class="input" type="file" name="attachment" accept=".pdf,.jpg,.jpeg,.png,.docx,.doc,.xlsx,.xls">
                    <small class="hint">PDF, JPG, PNG, Word or Excel, up to <?= MESSAGE_ATTACHMENT_MAX_MB ?> MB.</small>
                </label>
                <?php end_form('Send message'); ?>
            </details>
        </div>
    </div>
    <section class="card msg-box">
        <div class="msg-box-bar">
            <nav class="msg-tabs" aria-label="Mailboxes" data-live="boxes">
                <a href="<?= h(page_url('messages')) ?>"<?= $box === 'inbox' ? ' class="active" aria-current="page"' : '' ?>><?= icon('inbox', 16) ?>Inbox<?= $unread ? '<span class="msg-pill">' . $unread . '</span>' : '' ?></a>
                <a href="<?= h(page_url('messages', ['box' => 'sent'])) ?>"<?= $box === 'sent' ? ' class="active" aria-current="page"' : '' ?>><?= icon('send', 15) ?>Sent</a>
            </nav>
            <form class="msg-search" method="get" action="<?= h(page_url('messages')) ?>" role="search">
                <?php if ($box === 'sent'): ?><input type="hidden" name="box" value="sent"><?php endif; ?>
                <?= icon('search', 16) ?>
                <input name="q" type="search" value="<?= h($search) ?>" placeholder="Search name, subject or message" aria-label="Search messages">
            </form>
        </div>
        <div data-live="list">
            <?php if (!$list['rows']): ?>
                <div class="msg-empty">
                    <span class="msg-empty-icon"><?= icon($search !== '' ? 'search' : ($box === 'sent' ? 'send' : 'inbox'), 28) ?></span>
                    <strong><?= $search !== '' ? 'No conversations match “' . h($search) . '”' : ($box === 'sent' ? 'No sent messages yet' : 'Your inbox is empty') ?></strong>
                    <p><?= $search !== '' ? 'Try a different name or word.' : 'Use New message to write to HR or an employee. New messages show up here by themselves.' ?></p>
                </div>
            <?php else: ?>
                <ul class="msg-list">
                    <?php foreach ($list['rows'] as $t):
                        $other = message_person($t['other'] ?? 0);
                        $last = $t['last'];
                        $isUnread = $box === 'inbox' && $t['unread'] > 0;
                        $text = trim(preg_replace('/\s+/', ' ', $last['body']));
                        $preview = $text !== '' ? $text : ($last['attachment_name'] ? '📎 ' . $last['attachment_name'] : '');
                        $fromMe = (int) $last['sender_id'] === $meId;
                        ?>
                        <li class="msg-row<?= $isUnread ? ' is-unread' : '' ?>">
                            <?= message_avatar($other['name']) ?>
                            <div class="msg-row-main">
                                <div class="msg-row-top">
                                    <span class="msg-row-name"><?= h($other['name']) ?></span>
                                    <span class="msg-row-role"><?= h($other['role']) ?></span>
                                    <time class="msg-row-time" title="<?= h((new DateTimeImmutable($last['created_at']))->format('M j, Y g:i A')) ?>"><?= h(message_when($last['created_at'])) ?></time>
                                </div>
                                <a class="msg-row-subject" href="<?= h(page_url('message', ['id' => $t['id']])) ?>"><?= h($t['subject'] ?? '(no subject)') ?></a>
                                <div class="msg-row-bottom">
                                    <span class="msg-row-preview"><?= $fromMe ? '<span class="msg-you">You:</span> ' : '' ?><?= h(mb_strimwidth($preview, 0, 110, '…')) ?></span>
                                    <?php if ($t['attachments']): ?><span class="msg-row-clip" title="<?= $t['attachments'] ?> attachment<?= $t['attachments'] > 1 ? 's' : '' ?>"><?= icon('paperclip', 14) ?></span><?php endif; ?>
                                    <?php if ($t['count'] > 1): ?><span class="msg-row-count" title="Messages in this conversation"><?= $t['count'] ?></span><?php endif; ?>
                                    <?php if ($isUnread): ?><span class="msg-pill" title="Unread"><?= $t['unread'] ?> new</span><?php endif; ?>
                                </div>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php pagination($list, 'messages', ($box === 'sent' ? ['box' => 'sent'] : []) + ($search !== '' ? ['q' => $search] : []), 'conversations'); ?>
        </div>
    </section>
</div>
<script>
    // Open New message straight away when a link chose the recipient (messages?to=…).
    (function () {
        var compose = document.querySelector('[data-open-compose] > summary');
        if (compose) window.addEventListener('load', function () { compose.click(); });
        // Clicking anywhere on a row opens that conversation.
        document.getElementById('messages-dashboard').addEventListener('click', function (event) {
            var row = event.target.closest('.msg-row');
            var link = row && row.querySelector('a[href^="message?"]');
            if (link && !event.target.closest('a, button')) window.location = link.href;
        });
    }());
</script>
