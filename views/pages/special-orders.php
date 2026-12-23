<?php
/* Special Orders, laid out like COE requests, for HR and employees alike: "Open requests" and an
   "Archive" (signed or declined SOs); clicking a request opens its details.
   - Employees: their own requests: the request form, then the SO/RTA itself (Fill in the SO), which goes to the Secretary.
     They can edit both, or cancel, until the Secretary approves it for printing.
   - The Secretary: review (Edit SO, Return to employee, Approve for printing), Print, Send signed copy.
   All features of the original page are kept: stage filters, SO No., group participants, email status.
   The previous version of this page is kept in special-orders-v1.php: open special-orders?view=classic. */
if (($_GET['view'] ?? '') === 'classic') {
    require __DIR__ . '/special-orders-v1.php';
    return;
}
$isAdmin = is_admin($user);
$viewOnly = document_view_only($user); // HR Head and Admin / HR: no Edit, Prepare or SO numbering
$me = $isAdmin ? 0 : (int) $user['employeeId'];
$people = array_column($state['employees'], null, 'id');
if (!$isAdmin) {
    // An employee's state only holds their team; the people on their SOs can be anyone in the office (names only).
    foreach (q('SELECT id, first_name, last_name FROM employees')->fetchAll() as $row) {
        if (!isset($people[(int) $row['id']])) $people[(int) $row['id']] = ['firstName' => $row['first_name'], 'lastName' => $row['last_name']];
    }
}
$allOrders = array_values(array_filter($state['employeeRequests'], function ($r) { return $r['type'] === 'special_order'; }));
$groups = [];
foreach ($allOrders as $r) $groups[$r['docId']][] = $r;
$nameOf = function (int $empId) use ($people) { return isset($people[$empId]) ? employee_name($people[$empId]) : 'Former employee'; };
$fmt = function (?string $date) { return $date ? (new DateTimeImmutable($date))->format('M j, Y') : '—'; };

$archive = ($_GET['archive'] ?? '') === '1';
$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
// HR: one row per SO (participants are listed inside it). Employees: their own requests.
$orders = array_values(array_filter($allOrders, function ($r) use ($isAdmin, $me, $archive) {
    if ($isAdmin ? $r['groupId'] !== null : $r['empId'] !== $me) return false;
    return in_array(special_order_stage($r), ['signed', 'declined'], true) === $archive;
}));
// The original stage filters, inside each tab: Open = SO to fill in / For review / Returned / For CSS signature; Archive = Signed / Declined.
$stages = $archive ? ['' => 'All', 'signed' => 'Signed', 'declined' => 'Declined'] : ['' => 'All open', 'requested' => 'SO to fill in', 'for_review' => 'For review', 'returned' => 'Returned', 'for_signature' => 'For CSS signature'];
$counts = ['' => count($orders)];
foreach ($orders as $o) { $s = special_order_stage($o); $counts[$s] = ($counts[$s] ?? 0) + 1; }
$stage = is_string($_GET['stage'] ?? null) && array_key_exists($_GET['stage'], $stages) ? $_GET['stage'] : '';
if ($stage !== '') $orders = array_values(array_filter($orders, function ($o) use ($stage) { return special_order_stage($o) === $stage; }));
// Newest first: open ones by when they were filed (as loaded), the archive by when each was signed or declined.
if ($archive) usort($orders, function ($a, $b) { return [$b['signedAt'] ?: $b['decidedAt'] ?: $b['createdAt'], $b['id']] <=> [$a['signedAt'] ?: $a['decidedAt'] ?: $a['createdAt'], $a['id']]; });
$listQuery = ($archive ? ['archive' => 1] : []) + ($stage !== '' ? ['stage' => $stage] : []) + ($search !== '' ? ['q' => $search] : []);
if ($search !== '') {
    $orders = array_values(array_filter($orders, function ($o) use ($search, $groups, $nameOf, $isAdmin) {
        if (!$isAdmin) { // their own orders: there is no name to search, so the activity, venue or number
            return mb_stripos($o['purpose'] . ' ' . $o['destination'] . ' ' . special_order_plain_text((string) $o['soNumber']), $search) !== false;
        }
        foreach ($groups[$o['docId']] ?? [$o] as $m) if (mb_stripos($nameOf($m['empId']), $search) !== false) return true;
        return false;
    }));
}
// A notification's link (special_order_link): ?open=<request id> shows that SO's details, on its page of the list.
$openIndex = null;
$openId = (int) ($_GET['open'] ?? 0);
if ($openId) {
    foreach ($orders as $i => $o) {
        if ((int) $o['id'] === $openId || (int) $o['docId'] === $openId) { $_GET['p'] = (string) (intdiv($i, 10) + 1); $openIndex = $i % 10; break; }
    }
}
$pageRows = paginate($orders, 'p', 10);
$rows = $pageRows['rows'];
$revisions = $isAdmin ? special_order_revisions(array_column($rows, 'docId')) : []; // each SO's saved versions (special_order_record_revision)
$editFields = function (array $o) {
    field('purpose', 'Activity', $o['purpose'], 'text', true, '', ['maxlength' => '160']);
    field('destination', 'Venue', $o['destination'], 'text', false, '', ['maxlength' => '160']);
    field('start', 'Start date', $o['start'], 'date');
    field('end', 'End date (if more than one day)', $o['end'] ?? '', 'date', false);
    field('details', 'Notes', $o['details'], 'text', false, '', ['maxlength' => '1000']);
};
$steps = [
    ['Request'],
    ['Fill in the SO'],
    ['Secretary’s review'],
    ['Signed & emailed'],
    ['On the calendar'],
];
?>
<div class="employee-dashboard<?= $isAdmin ? ' so-admin' : '' ?>" id="so-requests-dashboard" data-scan-dashboard>
    <div class="page-head">
        <div><h1>Special Orders</h1><p><?= $isAdmin
            ? ($viewOnly !== '' ? 'View employee requests, their SO/RTA and the signed copies.' : 'Review the SOs employees fill in, print them for the CSS’s signature and send the signed copy.')
            : 'Request a Special Order and fill it in. The Secretary reviews it, has it signed and sends you the signed copy.' ?></p></div>
        <?php if ($isAdmin && $viewOnly === ''):
            // SO numbering (act_special_order_numbering): continue after SOs already issued outside the system.
            $thisYear = (int) date('Y');
            $startAt = settings()['soNumberStart'] ?? [];
            $numberingYear = (string) ((int) date('n') === 12 ? $thisYear + 1 : $thisYear); // in December, set up next year ?>
            <div class="actions">
                <details class="form-disclosure" data-form-dialog="form"><summary class="btn"><?= icon('settings', 14) ?> SO numbering</summary>
                    <?php post_form('specialorder.numbering', []); ?>
                        <p class="hint full">Next SO number: <?php foreach ([$thisYear, $thisYear + 1] as $y): ?><strong><?= h(special_order_next_number(0, (string) $y)) ?></strong><?= $y === $thisYear ? ' this year, ' : ' next year.' ?><?php endforeach; ?>
                            If the office already issued SOs outside the system, set where the numbering continues so it doesn’t start again at 0001. It can’t go below a number the system already gave.</p>
                        <?php choice('year', 'Year', [(string) $thisYear => (string) $thisYear, (string) ($thisYear + 1) => (string) ($thisYear + 1)], $numberingYear); ?>
                        <?php field('start', 'Next SO number', (string) ($startAt[$numberingYear] ?? ''), 'number', false, '', ['placeholder' => 'e.g. 15 for ' . $numberingYear . '-0015', 'inputmode' => 'numeric']); ?>
                        <p class="hint full">For example, if 2027-0001 to 2027-0014 were made on paper, enter 15. Leave blank to start at 0001.</p>
                    <?php end_form('Save numbering'); ?>
                </details>
            </div>
        <?php endif; ?>
        <?php if (!$isAdmin): ?>
            <div class="actions">
                <?php if (isset($people[$me]['type']) && !special_order_type_allowed($people[$me])): // Job Order: special_order_type_allowed ?>
                    <span class="muted">Only <?= h(special_order_types_text()) ?> employees can request a Special Order.</span>
                <?php else: ?>
                    <a class="btn primary" href="<?= h(page_url('special-order-request')) ?>">Request Special Order</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
    <nav class="toolbar" aria-label="Special Order sections">
        <a class="btn<?= !$archive ? ' primary' : '' ?>" href="<?= h(page_url('special-orders')) ?>"<?= !$archive ? ' aria-current="page"' : '' ?>>Open requests</a>
        <a class="btn<?= $archive ? ' primary' : '' ?>" href="<?= h(page_url('special-orders', ['archive' => 1])) ?>"<?= $archive ? ' aria-current="page"' : '' ?>>Archive</a>
        <span class="so-stage-filters" aria-label="Filter by stage">
            <span class="so-stage-label"><?= $archive ? 'Status' : 'Stage' ?></span>
            <?php foreach ($stages as $value => $label): ?>
                <a class="chip-btn<?= $value === $stage ? ' on' : '' ?>" href="<?= h(page_url('special-orders', ($archive ? ['archive' => 1] : []) + ($value !== '' ? ['stage' => $value] : []))) ?>"><?= h($label) ?> <span class="n"><?= $counts[$value] ?? 0 ?></span></a>
            <?php endforeach; ?>
        </span>
    </nav>
    <form class="toolbar" method="get" action="<?= h(page_url('special-orders')) ?>" data-live-search="#so-requests-dashboard > .web-card, #so-dialogs">
        <?php if ($archive): ?><input type="hidden" name="archive" value="1"><?php endif; ?>
        <?php if ($stage !== ''): ?><input type="hidden" name="stage" value="<?= h($stage) ?>"><?php endif; ?>
        <input class="input grow" name="q" type="search" value="<?= h($search) ?>" placeholder="<?= $isAdmin ? 'Search by employee name' : 'Search activity or SO number' ?>" aria-label="Search">
        <noscript><button type="submit" class="btn">Search</button></noscript>
    </form>
    <?php
    card($archive ? 'Archived Special Orders' : ($isAdmin ? 'Special Order requests' : 'My Special Order requests'));
    $headers = $isAdmin ? ['Employee', 'SO No.', 'Activity', 'Dates', $archive ? 'Signed' : 'Submitted', 'Filed by', 'Current stage'] : ['Activity', 'SO No.', 'Venue', 'Dates', $archive ? 'Signed' : 'Submitted', 'Filed by', 'Current stage'];
    web_table($headers, array_map(function ($o, $index) use ($groups, $nameOf, $fmt, $archive, $isAdmin, $viewOnly) {
        $members = $groups[$o['docId']] ?? [$o];
        $label = $isAdmin ? (count($members) > 1 ? $nameOf($o['empId']) . ' +' . (count($members) - 1) : $nameOf($o['empId'])) : $o['purpose'];
        $open = function () use ($label, $index, $members, $nameOf, $isAdmin) {
            echo '<button class="btn sm" type="button" data-so-details="so-details-' . $index . '" aria-haspopup="dialog">' . h($label) . '</button>';
            // As in the original list: a group SO shows who is on it.
            if ($isAdmin && count($members) > 1) echo '<span class="sub">' . h(count($members) . ' participants: ' . implode(', ', array_slice(array_map(function ($m) use ($nameOf) { return $nameOf($m['empId']); }, $members), 0, 4)) . (count($members) > 4 ? ' +' . (count($members) - 4) . ' more' : '')) . '</span>';
        };
        $when = $archive ? $fmt($o['signedAt'] ?: $o['decidedAt']) : $fmt($o['createdAt']);
        $status = function () use ($o, $members, $isAdmin, $viewOnly) {
            $stage = special_order_stage($o);
            special_order_stage_badge($stage);
            if ($stage === 'signed') {
                $emailed = count(array_filter($members, function ($m) { return !empty($m['emailedAt']); }));
                $errors = array_values(array_filter(array_column($members, 'emailError')));
                if ($isAdmin) echo '<span class="sub">' . ($emailed === count($members) ? 'Emailed' . (count($members) > 1 ? ' to all ' . count($members) : '') : 'Emailed to ' . $emailed . ' of ' . count($members) . ($errors ? ' · ' . h($errors[0]) : '')) . '</span>';
                else echo '<span class="sub">' . ($o['emailedAt'] ? 'Emailed ' . h(substr($o['emailedAt'], 0, 16)) : 'Not emailed yet') . '</span>';
                echo '<span class="sub">' . (!empty($o['calendarAdded']) ? 'Added to calendar' : 'Calendar update pending') . '</span>';
            } elseif ($stage === 'for_signature') {
                echo '<span class="sub">' . ($isAdmin && $viewOnly === '' ? 'Reviewed; print it for the CSS to sign' : 'Reviewed; waiting for the CSS’s signature') . '</span>';
            } elseif ($stage === 'for_review') {
                echo '<span class="sub">' . ($o['submittedAt'] ? 'Sent ' . h((new DateTimeImmutable($o['submittedAt']))->format('M j, g:i A')) : 'Waiting for the Secretary') . '</span>';
            } elseif ($stage === 'returned') {
                echo '<span class="sub">' . h(mb_strimwidth($o['returnNote'], 0, 80, '…')) . '</span>';
            } elseif ($stage === 'requested') {
                if ($o['status'] === 'approved') {
                    echo '<span class="sub">Accepted by ' . h($o['decisionRole'] === 'hr_admin' ? 'HR' : 'supervisor') . ($o['decidedBy'] ? ' · ' . h($o['decidedBy']) : '') . '</span>';
                }
                echo '<span class="sub">' . ($isAdmin ? 'The employee fills in the SO next' : 'Next: fill in the SO') . '</span>';
            }
        };
        $number = special_order_plain_text((string) $o['soNumber']) ?: '—'; // the editor stores it as formatted text
        $filedBy = function () use ($o) { echo request_actor_cell($o['filedBy'] ?? 'Not recorded'); };
        return $isAdmin
            ? [$open, $number, $o['purpose'], special_order_dates($o['start'], $o['end']), $when, $filedBy, $status]
            : [$open, $number, $o['destination'] ?: '—', special_order_dates($o['start'], $o['end']), $when, $filedBy, $status];
    }, $rows, array_keys($rows)));
    pagination($pageRows, 'special-orders', $listQuery, 'requests');
    echo '</section>';
    ?>
    <div id="so-dialogs">
    <?php foreach ($rows as $index => $o):
        $stage = special_order_stage($o);
        $members = $groups[$o['docId']] ?? [$o];
        $emailed = count(array_filter($members, function ($m) { return !empty($m['emailedAt']); }));
        $emailComplete = $emailed === count($members);
        $calendarAdded = !empty($o['calendarAdded']);
        $stepComplete = [
            $stage !== 'declined',
            in_array($stage, ['for_review', 'for_signature', 'signed'], true),
            in_array($stage, ['for_signature', 'signed'], true),
            $stage === 'signed' && $emailComplete,
            $calendarAdded,
        ];
        $activeStep = null;
        if ($stage !== 'declined') {
            foreach ($stepComplete as $stepIndex => $isComplete) {
                if (!$isComplete) { $activeStep = $stepIndex; break; }
            }
        }
        $stepDescriptions = [
            $stage === 'declined' ? 'Request declined.' : 'Submitted ' . $fmt($o['createdAt']) . '.',
            $stage === 'declined' ? 'Not started.' : ($stage === 'returned' ? 'Returned ' . $fmt($o['returnedAt']) . ' to fix.' : ($stepComplete[1] ? 'Filled in ' . $fmt($o['submittedAt'] ?: $o['generatedAt']) . '.' : 'The employee fills in the SO/RTA.')),
            $stage === 'declined' ? 'Not started.' : ($stepComplete[2] ? 'Approved ' . $fmt($o['reviewedAt']) . ($o['reviewedBy'] !== '' ? ' by ' . $o['reviewedBy'] : '') . '.' : ($stage === 'for_review' ? 'The Secretary checks it.' : 'Starts once the SO is filled in.')),
            $stage === 'declined' ? 'Not started.' : ($stage === 'signed'
                ? ($emailComplete ? 'Signed copy emailed to all participants.' : 'Signed; email pending for ' . (count($members) - $emailed) . ' participant(s).')
                : ($stepComplete[2] ? 'For the Secretary to print and the CSS to sign.' : 'Starts after the review.')),
            $stage === 'declined' ? 'Not started.' : ($calendarAdded ? 'Added to the calendar.' : ($stage === 'signed' && $emailComplete ? 'Calendar update pending.' : 'Added after the signed copy is uploaded.')),
        ];
        $errors = array_values(array_filter(array_column($members, 'emailError')));
        // The Secretary can correct a Special Order until it's signed, the employees on it until the Secretary approves it (a group
        // SO's details are shared by everyone on it).
        $editable = !in_array($stage, $isAdmin ? ['signed', 'declined'] : ['for_signature', 'signed', 'declined'], true);
        $isLead = $o['docId'] === $o['id'];
        $canReview = $isAdmin && $viewOnly === '' && in_array($stage, ['for_review', 'returned'], true);
        $canSend = $stage === 'for_signature' && $isAdmin && $viewOnly === ''; // the Secretary, or a role that stands in (signed_copy_refusal)
        ?>
        <dialog class="modal sign-out-dialog wide" id="so-details-<?= $index ?>" aria-labelledby="so-details-title-<?= $index ?>">
            <div class="modal-head">
                <h2 id="so-details-title-<?= $index ?>">Special Order request</h2>
                <form method="dialog"><button class="icon-btn" type="submit" aria-label="Close"><?= icon('x', 16) ?></button></form>
            </div>
            <div class="modal-body coe-request-details">
                <p class="coe-request-person"><strong><?= h(mb_strtoupper($nameOf($o['empId']), 'UTF-8')) ?></strong> <?php special_order_stage_badge($stage); ?></p>
                <div class="so-request-facts">
                    <?php if ($o['soNumber']): ?><span><strong>SO No.</strong><span><?= h(special_order_plain_text((string) $o['soNumber'])) ?></span></span><?php endif; ?>
                    <span><strong>Activity</strong><span><?= h($o['purpose']) ?></span></span>
                    <?php if ($o['destination']): ?><span><strong>Venue</strong><span><?= h($o['destination']) ?></span></span><?php endif; ?>
                    <span><strong>Dates</strong><span><?= h(special_order_dates($o['start'], $o['end'])) ?></span></span>
                    <span><strong>Submitted</strong><span><?= h($fmt($o['createdAt'])) ?></span></span>
                    <span><strong>Filed by</strong><span><?= h($o['filedBy'] ?? 'Not recorded') ?></span></span>
                    <?php if (!in_array($stage, ['requested', 'declined'], true) && ($o['preparedBy'] ?? $o['decidedBy'])): ?>
                        <?php // Filling in or reviewing the SO isn't its approval: that's the CSS's signature on the printed copy. ?>
                        <span><strong>Filled in by</strong><span><?= h((string) ($o['preparedBy'] ?? $o['decidedBy'])) ?></span></span>
                    <?php elseif ($o['decisionRole'] && $stage !== 'declined'): ?>
                        <span><strong>Accepted by</strong><span><?= h(($o['decisionRole'] === 'hr_admin' ? 'HR' : 'Supervisor') . ($o['decidedBy'] ? ' · ' . $o['decidedBy'] : '')) ?></span></span>
                    <?php elseif ($stage === 'declined'): ?>
                        <span><strong>Declined by</strong><span><?= h(($o['decisionRole'] === 'supervisor' ? 'Supervisor' : 'HR') . ($o['decidedBy'] ? ' · ' . $o['decidedBy'] : '')) ?></span></span>
                    <?php endif; ?>
                    <?php if ($o['details']): ?><span class="so-fact-wide"><strong>Notes</strong><span><?= h($o['details']) ?></span></span><?php endif; ?>
                    <?php // Before the SO is generated, the persons are the ones listed on the request form.
                    if ($stage === 'requested' && $o['docId'] === $o['id']) {
                        $persons = array_values(array_unique(array_merge([(int) $o['empId']], array_map('intval', (array) ($o['soMeta']['proposedParticipants'] ?? [])))));
                    } elseif (!$isAdmin) { // other participants' rows aren't in an employee's state
                        $persons = array_map('intval', q("SELECT emp_id FROM employee_requests WHERE (id = ? OR so_group_id = ?) AND request_type = 'special_order' ORDER BY id", [$o['docId'], $o['docId']])->fetchAll(PDO::FETCH_COLUMN));
                    } else {
                        $persons = array_column($members, 'empId');
                    }
                    if (count($persons) > 1 || $isAdmin): ?>
                        <span class="so-fact-wide"><strong>Name/s of person/s</strong><span><?= h(implode(', ', array_map($nameOf, $persons))) ?></span></span>
                    <?php endif; ?>
                </div>
                <?php if ($stage === 'declined'): ?>
                    <p class="so-progress-notice">This request was declined; the remaining steps were not started.</p>
                <?php endif; ?>
                <ol class="so-request-progress" aria-label="Progress for this Special Order">
                    <?php foreach ($steps as $stepIndex => [$stepTitle]):
                        $stepClass = $stage === 'declined'
                            ? ($stepIndex === 0 ? 'is-declined' : 'is-paused')
                            : ($stepComplete[$stepIndex] ? 'is-complete' : ($activeStep === $stepIndex ? 'is-current' : 'is-upcoming'));
                        $stepMarker = $stage === 'declined'
                            ? ($stepIndex === 0 ? '!' : '-')
                            : ($stepComplete[$stepIndex] ? '✓' : (string) ($stepIndex + 1));
                    ?>
                        <li class="<?= h($stepClass) ?>"<?= $activeStep === $stepIndex ? ' aria-current="step"' : '' ?>>
                            <span class="so-progress-marker" aria-hidden="true"><?= h($stepMarker) ?></span>
                            <span><strong><?= h($stepTitle) ?></strong><small><?= h($stepDescriptions[$stepIndex]) ?></small></span>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <?php if ($stage === 'signed'): ?>
                    <span class="muted"><?= $isAdmin
                        ? ($emailed === count($members) ? 'Signed copy emailed to ' . (count($members) === 1 ? 'the participant' : 'all ' . count($members) . ' participants') . '.' : 'Emailed to ' . $emailed . ' of ' . count($members) . ($errors ? ' · ' . h($errors[0]) : ''))
                        : ($o['emailedAt'] ? 'The signed copy was emailed to you.' : 'The signed copy is ready to view.') ?></span>
                <?php elseif (!$isAdmin && $stage === 'for_signature'): ?>
                    <span class="muted">The Secretary checked your Special Order and prints it for the CSS to sign. Once it’s signed, the Secretary sends the signed copy and you get it by email. If something needs changing, ask the Secretary to return it to you.</span>
                <?php elseif (!$isAdmin && $stage === 'for_review'): ?>
                    <span class="muted">Sent to the Secretary for review. You can still correct it until it’s approved for printing.</span>
                <?php elseif (!$isAdmin && $stage === 'requested' && $isLead): ?>
                    <span class="muted">Next, choose Fill in the SO: check the document and send it to the Secretary.</span>
                <?php elseif ($isAdmin && $stage === 'requested'): ?>
                    <span class="muted">The employee hasn’t filled in the SO yet.<?= $viewOnly === '' ? ' You can also prepare it for them (Prepare SO).' : '' ?></span>
                <?php endif; ?>
                <?php if ($o['returnNote'] !== '' && in_array($stage, ['returned', 'for_review'], true)): ?>
                    <p class="signed-copy-reopened"><strong><?= $stage === 'returned' ? 'Returned on ' . h($fmt($o['returnedAt'])) . ', to fix' : 'Returned earlier, to fix' ?>:</strong> <?= h($o['returnNote']) ?></p>
                <?php endif; ?>

                <?php if ($isAdmin && !empty($revisions[$o['docId']])): $revs = $revisions[$o['docId']]; ?>
                    <details class="so-revisions">
                        <summary>Revision history <span class="pill"><?= count($revs) ?></span></summary>
                        <ol>
                            <?php foreach ($revs as $revIndex => $rev): ?>
                                <li>
                                    <div class="so-revision-head">
                                        <strong>Revision <?= (int) $rev['revision'] ?></strong>
                                        <?php if ($revIndex === 0): ?><span class="pill">Current</span><?php endif; ?>
                                        <span class="muted"><?= h(date('M j, Y g:i A', strtotime($rev['created_at']))) ?><?= $rev['user_name'] !== '' ? ' · ' . h($rev['user_name']) : '' ?> · <?= h(SO_REVISION_ACTIONS[$rev['action']] ?? $rev['action']) ?></span>
                                        <a class="link-btn" href="<?= h(page_url('special-order-print', $revIndex === 0 ? ['id' => $o['docId']] : ['id' => $o['docId'], 'rev' => (int) $rev['revision']])) ?>" target="_blank" rel="noopener">View</a>
                                    </div>
                                    <small><?= h($rev['changes']) ?></small>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    </details>
                <?php endif; ?>

                <?php if ($stage === 'for_signature') signed_copy_reopened_note((int) $o['docId']); ?>
                <?php if ($canSend): ?>
                    <div class="coe-upload-panel" id="so-send-<?= $index ?>" hidden>
                        <?php signed_copy_forms('specialorder.sign', ['id' => (int) $o['id']], (int) $o['id'], 'signedFile', 'application/pdf,.pdf,image/jpeg,image/png,.jpg,.jpeg,.png', 'Signed Special Order',
                            'PDF, JPG or PNG up to 5 MB. It’s stored here, emailed to ' . (count($persons) === 1 ? 'the participant' : 'all ' . count($persons) . ' participants') . ' and added to the calendar.'); ?>
                    </div>
                <?php endif; ?>

                <?php if (!$isAdmin && in_array($stage, ['requested', 'for_review', 'returned'], true) && $o['docId'] === $o['id'] && $o['empId'] === $me): ?>
                    <?php // The requester edits the whole request form (persons included); once the SO is filled in, people can only be added there. ?>
                    <a class="btn" href="<?= h(page_url('special-order-request', ['id' => $o['id']])) ?>">Edit request</a>
                <?php elseif ($editable && $viewOnly === ''): ?>
                    <details class="form-disclosure" data-so-edit>
                        <summary class="btn">Edit request</summary>
                        <?php
                        post_form('specialorder.update', ['id' => $o['docId']]);
                        echo '<div class="form-grid full">';
                        $editFields($o);
                        echo '</div>';
                        echo '<div class="so-edit-actions"><button class="btn" type="button" data-so-edit-close>Back to request</button><button class="btn primary" type="submit" hidden>Save corrections</button></div></form>';
                        ?>
                    </details>
                <?php endif; ?>
            </div>
            <?php if ($stage !== 'declined'): ?>
            <div class="modal-foot so-request-actions">
                <div class="so-request-doc-actions">
                    <?php if ($stage !== 'declined'): ?>
                        <a class="btn" href="<?= h(page_url('special-order-print', ['id' => $o['id'], 'form' => 'request'])) ?>" target="_blank" rel="noopener" title="The request on the office's paper form, to view or print">Request form</a>
                        <a class="btn<?= $isAdmin && $stage === 'for_signature' && $viewOnly === '' ? ' primary' : '' ?>" href="<?= h(page_url('special-order-print', ['id' => $o['id']])) ?>" target="_blank" rel="noopener" title="<?= h($isAdmin ? 'See the SO/RTA on paper' . ($stage === 'for_signature' ? ' and print it' : '') : 'See your Special Order on paper' . ($editable ? ' (draft until the Secretary approves it)' : '')) ?>"><?= $isAdmin && $stage === 'for_signature' && $viewOnly === '' ? 'Print SO' : 'Preview SO' ?></a>
                    <?php endif; ?>
                    <?php if ($stage === 'signed' && $o['hasSignedFile']): ?>
                        <a class="btn primary" href="<?= h(page_url('special-order-file', ['id' => $isAdmin ? $o['id'] : $o['docId']])) ?>" target="_blank" rel="noopener">View signed SO</a>
                    <?php endif; ?>
                </div>
                <div class="so-request-primary-actions">
                <?php if ($isAdmin): ?>
                    <?php if (in_array($stage, ['requested', 'for_review', 'returned'], true) && $o['status'] === 'pending' && decision_allowed((int) $o['empId'])) action_button('employee.request.decide', 'Decline', ['id' => $o['id'], 'status' => 'rejected']); ?>
                    <?php if ($editable && $viewOnly === ''): ?>
                        <a class="btn" href="<?= h(page_url('special-order-edit', ['id' => $o['id']])) ?>"><?= $stage === 'requested' ? 'Prepare SO' : 'Edit SO' ?></a>
                    <?php endif; ?>
                    <?php if ($viewOnly === '' && in_array($stage, ['for_review', 'for_signature'], true)): ?>
                        <details class="form-disclosure" data-form-dialog="confirm"><summary class="btn">Return to employee</summary>
                            <p>The employee gets it back with your note, fixes it and sends it again.<?= $stage === 'for_signature' ? ' Any copy already printed can no longer be used.' : '' ?></p>
                            <?php post_form('specialorder.return', ['id' => $o['id']]); ?>
                            <label class="field full"><span>What needs fixing? The employee will see this.</span><textarea class="input" name="note" rows="3" maxlength="500" required placeholder="e.g. Add the driver’s name"></textarea></label>
                            <?php end_form('Return to employee'); ?>
                        </details>
                    <?php endif; ?>
                    <?php if ($canReview) action_button('specialorder.review', 'Approve for printing', ['id' => $o['id'], 'revision' => (int) ($revisions[$o['docId']][0]['revision'] ?? 0)]); ?>
                    <?php if ($stage === 'signed'): ?>
                        <?php action_button('specialorder.email', $emailed === count($members) ? 'Resend email' : 'Send email', ['id' => $o['id']]); ?>
                        <?php if (can_reopen_signed_copy($user)) signed_copy_reopen_form((int) $o['id'], false); ?>
                    <?php endif; ?>
                <?php else: ?>
                    <?php if ($isLead && in_array($stage, ['requested', 'for_review', 'returned'], true) && $o['status'] === 'pending') confirm_action('employee.request.cancel', 'Cancel request', 'Cancel this Special Order request?', ['id' => $o['id'], 'empId' => $o['empId']]); ?>
                    <?php if ($editable && ($isLead || $stage !== 'requested')): ?>
                        <a class="btn primary" href="<?= h(page_url('special-order-edit', ['id' => $o['docId']])) ?>"><?= ['requested' => 'Fill in the SO', 'returned' => 'Fix the SO'][$stage] ?? 'Edit SO' ?></a>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($canSend): ?>
                    <button class="btn" type="button" data-so-send="so-send-<?= $index ?>" aria-controls="so-send-<?= $index ?>" aria-expanded="false">Send signed copy</button>
                <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </dialog>
    <?php endforeach; ?>
    </div>
</div>
<script>
    (function () {
        var dashboard = document.getElementById('so-requests-dashboard');
        dashboard.addEventListener('click', function (event) { // a click beside the dialog closes it
            if (event.target.matches('dialog[id^="so-details-"]')) event.target.close();
        });
        // Save corrections shows once something changed; listened for on the page, so it also works on searched rows.
        function updateSaveVisibility(event) {
            var form = event.target.closest('details[data-so-edit] form.web-fields');
            if (!form) return;
            form.querySelector('button[type="submit"]').hidden = !Array.from(form.elements).some(function (control) {
                if (!control.name || control.disabled || control.type === 'hidden') return false;
                if (control.type === 'checkbox' || control.type === 'radio') return control.checked !== control.defaultChecked;
                if (control.tagName === 'SELECT') {
                    return Array.from(control.options).some(function (option) { return option.selected !== option.defaultSelected; });
                }
                return control.value !== control.defaultValue;
            });
        }
        dashboard.addEventListener('input', updateSaveVisibility);
        dashboard.addEventListener('change', updateSaveVisibility);
        dashboard.addEventListener('click', function (event) {
            var editBack = event.target.closest('[data-so-edit-close]');
            if (editBack) {
                var edit = editBack.closest('[data-so-edit]');
                edit.open = false;
                edit.querySelector('summary').focus();
                return;
            }
            // Send signed copy: swap the request details for the upload panel, as on COE requests.
            var send = event.target.closest('[data-so-send]');
            if (send) {
                var upload = document.getElementById(send.dataset.soSend);
                var edit = send.closest('dialog').querySelector('[data-so-edit]');
                var opening = upload.hidden;
                upload.hidden = !opening;
                if (edit) { edit.hidden = opening; edit.open = false; }
                send.setAttribute('aria-expanded', String(opening));
                send.textContent = opening ? 'Back to request' : 'Send signed copy';
                if (opening) upload.querySelector('input[type="file"]').focus();
                return;
            }
            // Clicking anywhere on a row opens that request.
            var row = event.target.closest('tbody tr');
            var trigger = row && row.querySelector('[data-so-details]');
            if (!trigger) return;
            var dialog = document.getElementById(trigger.dataset.soDetails);
            dialog.showModal();
            dialog.addEventListener('close', function () { trigger.focus(); }, { once: true });
        });
        <?php if ($openIndex !== null): ?>
        var opened = document.getElementById(<?= json_encode('so-details-' . $openIndex) ?>);
        if (opened) opened.showModal();
        <?php endif; ?>
    }());
</script>
<script src="<?= h(versioned_asset('assets/js/coe-scan.js')) ?>" defer></script>
