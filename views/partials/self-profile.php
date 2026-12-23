<?php
declare(strict_types=1);

/* My profile sections. Employees maintain their contact and sign-in details; HR maintains
   employment records and shares documents. */

function self_employee_code(int $id): string
{
    return 'EMP-' . str_pad((string) $id, 4, '0', STR_PAD_LEFT);
}

function self_value(?string $v, string $empty = 'Not added yet'): string
{
    return $v !== null && trim($v) !== '' ? h($v) : '<span class="muted">' . h($empty) . '</span>';
}

/* On My profile and the PDS: the employee's edit HR hasn't confirmed yet, so what's shown is still the old details. */
function record_change_pending_note(int $empId, bool $forHr): void
{
    $c = record_change_pending($empId);
    if (!$c) return;
    echo '<section class="card record-change-callout"><div class="card-body"><strong>'
        . ($forHr ? 'This employee sent changes that need your confirmation.' : 'Your changes are waiting for HR to confirm.') . '</strong><p>'
        . h(record_change_fields_text($c, 4)) . '. The details below stay as they were until then. <a href="' . h(page_url('record-change', ['id' => $c['id'], 'via' => $forHr ? 'person' : 'pds'])) . '">'
        . ($forHr ? 'Check the changes' : 'See what you sent') . '</a></p></div></section>';
}

function record_change_badge(array $c, bool $forHr = false): void
{
    [$class, $label] = RECORD_CHANGE_STATUS[$c['status']] ?? ($c['reviewedAt'] ? ['ok', 'Reviewed'] : ['warn', $forHr && !$c['selfEdit'] ? 'Waiting for employee' : 'Needs review']);
    echo '<span class="badge ' . h($class) . '">' . h($label) . '</span>';
}

/* Opens the change. It stands out when this person still has to check it: HR an employee's edit, the employee HR's. */
function record_change_open_button(array $c, bool $forHr, string $via): void
{
    $todo = $c['status'] === 'pending' ? $forHr : $c['status'] === 'applied' && !$c['reviewedAt'] && $c['selfEdit'] === $forHr;
    echo '<a class="btn sm' . ($todo ? ' primary' : '') . '" href="' . h(page_url('record-change', ['id' => $c['id'], 'via' => $via])) . '">' . ($todo ? 'Check and confirm' : 'View') . '</a>';
}

/* Below the PDS: the latest changes to this employee's details, by them or by HR, and where each one stands. */
function record_change_card(int $empId, bool $forHr): void
{
    $list = record_changes_of($empId, 10);
    echo '<section class="card record-change-rows record-change-card" id="changes"><div class="card-head"><h3>Changes to details</h3><a class="link-btn" href="' . h(page_url('record-change')) . '">'
        . ($forHr ? 'All employees’ changes' : 'See all') . ' ' . icon('arrowRight', 14) . '</a></div>';
    if (!$list) {
        echo '<div class="empty"><strong>No changes yet</strong><span>Edits by ' . ($forHr ? 'the employee' : 'you') . ' or by HR appear here, with every detail before and after.</span></div></section>';
        return;
    }
    web_table(['When', 'Changed by', 'What changed', 'Status', 'Actions'], array_map(function ($c) use ($forHr) {
        return [
            function () use ($c, $forHr) { echo '<a href="' . h(page_url('record-change', ['id' => $c['id'], 'via' => $forHr ? 'person' : 'pds'])) . '"><strong>' . h(date('M j, Y', strtotime($c['createdAt']))) . '</strong></a><span class="sub">' . h(date('g:i A', strtotime($c['createdAt']))) . '</span>'; },
            function () use ($c, $forHr) { echo h($c['selfEdit'] ? ($forHr ? 'The employee' : 'You') : $c['actorName'] . ' (HR)') . '<span class="sub">' . h($c['source']) . '</span>'; },
            record_change_fields_text($c, 4),
            function () use ($c, $forHr) { record_change_badge($c, $forHr); },
            function () use ($c, $forHr) { record_change_open_button($c, $forHr, $forHr ? 'person' : 'pds'); },
        ];
    }, $list));
    echo '</section>';
}

/* The Changes tab of HR's PDS page (employee_directory): the latest changes to employees' details (record_changes_recent). */
function record_change_hr_panel(array $list, bool $open): void
{
    echo '<section class="record-change-rows record-change-card attendance-tab-panel" id="changes" role="tabpanel" aria-labelledby="pds-tab-changes" tabindex="0" data-key="changes"' . ($open ? '' : ' hidden')
        . '><div class="card-head"><h3>Changes to details</h3><a class="link-btn" href="' . h(page_url('record-change')) . '">See all ' . icon('arrowRight', 14) . '</a></div>';
    if (!$list) {
        echo '<div class="empty"><strong>No changes yet</strong><span>Changes to employees’ details appear here: by HR, and the employees’ own edits for you to check with them and confirm.</span></div></section>';
        return;
    }
    web_table(['Employee', 'Changed by', 'What changed', 'When', 'Status', 'Actions'], array_map(function ($c) {
        return [
            function () use ($c) { echo '<a href="' . h(page_url('record-change', ['id' => $c['id'], 'via' => 'pds'])) . '"><strong>' . h($c['employeeName']) . '</strong></a><span class="sub">' . h($c['source']) . '</span>'; },
            record_change_actor_text($c),
            record_change_fields_text($c, 4),
            date('M j, Y · g:i A', strtotime($c['createdAt'])),
            function () use ($c) { record_change_badge($c, true); },
            function () use ($c) { record_change_open_button($c, true, 'pds'); },
        ];
    }, $list));
    echo '</section>';
}

function self_profile_header_card(array $me, ?string $photo): void
{
    $active = $me['status'] === 'Active';
    $name = employee_name($me);
    ?>
    <section class="card self-id">
        <div class="self-profile-banner" aria-hidden="true"></div>
        <div class="card-body">
            <div class="self-id-top">
                <div class="self-profile-identity">
                    <?= person_avatar($name, 'self-profile-avatar', $photo, $name . '’s profile photo') ?>
                    <div>
                        <h2><?= h($name) ?></h2>
                        <p class="muted"><?= h($me['title']) ?></p>
                        <span class="badge <?= $active ? 'ok' : 'plain' ?>"><?= $active ? 'Active employee' : 'Offboarded' ?></span>
                    </div>
                </div>
                <div class="actions">
                    <details class="form-disclosure" data-form-dialog="form">
                        <summary class="btn"><?= $photo ? 'Change profile photo' : 'Add profile photo' ?></summary>
                        <?php profile_photo_upload_form($photo); ?>
                    </details>
                    <?php if ($photo) confirm_action('profile.photo.remove', 'Remove photo', 'Remove your profile photo?'); ?>
                </div>
            </div>
            <dl class="self-id-facts">
                <div><dt>Employee ID</dt><dd><?= h(self_employee_code($me['id'])) ?></dd></div>
                <div><dt>Work email</dt><dd><?= h($me['email']) ?></dd></div>
                <div><dt>Location</dt><dd><?= self_value($me['location'], '—') ?></dd></div>
            </dl>
        </div>
    </section>
    <?php
}

/* $current: the photo they have now, so they can re-frame it without choosing a new file.
   assets/js/photo-crop.js adds the zoom and drag-to-move preview and sends the framed square. */
function profile_photo_upload_form(?string $current = null): void
{
    post_form('profile.photo', [], false, 'multipart/form-data');
    ?>
    <div class="photo-crop" data-photo-crop<?= $current ? ' data-current="' . h($current) . '"' : '' ?> hidden>
        <div class="photo-crop-stage"><canvas width="560" height="560" aria-label="Photo preview. Drag to move the photo, or use the arrow keys." tabindex="0"></canvas></div>
        <div class="photo-crop-zoom">
            <span aria-hidden="true">−</span>
            <input type="range" min="0" max="100" value="0" step="1" aria-label="Zoom">
            <span aria-hidden="true">+</span>
        </div>
        <p class="hint">Drag the photo to move it, and use the slider to zoom. What’s inside the circle is your profile photo.</p>
        <button class="btn sm ghost" type="button" data-crop-reset>Reset</button>
    </div>
    <label class="field full">
        <span data-photo-label><?= $current ? 'Or choose a new photo' : 'Profile image' ?></span>
        <input class="input" name="profileImage" type="file" accept="image/jpeg,image/png,image/webp" required>
        <small class="hint">JPG, PNG, or WebP up to 2 MB and 2048 × 2048 px.</small>
    </label>
    <?php
    end_form('Save photo');
}

function self_employment_card(array $me, array $people): void
{
    $arrangement = strcasecmp(trim((string) $me['location']), 'Remote') === 0 ? 'Remote' : 'On-site';
    echo '<section class="card"><div class="card-head"><h3>Employment summary</h3></div><div class="card-body"><dl class="self-today-facts self-facts">'
        . '<dt>Employment type</dt><dd>' . h($me['type']) . '</dd>'
        . '<dt>Start date</dt><dd>' . ($me['startDate'] ? h((new DateTimeImmutable($me['startDate']))->format('M j, Y')) : '<span class="muted">Not added yet</span>') . '</dd>'
        . '<dt>Work arrangement</dt><dd>' . h($arrangement) . '</dd>'
        . '<dt>Biometric ID</dt><dd>' . self_value($me['biometricId'] ?? null, 'Not set — ask HR') . '</dd>'
        . '<dt>Salary grade</dt><dd>' . (empty($me['salaryGrade']) ? '<span class="muted">Not set</span>'
            : h('SG ' . $me['salaryGrade'] . ($me['salaryGrade'] >= COE_FOCAL_MIN_GRADE ? ' · COE focal person' : ''))) . '</dd>'
        . '</dl></div></section>';
}

function self_personal_card(array $me, bool $editable, bool $openForm = false): void
{
    echo '<section class="card" id="personal"><div class="card-head"><h3>Personal information</h3></div><div class="card-body"><dl class="self-rows">'
        . '<dt>Legal name</dt><dd>' . h(employee_name($me)) . '</dd>'
        . '<dt>Preferred name</dt><dd>' . self_value($me['preferredName'] ?? null) . '</dd>'
        . '<dt>Personal email</dt><dd>' . self_value($me['personalEmail'] ?? null) . '</dd>'
        . '<dt>Phone number</dt><dd>' . self_value($me['phone'] ?? null) . '</dd>'
        . '<dt>Home address</dt><dd>' . self_value($me['homeAddress'] ?? null) . '</dd>'
        . '</dl>';
    if ($editable) {
        echo '<details class="form-disclosure" id="edit-personal" data-form-dialog="form"' . ($openForm ? ' open data-auto-open' : '') . '><summary class="btn">Edit personal details</summary>';
        post_form('profile.personal.save', ['empId' => $me['id']]);
        field('firstName', 'First name', $me['firstName'], 'text', true, '', ['maxlength' => '80', 'autocomplete' => 'given-name']);
        field('lastName', 'Last name', $me['lastName'], 'text', true, '', ['maxlength' => '80', 'autocomplete' => 'family-name']);
        field('preferredName', 'Preferred name', $me['preferredName'] ?? '', 'text', false, '', ['maxlength' => '80']);
        field('personalEmail', 'Personal email', $me['personalEmail'] ?? '', 'email', false, '', ['maxlength' => '160', 'autocomplete' => 'email']);
        field('phone', 'Phone number', $me['phone'] ?? '', 'tel', false, '', ['maxlength' => '40', 'autocomplete' => 'tel']);
        field('homeAddress', 'Home address', $me['homeAddress'] ?? '', 'text', false, '', ['maxlength' => '255', 'autocomplete' => 'street-address']);
        echo '<p class="hint">HR checks your changes with you before they are saved. Your middle name, birthday and other details are in your Personal Data Sheet. Philippine phone numbers are saved as +63 917 123 4567.</p>';
        end_form('Send to HR');
        echo '</details>';
    }
    echo '</div></section>';
}

function self_emergency_card(array $me, bool $editable): void
{
    echo '<section class="card"><div class="card-head"><h3>Emergency contact</h3></div><div class="card-body"><dl class="self-stack">'
        . '<dt>Contact name</dt><dd>' . self_value($me['emergencyName'] ?? null) . '</dd>'
        . '<dt>Relationship</dt><dd>' . self_value($me['emergencyRelationship'] ?? null, '—') . '</dd>'
        . '<dt>Phone number</dt><dd>' . self_value($me['emergencyPhone'] ?? null, '—') . '</dd></dl>';
    if ($editable) {
        echo '<details class="form-disclosure" data-form-dialog="form"><summary class="btn self-wide">Edit emergency contact</summary>';
        post_form('profile.emergency.save', ['empId' => $me['id']]);
        field('emergencyName', 'Contact name', $me['emergencyName'] ?? '', 'text', false, '', ['maxlength' => '120']);
        field('emergencyRelationship', 'Relationship', $me['emergencyRelationship'] ?? '', 'text', false, '', ['maxlength' => '60']);
        field('emergencyPhone', 'Phone number', $me['emergencyPhone'] ?? '', 'tel', false, '', ['maxlength' => '40']);
        echo '<p class="hint full">Fill in all three fields to save a contact, or clear all three to remove it. HR checks your changes with you before they are saved.</p>';
        end_form('Send to HR');
        echo '</details>';
    }
    echo '</div></section>';
}

/* A password box with a show/hide button (assets/js/form-dialog.js). */
function account_password_field(string $name, string $label, string $autocomplete, string $idPrefix = 'account'): void
{
    $id = $idPrefix . '-' . $name;
    ?>
            <div class="field full">
                <label for="<?= h($id) ?>"><?= h($label) ?></label>
                <div class="account-password-input">
                    <input class="input" id="<?= h($id) ?>" name="<?= h($name) ?>" type="password"
                        autocomplete="<?= h($autocomplete) ?>" required<?= $name === 'newPassword' ? ' minlength="8"' : '' ?>>
                    <button class="account-password-toggle" type="button" data-password-toggle hidden>
                        <span data-password-eye><?= icon('eye', 18) ?></span>
                        <span data-password-eye-off hidden><?= icon('eyeOff', 18) ?></span>
                    </button>
                </div>
                <?php if ($name === 'newPassword'): ?><small class="hint">Use at least 8 characters.</small><?php endif; ?>
            </div>
    <?php
}

function account_password_dialog(bool $open = false, bool $inRow = false): void
{
    ?>
    <details data-form-dialog="form"<?= $open ? ' data-auto-open' : '' ?>>
        <summary class="btn<?= $inRow ? ' sm' : '' ?>">Change<?= $inRow ? '<span class="sr-only"> password</span>' : ' password' ?></summary>
        <?php post_form('password.change'); ?>
        <?php foreach ([
            ['currentPassword', 'Current password', 'current-password'],
            ['newPassword', 'New password', 'new-password'],
            ['confirmPassword', 'Confirm new password', 'new-password'],
        ] as [$name, $label, $autocomplete]) account_password_field($name, $label, $autocomplete); ?>
        <?php end_form('Change password'); ?>
    </details>
    <?php
}

function self_account_card(array $me, array $user, bool $openPassword): void
{
    ?>
    <section class="card">
        <div class="card-head"><h3>Account</h3></div>
        <div class="card-body">
            <?php if (!empty($user['mustChangePassword'])): ?>
                <p class="temp-password-note">You’re using a temporary password from HR. Choose a new one that only you know.</p>
            <?php endif; ?>
            <ul class="account-rows">
                <li>
                    <div><span>Username</span><strong><?= h($user['username']) ?></strong><small>What you type to sign in.</small></div>
                    <details data-form-dialog="form">
                        <summary class="btn sm">Change<span class="sr-only"> username</span></summary>
                        <?php post_form('username.change'); ?>
                        <label class="field full"><span>New username</span>
                            <input class="input" name="username" value="<?= h($user['username']) ?>" required maxlength="60" autocomplete="username" autocapitalize="none" spellcheck="false">
                            <small class="hint">3 to 60 letters, numbers, periods, hyphens or underscores. Capital letters are saved as small letters.</small></label>
                        <?php account_password_field('currentPassword', 'Current password', 'current-password', 'username'); ?>
                        <?php end_form('Save username'); ?>
                    </details>
                </li>
                <li>
                    <div><span>Work email</span><strong><?= self_value($me['email']) ?></strong><small>HR confirms a new email before it changes.</small></div>
                    <details data-form-dialog="form">
                        <summary class="btn sm">Change<span class="sr-only"> work email</span></summary>
                        <?php post_form('profile.email.save'); ?>
                        <?php field('workEmail', 'Work email', $me['email'], 'email', true, '', ['maxlength' => '160', 'autocomplete' => 'email']); ?>
                        <?php field('currentPassword', 'Current password', '', 'password', true, '', ['autocomplete' => 'current-password']); ?>
                        <?php end_form('Send to HR'); ?>
                    </details>
                </li>
                <li>
                    <?php $emails = email_notify_wanted((int) $user['id']); ?>
                    <div><span>Email notifications</span><strong><?= $emails ? 'On' : 'Off' ?></strong><small>About your requests, and requests waiting for you. The bell shows them either way.</small></div>
                    <?php post_form('profile.notify.save', ['on' => $emails ? '' : '1'], true); ?><button class="btn sm" type="submit">Turn <?= $emails ? 'off' : 'on' ?><span class="sr-only"> email notifications</span></button></form>
                </li>
                <li>
                    <div><span>Password</span><strong aria-label="Hidden">••••••••</strong><small>Only you know it. HR can’t see it.</small></div>
                    <?php account_password_dialog($openPassword, true); ?>
                </li>
            </ul>
        </div>
    </section>
    <?php
}

/* The employee's Personal Data Sheet (CS Form 212): how much of it is filled in, when it was last saved, and
   buttons to edit or view it on the PDS page (views/pages/pds.php). */
function self_pds_card(array $me): void
{
    $stored = pds_stored((int) $me['id']);
    $values = pds_values($me, $stored['data']);
    $parts = pds_schema();
    $filled = 0;
    foreach ($parts as $section) {
        $keys = array_merge(array_column(array_filter($section['fields'] ?? [], function ($f) { return isset($f['key']); }), 'key'), array_column($section['tables'] ?? [], 'key'));
        foreach ($keys as $key) {
            $v = $values[$key] ?? '';
            if (is_array($v) ? (bool) $v : trim((string) $v) !== '') { $filled++; break; }
        }
    }
    $total = count($parts);
    $updated = $stored['updatedAt']
        ? h(date('M j, Y', strtotime($stored['updatedAt'])) . ($stored['updatedBy'] ? ' by ' . $stored['updatedBy'] : ''))
        : '<span class="muted">Not yet filled in</span>';
    echo '<section class="card self-pds" id="pds"><div class="card-head"><h3>Personal Data Sheet</h3><span class="muted">CS Form 212 (Revised 2026)</span></div><div class="card-body">'
        . '<p class="self-pds-note">Keep your PDS up to date: your family, education, eligibility, work experience, trainings and the rest of the form. HR sees the same PDS.</p>'
        . '<div class="self-pds-progress" role="progressbar" aria-label="Parts filled in" aria-valuemin="0" aria-valuemax="' . $total . '" aria-valuenow="' . $filled . '"><span style="width:' . round(100 * $filled / max(1, $total)) . '%"></span></div>'
        . '<dl class="self-pds-facts"><div><dt>Filled in</dt><dd>' . $filled . ' of ' . $total . ' parts</dd></div><div><dt>Last updated</dt><dd>' . $updated . '</dd></div></dl>'
        . '<div class="self-pds-actions"><a class="btn primary" href="' . h(page_url('pds', ['pdsEdit' => 1])) . '">' . icon('edit', 15) . ' Edit my PDS</a>'
        . '<a class="btn" href="' . h(page_url('pds')) . '">View my PDS</a></div>'
        . '</div></section>';
}

/* Documents HR shared with this employee (or everyone), with View and Acknowledge. */
function self_documents_card(array $state, int $id): void
{
    $docs = array_values(array_filter($state['documents'] ?? [], function ($d) use ($id) { return $d['empId'] === null || $d['empId'] === $id; }));
    echo '<section class="card"><div class="card-head"><h3>My documents</h3></div>';
    if (!$docs) {
        echo '<div class="empty"><strong>No documents yet</strong><span>Your contract, the employee handbook and other documents appear here when HR shares them.</span></div></section>';
        return;
    }
    echo '<div class="self-docs">';
    foreach ($docs as $d) {
        $added = (new DateTimeImmutable($d['createdAt']))->format('M j, Y');
        $status = $d['acknowledgedAt'] ? 'Acknowledged · ' . (new DateTimeImmutable($d['acknowledgedAt']))->format('M j, Y')
            : (($d['note'] !== '' ? $d['note'] . ' · ' : '') . 'Added ' . $added);
        echo '<div class="self-doc"><span><strong>' . h($d['title']) . '</strong><small>' . h($status) . ($d['requiresAck'] && !$d['acknowledgedAt'] ? ' · <span class="badge warn">Please acknowledge</span>' : '') . '</small></span>'
            . '<span class="self-doc-actions">';
        if ($d['requiresAck'] && !$d['acknowledgedAt']) {
            confirm_action('document.acknowledge', 'Acknowledge', 'Confirm you have read “' . $d['title'] . '”?', ['id' => $d['id'], 'empId' => $id]);
        }
        echo '<a class="link-btn" href="' . h(page_url('document', ['id' => $d['id']])) . '" target="_blank" rel="noopener">View document ' . icon('arrowRight', 14) . '</a></span></div>';
    }
    echo '</div></section>';
}

function self_protected_card(): void
{
    echo '<section class="card"><div class="card-head"><h3>Your information, protected</h3></div><div class="card-body">'
        . '<p class="muted">Personal information is visible only to you and authorized HR team members.</p>'
        . '<p class="self-protect-q"><strong>Need to change your work details?</strong><br><span class="muted">Contact HR to update your job title or employment details.</span></p>'
        . '<a class="link-btn" href="' . h(page_url('contact-hr', ['topic' => 'work_details'])) . '">Contact HR ' . icon('arrowRight', 14) . '</a></div></section>';
}

/* HR: documents shared with one employee, plus the upload form. Shown on the employee's profile. */
function hr_employee_documents_card(array $state, array $employee): void
{
    $id = $employee['id'];
    $docs = array_values(array_filter($state['documents'] ?? [], function ($d) use ($id) { return $d['empId'] === $id; }));
    card('Documents');
    echo '<div class="card-body"><p class="muted">Shared with ' . h($employee['firstName']) . ' on My profile. Company-wide documents (like the handbook) are managed in Settings.</p>';
    hr_document_upload_form($id, 'Share a document with ' . $employee['firstName']);
    if ($docs) {
        web_table(['Document', 'Added', 'Status', 'Actions'], array_map(function ($d) {
            return [
                function () use ($d) { echo '<a href="' . h(page_url('document', ['id' => $d['id']])) . '" target="_blank" rel="noopener">' . h($d['title']) . '</a>' . ($d['note'] !== '' ? '<span class="sub">' . h($d['note']) . '</span>' : ''); },
                (new DateTimeImmutable($d['createdAt']))->format('M j, Y'),
                $d['requiresAck'] ? ($d['ackCount'] ? 'Acknowledged' : 'Waiting for acknowledgement') : '—',
                function () use ($d) { confirm_action('document.delete', 'Remove', 'Remove “' . $d['title'] . '”? The employee will no longer see it.', ['id' => $d['id']]); },
            ];
        }, $docs));
    }
    echo '</div></section>';
}

/* HR: office-wide documents for everyone (Settings › Admin tools). */
function hr_company_documents_card(array $state): void
{
    $docs = array_values(array_filter($state['documents'] ?? [], function ($d) { return $d['empId'] === null; }));
    $active = count(array_filter($state['employees'], function ($e) { return $e['status'] === 'Active'; }));
    card('Office documents');
    echo '<div class="card-body"><p class="muted">Shared with every employee on My profile, for example the employee handbook or code of conduct.</p>';
    hr_document_upload_form(null, 'Share a document with everyone');
    if ($docs) {
        web_table(['Document', 'Added', 'Acknowledged', 'Actions'], array_map(function ($d) use ($active) {
            return [
                function () use ($d) { echo '<a href="' . h(page_url('document', ['id' => $d['id']])) . '" target="_blank" rel="noopener">' . h($d['title']) . '</a>' . ($d['note'] !== '' ? '<span class="sub">' . h($d['note']) . '</span>' : ''); },
                (new DateTimeImmutable($d['createdAt']))->format('M j, Y'),
                $d['requiresAck'] ? $d['ackCount'] . ' of ' . $active . ' employees' : 'Not required',
                function () use ($d) { confirm_action('document.delete', 'Remove', 'Remove “' . $d['title'] . '” for everyone?', ['id' => $d['id']]); },
            ];
        }, $docs));
    }
    echo '</div></section>';
}

function hr_document_upload_form(?int $empId, string $label): void
{
    echo '<details class="form-disclosure" data-form-dialog="form"><summary class="btn">' . icon('plus', 14) . ' ' . h($label) . '</summary>';
    post_form('document.upload', $empId ? ['empId' => $empId] : [], false, 'multipart/form-data');
    field('title', 'Document title', '', 'text', true, '', ['maxlength' => '120']);
    field('note', 'Note (optional)', '', 'text', false, '', ['maxlength' => '160']);
    echo '<div class="field"><label for="document-file-' . ($empId ?: 'all') . '">File</label><input class="input" id="document-file-' . ($empId ?: 'all') . '" name="document" type="file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required><small class="hint">PDF, JPG or PNG, up to 5 MB.</small></div>';
    echo '<label class="check-line"><input type="checkbox" name="requiresAck" value="1"> Ask the employee to acknowledge it</label>';
    end_form('Share document');
    echo '</details>';
}

/* HR: the employee's emergency contact (read-only for HR; the employee keeps it up to date on My profile). */
function hr_personal_details_card(array $employee): void
{
    // Only what the Personal Data Sheet doesn't hold: who to call in an emergency.
    card('Emergency contact');
    echo '<div class="card-body"><dl class="self-rows">'
        . '<dt>Contact name</dt><dd>' . self_value($employee['emergencyName'] ?? null) . '</dd>'
        . '<dt>Relationship</dt><dd>' . self_value($employee['emergencyRelationship'] ?? null, '—') . '</dd>'
        . '<dt>Phone number</dt><dd>' . self_value($employee['emergencyPhone'] ?? null, '—') . '</dd>'
        . '</dl><p class="muted">The employee keeps these up to date on My profile.</p></div></section>';
}
