<?php
/* HR requests (HR): what employees sent through Contact HR. One HR member accepts a request and from
   then on only they can open and work on it; they can pass it on. The HR Head and Office Head can open
   any request to reassign it or take it over. ?id=… opens one. See api/lib/hr-requests.php. */
$openId = (int) ($_GET['id'] ?? 0);
$supervisor = hr_request_supervises($user);

if ($openId):
    $request = hr_request_row($openId);
    $access = $request ? hr_request_access($request, $user) : '';
    if (!$request || $access === ''): ?>
        <div class="page-head"><div><h1>HR requests</h1></div></div>
        <p class="card web-message"><?= $request
            ? icon('lock', 15) . ' This request is being handled by ' . h(hr_request_handler_name(hr_request_assignee($request))) . '. Only they can open it. If it needs to move, ask them or the HR Head to pass it on.'
            : 'This request was not found.' ?> <a href="<?= h(page_url('hr-requests')) ?>">Back to HR requests</a></p>
        <?php return;
    endif;
    $name = hr_request_name($request);
    $own = hr_request_own($request, $user);
    $closed = $request['status'] === 'closed';
    $assignee = hr_request_assignee($request);
    ?>
    <div class="msg-page hr-request-page">
        <section class="card msg-chat">
            <header class="msg-chat-head">
                <a class="msg-back" href="<?= h(page_url('hr-requests')) ?>" title="Back to HR requests" aria-label="Back to HR requests"><?= icon('arrowLeft', 18) ?></a>
                <?= message_avatar($name, 'lg') ?>
                <div class="msg-chat-title">
                    <h1><?= h($request['subject']) ?></h1>
                    <p><?php if ($request['emp_id']): ?><a href="<?= h(page_url('pds', ['id' => $request['emp_id']])) ?>"><strong><?= h($name) ?></strong></a><?php else: ?><strong><?= h($name) ?></strong><?php endif; ?>
                        <?= $request['title'] ? ' · ' . h($request['title']) : '' ?> · <?= h(HR_REQUEST_TOPICS[$request['topic']] ?? 'Request') ?> · Sent <?= h((new DateTimeImmutable($request['created_at']))->format('M j, Y g:i A')) ?></p>
                    <p class="hr-request-handler"><?= icon('user', 13) ?> <?= $assignee === null ? 'Not accepted yet' : 'Handled by <strong>' . h($access === 'mine' ? 'you' : hr_request_handler_name($assignee)) . '</strong>' ?></p>
                </div>
                <div class="hr-request-head-actions">
                    <?= hr_request_status_badge($request['status']) ?>
                    <?php if ($access === 'open' && !$own) action_button('hrrequest.accept', 'Accept request', ['id' => $openId]); ?>
                    <?php if ($access === 'mine'):
                        if ($closed) confirm_action('hrrequest.reopen', 'Reopen', 'Reopen this request? It goes back to Waiting for HR.', ['id' => $openId]);
                        else confirm_action('hrrequest.close', 'Mark as resolved', 'Mark this request as resolved? ' . $name . ' can still send a new one.', ['id' => $openId]);
                        hr_request_transfer_form($request, $user, 'Pass on');
                    elseif ($supervisor && !$own):
                        hr_request_transfer_form($request, $user, $access === 'open' ? 'Assign to…' : 'Reassign or take over');
                    endif; ?>
                </div>
            </header>
            <?php hr_request_correction_panel($request, $user, true, $access, $own); ?>
            <?php hr_request_thread($request, hr_request_messages($openId), $user, true); ?>
            <?php if ($own): ?>
                <p class="msg-closed">This is your own request. Someone else in HR handles it.</p>
            <?php elseif ($access === 'open'): ?>
                <p class="msg-closed">Accept this request to reply. Once you accept it, only you can open it and work on it<?= $supervisor ? '' : ' (the HR Head can still reassign it)' ?>.</p>
            <?php elseif ($access === 'supervise'): ?>
                <p class="msg-closed">Being handled by <?= h(hr_request_handler_name($assignee)) ?>. You can read it and reassign it or take it over, but only the person handling it replies.</p>
            <?php else: hr_request_composer($openId, 'Reply to ' . $name . '…' . ($closed ? ' (replying reopens it)' : '')); endif; ?>
        </section>
    </div>
    <?php hr_request_script();
    return;
endif;

$me = (int) $user['id'];
$tabs = ['new' => 'New', 'mine' => 'Mine', 'open' => 'All open', 'closed' => 'Resolved', 'all' => 'All'];
$tab = (string) ($_GET['status'] ?? 'new');
if (!isset($tabs[$tab])) $tab = 'new';
$topic = (string) ($_GET['topic'] ?? '');
if (!isset(HR_REQUEST_TOPICS[$topic])) $topic = '';
$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$all = hr_requests_for_staff($topic, $search);
$inTab = function (array $r, string $tab) use ($me): bool {
    $assignee = hr_request_assignee($r);
    switch ($tab) {
        case 'new': return $r['status'] !== 'closed' && $assignee === null;
        case 'mine': return $r['status'] !== 'closed' && $assignee === $me;
        case 'open': return $r['status'] !== 'closed';
        case 'closed': return $r['status'] === 'closed';
    }
    return true;
};
$rows = array_values(array_filter($all, function ($r) use ($inTab, $tab) { return $inTab($r, $tab); }));
$counts = [
    'new' => count(array_filter($all, function ($r) use ($inTab, $user) { return $inTab($r, 'new') && (!hr_request_own($r, $user) || hr_request_own_decision($r, $user)); })),
    'mine' => count(array_filter($all, function ($r) use ($inTab) { return $inTab($r, 'mine') && $r['status'] === 'open'; })),
];
$list = paginate($rows, 'p', 10);
$filters = array_filter(['status' => $tab === 'new' ? '' : $tab, 'topic' => $topic, 'q' => $search]);
?>
<div class="page-head">
    <div><h1>HR requests</h1><p>Questions and requests employees sent through Contact HR. Accept one to work on it: from then on only you can open it, until you pass it on. The employee always just sees “HR”.</p></div>
</div>
<section class="card web-directory hr-requests-card">
    <nav class="msg-tabs hr-request-tabs" aria-label="Requests">
        <?php foreach ($tabs as $key => $label): ?>
            <a href="<?= h(page_url('hr-requests', array_filter(['status' => $key === 'new' ? '' : $key, 'topic' => $topic, 'q' => $search]))) ?>"<?= $key === $tab ? ' class="active" aria-current="page"' : '' ?>><?= h($label) ?><?= !empty($counts[$key]) ? '<span class="msg-pill">' . $counts[$key] . '</span>' : '' ?></a>
        <?php endforeach; ?>
    </nav>
    <form class="card-body toolbar" method="get" action="<?= h(page_url('hr-requests')) ?>" data-live-search=".hr-request-tabs, #hr-request-results">
        <?php if ($tab !== 'new'): ?><input type="hidden" name="status" value="<?= h($tab) ?>"><?php endif; ?>
        <input class="input grow" type="search" name="q" value="<?= h($search) ?>" placeholder="Search by employee name" aria-label="Search by employee name">
        <select class="input" name="topic" aria-label="Topic">
            <?php foreach (['' => 'All topics'] + HR_REQUEST_TOPICS as $value => $label): ?>
                <option value="<?= h($value) ?>"<?= $value === $topic ? ' selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>
        <noscript><button class="btn">Filter</button></noscript>
        <a class="btn ghost" data-live-clear href="<?= h(page_url('hr-requests', $tab === 'new' ? [] : ['status' => $tab])) ?>"<?= $topic === '' && $search === '' ? ' hidden' : '' ?>>Clear filters</a>
    </form>
    <div id="hr-request-results">
    <div class="table-wrap">
        <table class="data">
            <thead><tr><th scope="col">Employee</th><th scope="col">Request</th><th scope="col">Handled by</th><th scope="col">Status</th><th scope="col">Last update</th><th scope="col" class="num" aria-label="Open"></th></tr></thead>
            <tbody>
            <?php foreach ($list['rows'] as $r):
                $name = hr_request_name($r);
                $access = hr_request_access($r, $user);
                $assignee = hr_request_assignee($r);
                $url = page_url('hr-requests', ['id' => $r['id']]);
                $own = hr_request_own($r, $user); ?>
                <tr class="<?= $access !== '' ? 'hr-request-row' : 'hr-request-locked' ?>"<?= $access !== '' ? ' data-href="' . h($url) . '"' : '' ?>>
                    <td><div class="who"><?= person_avatar($name) ?><span><strong><?= h($name) ?></strong><small><?= h($own ? 'Your own request' : (string) $r['title']) ?></small></span></div></td>
                    <td><?php if ($access !== ''): ?><a class="hr-request-link" href="<?= h($url) ?>"><strong><?= h($r['subject']) ?></strong></a><?php else: ?><strong><?= h($r['subject']) ?></strong><?php endif; ?>
                        <span class="sub"><?= h(HR_REQUEST_TOPICS[$r['topic']] ?? 'Request') ?></span></td>
                    <td><?= $assignee === null ? '<span class="badge plain">Not accepted</span>' : ($assignee === $me ? '<strong>You</strong>' : h(hr_request_handler_name($assignee))) ?></td>
                    <td><?= hr_request_status_badge($r['status']) ?></td>
                    <td><?= h((new DateTimeImmutable($r['updated_at']))->format('M j, Y g:i A')) ?></td>
                    <td class="num"><?php if ($access === 'open' && !$own): ?><a class="btn sm primary" href="<?= h($url) ?>" title="Read it and accept it">View</a>
                        <?php elseif ($access !== ''): ?><a class="btn sm" href="<?= h($url) ?>"><?= $access === 'supervise' ? 'View' : 'Open' ?></a>
                        <?php else: ?><span class="muted hr-request-lock" title="Only <?= h(hr_request_handler_name($assignee)) ?> can open it"><?= icon('lock', 14) ?> Locked</span><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$list['rows']): ?>
                <tr><td colspan="6"><?= $topic !== '' || $search !== '' ? 'No requests match these filters.' : ['new' => 'No new requests. Everything has been accepted.', 'mine' => 'You have no open requests.', 'open' => 'No open requests.', 'closed' => 'No resolved requests yet.', 'all' => 'No requests yet.'][$tab] ?></td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php pagination($list, 'hr-requests', $filters, 'requests'); ?>
    </div>
</section>
<script>
    // Clicking anywhere on a row opens that request (rows someone else handles stay locked).
    document.querySelector('.hr-requests-card').addEventListener('click', function (event) {
        var row = event.target.closest('tr[data-href]');
        if (row && !event.target.closest('a, button, input, select')) window.location = row.dataset.href;
    });
</script>
