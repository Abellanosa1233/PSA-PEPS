<?php
/* Contact HR (employee): send a request to the whole HR team and follow the replies.
   ?id=… opens one request as a conversation; ?topic=… preselects the topic (e.g. from My profile).
   See api/lib/hr-requests.php. */
$meId = (int) $user['id'];
$openId = (int) ($_GET['id'] ?? 0);

if ($openId):
    $request = hr_request_for($user, $openId);
    if (!$request): ?>
        <div class="page-head"><div><h1>Contact HR</h1></div></div>
        <p class="card web-message">This request was not found. <a href="<?= h(page_url('contact-hr')) ?>">Back to Contact HR</a></p>
        <?php return;
    endif;
    hr_request_mark_seen($openId);
    $closed = $request['status'] === 'closed';
    ?>
    <div class="employee-dashboard msg-page hr-request-page">
        <section class="card msg-chat">
            <header class="msg-chat-head">
                <a class="msg-back" href="<?= h(page_url('contact-hr')) ?>" title="Back to Contact HR" aria-label="Back to Contact HR"><?= icon('arrowLeft', 18) ?></a>
                <div class="msg-chat-title">
                    <h1><?= h($request['subject']) ?></h1>
                    <p><strong><?= h(HR_REQUEST_TOPICS[$request['topic']] ?? 'Request') ?></strong> · Sent <?= h((new DateTimeImmutable($request['created_at']))->format('M j, Y')) ?></p>
                </div>
                <div class="hr-request-head-actions">
                    <?= hr_request_status_badge($request['status']) ?>
                    <?php if (!$closed) confirm_action('hrrequest.close', 'Mark as resolved', 'Mark this request as resolved? You can send a new request anytime.', ['id' => $openId]); ?>
                </div>
            </header>
            <?php hr_request_correction_panel($request, $user, false); ?>
            <?php hr_request_thread($request, hr_request_messages($openId, false), $user, false); ?>
            <?php if ($closed): ?>
                <p class="msg-closed">This request is resolved. <a href="<?= h(page_url('contact-hr')) ?>">Send a new request</a> if you need more help.</p>
            <?php else: hr_request_composer($openId, 'Add more details for HR…'); endif; ?>
        </section>
    </div>
    <?php hr_request_script();
    return;
endif;

$requests = hr_requests_of_user($meId);
$list = paginate($requests, 'p', 10);
$draft = ($formError['shared']['action'] ?? '') === 'hrrequest.send' ? (array) $formError['shared']['values'] : [];
$topic = (string) ($draft['topic'] ?? ($_GET['topic'] ?? ''));
if (!isset(HR_REQUEST_TOPICS[$topic])) $topic = '';
?>
<div class="employee-dashboard hr-contact">
    <div class="page-head">
        <div><h1>Contact HR</h1><p>Ask the HR team about your records, leave, attendance or documents. A member of HR takes your request and follows it through; their reply shows up here and in your email.</p></div>
    </div>
    <div class="hr-contact-grid">
        <section class="card web-card hr-contact-form">
            <h2>New request</h2>
            <?php post_form('hrrequest.send', ['_shared_form' => 'hrrequest.send'], false, 'multipart/form-data'); ?>
                <?php choice('topic', 'What is it about?', ['' => 'Choose a topic'] + HR_REQUEST_TOPICS, $topic); ?>
                <?php field('subject', 'Subject', $draft['subject'] ?? mb_substr(is_string($_GET['subject'] ?? null) ? $_GET['subject'] : '', 0, 160), 'text', true, '', ['maxlength' => '160', 'placeholder' => 'e.g. Change of my job title']); ?>
                <label class="field full"><span>Message</span><textarea class="input" name="body" rows="6" maxlength="5000" required placeholder="Tell HR what you need. Include dates or details that help them answer."><?= h($draft['body'] ?? '') ?></textarea></label>
                <label class="field full"><span>Attachment (optional)</span>
                    <input class="input" type="file" name="attachment" accept=".pdf,.jpg,.jpeg,.png,.docx,.doc,.xlsx,.xls">
                    <small class="hint">PDF, JPG, PNG, Word or Excel, up to <?= MESSAGE_ATTACHMENT_MAX_MB ?> MB.</small>
                </label>
                <p class="hint full">Goes to the HR team: the HR Head and Admin / HR.</p>
            <?php end_form('Send to HR'); ?>
        </section>

        <section class="card hr-contact-list">
            <div class="card-head"><h3>Your requests</h3><p><?= count($requests) ?> in total</p></div>
            <?php if (!$list['rows']): ?>
                <div class="msg-empty">
                    <span class="msg-empty-icon"><?= icon('inbox', 28) ?></span>
                    <strong>No requests yet</strong>
                    <p>Requests you send to HR, and their replies, show up here.</p>
                </div>
            <?php else: ?>
                <ul class="hr-request-list">
                    <?php foreach ($list['rows'] as $r): $unseen = (int) $r['unseen'] === 1; ?>
                        <li class="<?= $unseen ? 'is-unread' : '' ?>">
                            <a href="<?= h(page_url('contact-hr', ['id' => $r['id']])) ?>">
                                <span class="hr-request-list-main">
                                    <strong><?= h($r['subject']) ?></strong>
                                    <small><?= h(HR_REQUEST_TOPICS[$r['topic']] ?? 'Request') ?> · <?= h(message_when((string) ($r['last_at'] ?: $r['created_at']))) ?></small>
                                </span>
                                <?php if ($unseen): ?><span class="msg-pill">New reply</span><?php endif; ?>
                                <?= hr_request_status_badge($r['status']) ?>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php pagination($list, 'contact-hr', [], 'requests'); ?>
        </section>
    </div>
</div>
