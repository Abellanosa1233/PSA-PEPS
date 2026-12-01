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
$list = paginate($threads, 'p', 15);
$to = (int) ($_GET['to'] ?? 0); // "Message" links elsewhere can preselect the recipient
?>
<div class="employee-dashboard" id="messages-dashboard">
    <div class="page-head">
        <div><h1>Messages</h1><p>Send messages and files to HR or employees inside the system. <?= $unread ? $unread . ' unread.' : '' ?></p></div>
        <div class="actions">
            <details class="form-disclosure" data-form-dialog="form"<?= $to && isset($contacts[$to]) ? ' data-open-compose' : '' ?>><summary class="btn primary">New message</summary>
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
    <nav class="toolbar" aria-label="Mailboxes">
        <a class="btn<?= $box === 'inbox' ? ' primary' : '' ?>" href="<?= h(page_url('messages')) ?>"<?= $box === 'inbox' ? ' aria-current="page"' : '' ?>>Inbox<?= $unread ? ' <span class="n">(' . $unread . ')</span>' : '' ?></a>
        <a class="btn<?= $box === 'sent' ? ' primary' : '' ?>" href="<?= h(page_url('messages', ['box' => 'sent'])) ?>"<?= $box === 'sent' ? ' aria-current="page"' : '' ?>>Sent</a>
    </nav>
    <form class="toolbar" method="get" action="<?= h(page_url('messages')) ?>">
        <?php if ($box === 'sent'): ?><input type="hidden" name="box" value="sent"><?php endif; ?>
        <input class="input grow" name="q" type="search" value="<?= h($search) ?>" placeholder="Search name, subject or message" aria-label="Search messages">
        <button type="submit" class="btn">Search</button>
    </form>
    <?php
    card($box === 'sent' ? 'Sent messages' : 'Inbox');
    web_table([$box === 'sent' ? 'To' : 'From', 'Subject', 'Last message', 'Date'], array_map(function ($t) use ($box) {
        $other = message_person($t['other'] ?? 0);
        $last = $t['last'];
        $unread = $box === 'inbox' && $t['unread'] > 0;
        return [
            function () use ($other, $unread) {
                echo '<span class="' . ($unread ? 'msg-unread' : '') . '">' . h($other['name']) . '</span><span class="sub">' . h($other['role']) . '</span>';
            },
            function () use ($t, $unread) {
                echo '<a class="' . ($unread ? 'msg-unread' : '') . '" href="' . h(page_url('message', ['id' => $t['id']])) . '">' . h($t['subject'] ?? '(no subject)') . '</a>';
                if ($t['count'] > 1) echo ' <span class="muted">(' . $t['count'] . ')</span>';
                if ($unread) echo ' <span class="badge warn">' . $t['unread'] . ' new</span>';
                if ($t['attachments']) echo ' <span class="muted" title="Has attachments">' . icon('file', 13) . '</span>';
            },
            function () use ($last) {
                $text = trim(preg_replace('/\s+/', ' ', $last['body']));
                echo '<span class="muted">' . h(mb_strimwidth($text !== '' ? $text : '(attachment)', 0, 80, '…')) . '</span>';
            },
            (new DateTimeImmutable($last['created_at']))->format('M j, Y g:i A'),
        ];
    }, $list['rows']));
    pagination($list, 'messages', ($box === 'sent' ? ['box' => 'sent'] : []) + ($search !== '' ? ['q' => $search] : []), 'conversations');
    echo '</section>';
    ?>
</div>
<script>
    // Open New message straight away when a link chose the recipient (messages?to=…).
    (function () {
        var compose = document.querySelector('[data-open-compose] > summary');
        if (compose) window.addEventListener('load', function () { compose.click(); });
        // Clicking anywhere on a row opens that conversation.
        document.getElementById('messages-dashboard').addEventListener('click', function (event) {
            var row = event.target.closest('tbody tr');
            var link = row && row.querySelector('a[href^="message?"]');
            if (link && !event.target.closest('a, button')) window.location = link.href;
        });
    }());
</script>
