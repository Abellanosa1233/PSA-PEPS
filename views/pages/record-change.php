<?php
declare(strict_types=1);

/* Changes to an employee's details (api/lib/record-changes.php), field by field, before and after.
   ?id=: one change. The employee proofreads what HR changed and confirms it's correct, or reports a mistake
   through Contact HR. An employee's own edit waits here for HR, who asks them in person, then confirms or declines it.
   Without ?id=: the recent changes this person is told of. */

function record_change_value_cell(string $value, string $class): void
{
    if ($value === '') {
        echo '<span class="record-change-empty">(blank)</span>';
        return;
    }
    echo '<span class="' . h($class) . '">' . nl2br(h($value)) . '</span>';
}

function record_change_view(array $state, array $user): void
{
    $isAdmin = is_admin($user);
    $hrView = $isAdmin && has_full_hr_access($user);
    $myEmp = (int) ($user['employeeId'] ?? 0) ?: (int) ($user['selfEmployeeId'] ?? 0);
    $id = (int) ($_GET['id'] ?? 0);
    $change = $id ? record_change_find($id) : null;

    if ($id && (!$change || !record_change_viewable($change, $user))) {
        echo '<div class="page-head"><div><h1>Changes to details</h1></div></div>';
        echo '<section class="card"><div class="card-body">That change can’t be found, or it isn’t yours to see.</div></section>';
        return;
    }

    if (!$change) {
        // The list: HR sees every change to employees' details; an employee sees their own and HR's changes to their details.
        $list = $hrView ? record_changes_recent((int) $user['id'], '-60 days', 50) : array_merge(record_changes_own($myEmp, '-60 days', 50), record_changes_by_hr($myEmp, '-60 days', 50));
        if (!$hrView) usort($list, function ($a, $b) { return strcmp($b['createdAt'], $a['createdAt']); });
        ?>
        <div class="page-head"><div><h1>Changes to details</h1>
            <p><?= $hrView ? 'Changes to employees’ details in the last 60 days, by HR or by the employees themselves. An employee’s own edit waiting for you comes first: open it, ask them about it, then confirm or decline it.'
                : 'Changes to your details in the last 60 days, by you or by HR. Open one to check that everything is correct.' ?></p></div></div>
        <section class="card record-change-rows">
            <div class="table-wrap">
                <table class="data">
                    <thead><tr><th scope="col">When</th><?php if ($hrView): ?><th scope="col">Employee</th><?php endif; ?><th scope="col">Changed by</th><th scope="col">What changed</th><th scope="col">Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($list as $c): ?>
                        <tr>
                            <td data-label="When"><a href="<?= h(page_url('record-change', ['id' => $c['id']])) ?>"><strong><?= h(date('M j, Y', strtotime($c['createdAt']))) ?></strong></a><span class="sub"><?= h(date('g:i A', strtotime($c['createdAt']))) ?></span></td>
                            <?php if ($hrView): ?><td data-label="Employee"><?= h($c['employeeName']) ?></td><?php endif; ?>
                            <td data-label="Changed by"><?= h($hrView ? record_change_actor_text($c) : $c['actorName']) ?><span class="sub"><?= h($c['source']) ?></span></td>
                            <td data-label="What changed"><?= h(record_change_fields_text($c, 4)) ?></td>
                            <td data-label="Status"><?php record_change_badge($c); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$list): ?><tr><td colspan="<?= $hrView ? 5 : 4 ?>">No changes in the last 60 days.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php
        return;
    }

    $own = $change['empId'] === $myEmp;
    $when = new DateTimeImmutable($change['createdAt']);
    $canConfirm = !$change['selfEdit'] && $own;                 // the employee proofreads HR's change
    $canReview = $change['selfEdit'] && $hrView && !$own;        // HR reviews what an employee changed
    $held = $change['status'] !== 'applied';                     // an employee's edit that goes through HR
    $pending = $change['status'] === 'pending';
    $latest = $change['status'] === 'replaced' ? record_change_pending($change['empId']) : null;
    $title = $change['selfEdit'] ? ($own ? 'You updated your details' : $change['employeeName'] . ' updated their details')
        : ($own ? 'HR updated your details' : 'HR updated ' . $change['employeeName'] . '’s details');
    if ($held) $title = $own ? 'Your edit to your details' : $change['employeeName'] . ' edited their details';
    $openRecord = $isAdmin ? page_url('pds', ['id' => $change['empId']]) : page_url('my-profile');
    $openPds = page_url('pds', $isAdmin ? ['id' => $change['empId']] : []);
    ?>
    <div class="page-head">
        <div>
            <h1><?= h($title) ?></h1>
            <p><?= h($change['actorName']) ?> · <?= h($change['source']) ?> · <?= h($when->format('M j, Y · g:i A')) ?></p>
        </div>
        <div class="actions">
            <a class="btn" href="<?= h(page_url('record-change')) ?>">All changes</a>
            <a class="btn" href="<?= h($change['source'] === 'Personal Data Sheet' ? $openPds : $openRecord) ?>"><?= $change['source'] === 'Personal Data Sheet' ? 'Open the PDS' : ($isAdmin ? 'Open employee' : 'Open my profile') ?></a>
        </div>
    </div>

    <?php if ($pending && ($canReview || $own)): ?>
        <section class="card record-change-callout">
            <div class="card-body">
                <?php if ($canReview): ?>
                    <strong>Ask <?= h($change['employeeName']) ?> before you confirm.</strong>
                    <p>Nothing is saved yet. Someone else could have used their account, so ask them in person whether they made this edit and whether every new value is correct.</p>
                <?php else: ?>
                    <strong>Waiting for HR to confirm.</strong>
                    <p>Your details stay as they were until HR checks these changes with you. If you didn’t make this edit, withdraw it, change your password and tell HR.</p>
                <?php endif; ?>
            </div>
        </section>
    <?php elseif ($latest): ?>
        <section class="card record-change-callout"><div class="card-body"><strong>There is a newer edit.</strong>
            <p>The details were edited again before HR decided. <a href="<?= h(page_url('record-change', ['id' => $latest['id']])) ?>">Open the newer edit</a></p></div></section>
    <?php elseif ($change['status'] === 'declined'): ?>
        <section class="card record-change-callout"><div class="card-body"><strong>HR declined this edit, so nothing was changed.</strong>
            <p>Reason: <?= nl2br(h($change['note'])) ?></p></div></section>
    <?php endif; ?>

    <?php if ($canConfirm && !$change['reviewedAt']): ?>
        <section class="card record-change-callout">
            <div class="card-body">
                <strong>Please proofread these changes.</strong>
                <p>Check that every new value below is spelled and dated correctly, such as your name and birthday. If something is wrong, tell HR so they can fix it.</p>
            </div>
        </section>
    <?php endif; ?>

    <?php [$beforeLabel, $afterLabel] = [$pending ? 'Now' : 'Before', $held && $change['status'] !== 'confirmed' ? 'Requested' : 'After']; ?>
    <section class="card record-change-detail">
        <div class="table-wrap">
            <table class="data record-change-table">
                <thead><tr><th scope="col">Detail</th><th scope="col"><?= h($beforeLabel) ?></th><th scope="col"><?= h($afterLabel) ?></th></tr></thead>
                <tbody>
                <?php foreach ($change['changes'] as $c): ?>
                    <tr>
                        <th scope="row"><?= h($c['label']) ?></th>
                        <td data-label="<?= h($beforeLabel) ?>"><?php record_change_value_cell((string) $c['old'], 'record-change-old'); ?></td>
                        <td data-label="<?= h($afterLabel) ?>"><?php record_change_value_cell((string) $c['new'], 'record-change-new'); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="card-body record-change-actions">
            <?php if ($pending && $canReview): ?>
                <?php post_form('record.change.review', ['id' => $change['id'], 'decision' => 'confirm'], true); ?>
                    <label class="record-change-asked"><input type="checkbox" name="asked" value="1" required> I asked <?= h($change['employeeName']) ?>: they made this edit and everything is correct.</label>
                    <button type="submit" class="btn primary"><?= icon('check') ?> Confirm and save</button>
                </form>
                <details class="form-disclosure" data-form-dialog="form"><summary class="btn">Decline</summary>
                    <?php post_form('record.change.review', ['id' => $change['id'], 'decision' => 'decline']); ?>
                        <label class="field full"><span>Reason (the employee sees this)</span><textarea class="input" name="note" rows="3" maxlength="500" required placeholder="e.g. They did not make this edit, or the birthday is wrong."></textarea></label>
                    <?php end_form('Decline changes'); ?>
                </details>
            <?php elseif ($pending && $own): ?>
                <span class="badge warn">Waiting for HR</span>
                <?php post_form('record.change.review', ['id' => $change['id'], 'decision' => 'withdraw'], true); ?>
                    <button type="submit" class="btn">Withdraw this edit</button>
                </form>
            <?php elseif ($held): ?>
                <?php record_change_badge($change); ?>
                <?php if ($change['reviewedAt']): ?><span class="muted"><?= $change['status'] === 'withdrawn' ? '' : h($change['reviewedBy'] ?? 'HR') . ' · ' ?><?= h(date('M j, Y · g:i A', strtotime($change['reviewedAt']))) ?></span><?php endif; ?>
            <?php elseif ($change['reviewedAt']): ?>
                <span class="badge ok"><?= $change['selfEdit'] ? 'Reviewed by ' . h($change['reviewedBy'] ?? 'HR') : 'Confirmed correct' ?> · <?= h(date('M j, Y', strtotime($change['reviewedAt']))) ?></span>
            <?php elseif ($canConfirm): ?>
                <?php post_form('record.change.review', ['id' => $change['id']], true); ?>
                    <button type="submit" class="btn primary"><?= icon('check') ?> Everything is correct</button>
                </form>
                <a class="btn" href="<?= h(page_url('contact-hr', ['topic' => 'personal', 'subject' => 'Correction to my details (' . $when->format('M j, Y') . ')'])) ?>">Report a mistake</a>
            <?php elseif ($canReview): ?>
                <?php post_form('record.change.review', ['id' => $change['id']], true); ?>
                    <button type="submit" class="btn primary"><?= icon('check') ?> Mark as reviewed</button>
                </form>
            <?php else: ?>
                <span class="badge warn"><?= $change['selfEdit'] ? 'Waiting for HR to review' : 'Waiting for the employee to confirm' ?></span>
            <?php endif; ?>
        </div>
    </section>
    <?php
}

record_change_view($state, $user);
