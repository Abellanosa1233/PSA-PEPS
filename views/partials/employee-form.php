<?php
declare(strict_types=1);

function employee_form(array $state, array $employee = [], ?array $candidate = null): void
{
    $hidden = $employee ? ['id' => $employee['id']] : [];
    if ($candidate) {
        $hidden['fromCandidate'] = $candidate['id'];
        [$first, $last] = array_pad(preg_split('/\s+/', $candidate['name'], 2), 2, '');
        $employee += ['firstName' => $first, 'lastName' => $last, 'email' => $candidate['email'],
            'title' => $candidate['position']['title'],
            'type' => $candidate['position']['type'], 'location' => $candidate['position']['location']];
    }
    card('Add employee');
    post_form('employee.save', $hidden);
    employee_fields($state, $employee);
    echo '<p class="full muted">A temporary HRMS login will be emailed to the address entered above.</p>';
    end_form('Save employee');
    echo '</section>';
}

/* Adding someone: everything the record starts with. Editing ($employeeId set): only the employment fields; the
   name, phone and address are kept in the Personal Data Sheet, and the email sits with the sign-in fields. */
function employee_fields(array $state, array $employee, ?int $employeeId = null, array $errors = []): void
{
    if ($employeeId === null) {
        field('firstName', 'First name', $employee['firstName'] ?? '', 'text', true, $errors['firstName'] ?? '');
        field('lastName', 'Last name', $employee['lastName'] ?? '', 'text', true, $errors['lastName'] ?? '');
        field('email', 'Email (@gmail.com by default)', $employee['email'] ?? '', 'text', true, $errors['email'] ?? '',
            ['placeholder' => 'name@gmail.com', 'inputmode' => 'email', 'autocomplete' => 'email']);
        field('phone', 'Phone', $employee['phone'] ?? '', 'tel', false, $errors['phone'] ?? '');
    }
    $types = EMPLOYEE_TYPES;
    if ($employeeId !== null && !empty($employee['type']) && !in_array($employee['type'], $types, true)) $types[] = $employee['type'];
    choice('type', 'Employment type', options($types), $employee['type'] ?? '');
    employee_position_field($employee, $errors['title'] ?? '', $employeeId !== null);
    // An imported employee may have none yet: the field stays empty for HR to fill in, never today's date.
    field('startDate', 'Start date', $employeeId !== null ? ($employee['startDate'] ?? '') : ($employee['startDate'] ?? $state['today']), 'date', $employeeId === null || !empty($employee['startDate']), $errors['startDate'] ?? '');
    field('biometricId', 'Biometric ID', $employee['biometricId'] ?? '', 'text', false, $errors['biometricId'] ?? '', ['maxlength' => '30', 'pattern' => '[A-Za-z0-9_-]+']);
    // SG 11 and above makes them a COE focal person (they verify COE requests). Left empty for a new position, it follows the position.
    field('salaryGrade', 'Salary grade (SG)', $employee['salaryGrade'] ?? '', 'number', false, $errors['salaryGrade'] ?? '', ['min' => '1', 'max' => '33', 'step' => '1', 'placeholder' => 'None', 'inputmode' => 'numeric']);
}

function employee_position_field(array $employee, string $error, bool $editing): void
{
    static $sequence = 0;
    $selected = $employee['title'] ?? '';
    $type = $employee['type'] ?? EMPLOYEE_TYPES[0];
    $positions = employee_position_options();
    if ($editing && $selected !== '' && !isset($positions[$type][$selected])) {
        $positions[$type][$selected] = $selected . ' (current)';
    }
    $listId = 'employee-position-options-' . ++$sequence;
    echo '<label class="field" data-employee-position="' . html_json($positions) . '"><span>Position</span>';
    echo '<input class="input" type="text" name="title" placeholder="Search position name or abbreviation" autocomplete="off" maxlength="120"'
        . ' value="' . h($selected) . '" list="' . h($listId) . '"' . ($error !== '' ? ' aria-invalid="true"' : '') . '>';
    echo '<datalist id="' . h($listId) . '">';
    foreach ($positions[$type] ?? [] as $value => $label) {
        echo '<option value="' . h($value) . '" label="' . h($label) . '"></option>';
    }
    echo '</datalist>';
    if ($error !== '') echo '<span class="field-error" role="alert">' . h($error) . '</span>';
    echo '</label>';
}

/* "Sign-in access" in the Add/Edit employee form. $knownAccount: true/false when we know whether this
   person has a login (profile page), null in the shared Add/Edit dialog (filled in per person). */
function employee_login_fields(array $state, array $employee, array $errors = [], ?bool $knownAccount = null): void
{
    $account = isset($employee['id']) ? (((array) ($state['accounts'] ?? []))[$employee['id']] ?? null) : null;
    $username = $employee['loginUsername'] ?? ($account['username'] ?? '');
    echo '<fieldset class="form-grid employee-login full"><legend>Sign-in access</legend>';
    echo '<p class="full muted employee-login-help">' . ($account ? 'Their login to their own workspace. Change the username, or set a new temporary password if they forgot theirs.'
        : 'No login yet. Enter a username to give them one: a temporary password is made when you leave the field (the eye button shows it), or type your own.') . '</p>';
    // Imported without one: it can stay blank for now, but they need it to receive sign-in details.
    field('email', 'Sign-in email', $employee['email'] ?? '', 'email', ($employee['email'] ?? '') !== '', $errors['email'] ?? '', ['autocomplete' => 'off']);
    echo '<p class="hint employee-login-email-hint">Sign-in details and notices are sent here. It also shows on their Personal Data Sheet.</p>';
    field('loginUsername', 'Username', $username, 'text', false, $errors['loginUsername'] ?? '', ['maxlength' => '60', 'pattern' => '[A-Za-z0-9._-]+', 'autocomplete' => 'off']);
    field('loginPassword', $account ? 'New temporary password' : 'Temporary password', '', 'password', false, $errors['loginPassword'] ?? '', ['minlength' => '8', 'maxlength' => '72', 'autocomplete' => 'new-password', 'passwordToggle' => true]);
    echo '<p class="full hint">At least 8 characters. Share it privately; they’ll be asked to choose their own after signing in.'
        . ' The automatically generated password is masked until you reveal it.'
        . ($account && !empty($account['mustChangePassword']) ? ' They haven’t changed their current temporary password yet.' : '') . '</p>';
    if ($knownAccount !== false) {
        echo '<label class="check-line full"><input type="checkbox" name="removeAccess" value="1"> Remove sign-in access' . ($knownAccount === null ? ' (if they have one)' : '') . '</label>';
    }
    echo '</fieldset>';
}

function add_employee_button(string $page, array $query = []): void
{
    $url = page_url($page, ['add' => 1] + $query);
    echo '<a class="btn primary" data-add-employee href="' . h($url) . '">' . icon('plus') . ' Add employee</a>';
}

function add_employee_modal(array $state, string $page, array $formError): void
{
    $failed = !empty($formError['employeeModal']);
    $employees = array_column($state['employees'], null, 'id');
    $editing = $page === 'pds' ? ($employees[(int) ($formError['values']['id'] ?? $_GET['edit'] ?? 0)] ?? null) : null;
    $open = $failed || $editing || isset($_GET['add']) || ($_GET['id'] ?? '') === 'new';
    $query = array_intersect_key($_GET, array_flip(['q', 'status', 'type', 'todayStatus', 'p', 'date', 'week']));
    if (!empty($_GET['id']) && $editing) $query['id'] = $editing['id'];
    $values = $failed ? $formError['values'] : ($editing ?? []);
    $errorField = $formError['field'] ?? '';
    $errors = $failed && in_array($errorField, ['firstName', 'lastName', 'email', 'phone', 'title', 'location', 'startDate', 'salary', 'biometricId', 'salaryGrade', 'loginUsername', 'loginPassword'], true)
        ? [$errorField => $formError['message']] : [];
    ?>
    <dialog id="add-employee" class="modal wide employee-dialog" aria-labelledby="add-employee-title"<?= $open ? ' data-reopen' : '' ?>>
        <div class="modal-head">
            <h2 id="add-employee-title"><?= $editing ? 'Employment & sign-in' : 'Add employee' ?></h2>
            <a class="sq" data-close-employee href="<?= h(page_url($page, $query)) ?>" aria-label="Close"><?= icon('x', 14) ?></a>
        </div>
        <form method="post" action="<?= h(page_url($page, $query)) ?>"<?= $editing ? ' data-original-employee="' . html_json($editing + ['loginUsername' => ((array) ($state['accounts'] ?? []))[$editing['id']]['username'] ?? '']) . '"' : '' ?>>
            <?php hidden_inputs(['_action' => 'employee.save', '_token' => $_SESSION['web_csrf'], '_employee_modal' => '1']); ?>
            <input type="hidden" name="id" value="<?= h($editing['id'] ?? '') ?>">
            <input type="hidden" data-new-employee-date value="<?= h($state['today']) ?>">
            <div class="modal-body">
                <?php if ($failed && !$errors) web_message($formError['message'], ''); ?>
                <?php if ($editing): ?>
                    <p class="muted employee-dialog-intro">Name, phone and address are kept in the Personal Data Sheet: change them with Edit PDS.</p>
                    <h3 class="employee-dialog-section">Employment</h3>
                <?php endif; ?>
                <div class="form-grid"><?php employee_fields($state, $values, $editing['id'] ?? null, $errors); ?></div>
                <?php if ($editing): ?>
                    <div class="form-grid"><?php employee_login_fields($state, $values, $errors, null); ?></div>
                <?php else: ?>
                    <p class="muted">A temporary HRMS login will be emailed to the address entered above.</p>
                <?php endif; ?>
            </div>
            <div class="modal-foot">
                <a class="btn" data-close-employee data-employee-cancel href="<?= h(page_url($page, $query)) ?>">Cancel</a>
                <a class="btn primary" data-close-employee data-employee-unchanged href="<?= h(page_url($page, $query)) ?>" hidden>Close</a>
                <button class="btn primary employee-save" type="submit">
                    <span class="employee-save-ready"><?= $editing ? 'Save changes' : 'Save employee' ?></span>
                    <span class="employee-save-pending"><span class="employee-save-spinner" aria-hidden="true"></span> Saving…</span>
                </button>
            </div>
        </form>
    </dialog>
    <script src="<?= h(versioned_asset('assets/js/employee-dialog.js')) ?>" defer></script>
    <?php
}


/* The list of employees with its search, filters, Export, Import and Add employee: on the Personal Data Sheet page,
   where a name opens that employee's PDS. Every link and form stays on $page. */
function employee_directory(array $state, string $page): void
{
    $todayStatuses = employee_today_statuses($state);
    $list = employee_list($state, $todayStatuses);
    $filters = array_intersect_key($_GET, array_flip(['q', 'status', 'type', 'todayStatus', 'role']));
    $pagination = paginate($list, 'p', 10);
    $accounts = (array) ($state['accounts'] ?? []);
    $attendanceOptions = ['present' => 'Present today', 'office' => 'In office', 'remote' => 'Remote', 'special_order' => 'On Special Order', 'travel_order' => 'On Travel Order', 'away' => 'Away', 'leave' => 'On leave', 'none' => 'No record', 'offboarded' => 'Offboarded'];
    $active = count(array_filter($state['employees'], function ($e) { return $e['status'] === 'Active'; }));
    ?>
    <div class="page-head">
        <div><h1>Personal Data Sheet</h1><p><?= $active ?> active employee<?= $active === 1 ? '' : 's' ?>. Choose one to see their Personal Data Sheet, or its Employment &amp; access tab for status, roles and leave.</p></div>
        <div class="actions">
            <a class="btn" id="employee-export" href="<?= h(page_url($page, ['export' => 'xlsx'] + $filters)) ?>"><?= icon('download') ?> Export Excel</a>
            <details class="employee-import">
                <summary class="btn"><?= icon('file') ?> Import Excel</summary>
                <div class="employee-import-panel">
                    <strong>Import employee records</strong>
                    <p>Fill in the Excel template, one employee per row. Required: first name, last name and position. Email and start date can be left blank and added later; a blank employment type is taken from the position.</p>
                    <a href="<?= h(page_url($page, ['template' => 1])) ?>">Download Excel template</a>
                    <?php post_form('employee.import', [], false, 'multipart/form-data'); ?>
                    <div class="field"><label for="employeeCsv">Excel file (.xlsx)</label><input class="input" id="employeeCsv" name="employeeCsv" type="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,.csv,text/csv" required></div>
                    <?php end_form('Import employees'); ?>
                    <small>Up to 2 MB and 500 employees. If any row has a problem, nothing is imported and the row is named. A CSV with the same headings works too.</small>
                </div>
            </details>
            <?php add_employee_button($page, array_intersect_key($_GET, ['p' => true]) + $filters); ?>
        </div>
    </div>
    <?php
    $changes = record_changes_recent((int) $state['user']['id'], '-60 days', 10);
    $waiting = count(array_filter($changes, function ($c) { return $c['status'] === 'pending'; }));
    $changesOpen = ($_GET['tab'] ?? '') === 'changes';
    ?>
    <section class="card attendance-tab-workspace" data-slide-tabs="tab">
    <nav class="attendance-tabs" role="tablist" aria-label="Personal Data Sheet sections">
        <button class="attendance-tab" id="pds-tab-list" type="button" role="tab" aria-selected="<?= $changesOpen ? 'false' : 'true' ?>" aria-controls="employee-directory" tabindex="<?= $changesOpen ? '-1' : '0' ?>" data-slide-tab><?= icon('userCheck', 15) ?> PDS</button>
        <button class="attendance-tab" id="pds-tab-changes" type="button" role="tab" aria-selected="<?= $changesOpen ? 'true' : 'false' ?>" aria-controls="changes" tabindex="<?= $changesOpen ? '0' : '-1' ?>" data-slide-tab><?= icon('history', 15) ?> Changes<?php if ($waiting): ?> <span class="badge warn"><?= $waiting ?> waiting for you</span><?php endif; ?></button>
    </nav>
    <section class="web-directory attendance-tab-panel" id="employee-directory" role="tabpanel" aria-labelledby="pds-tab-list" tabindex="0"<?= $changesOpen ? ' hidden' : '' ?>>
        <form class="card-body toolbar" method="get" action="<?= h(page_url($page)) ?>" data-live-search="#employee-count, #employee-results"
            data-live-links="#employee-export, [data-add-employee], #add-employee form">
            <div class="grow employee-search">
                <input class="input" name="q" type="search" autocomplete="off" placeholder="Search by name" aria-label="Search by name" value="<?= h($_GET['q'] ?? '') ?>">
            </div>
            <?php foreach ([
                ['type', 'Employment type', ['' => 'All types'] + options(EMPLOYEE_TYPES), ''],
                ['status', 'Employment status', ['' => 'Everyone', 'Active' => 'Active', 'Offboarded' => 'Inactive'], 'Active'],
                ['todayStatus', 'Today’s attendance', ['' => 'Any status today'] + $attendanceOptions, ''],
                ['role', 'System role', EMPLOYEE_ROLE_FILTERS, ''],
            ] as [$name, $label, $items, $default]): ?>
                <select class="input" name="<?= h($name) ?>" aria-label="<?= h($label) ?>">
                    <?php foreach ($items as $value => $text): ?>
                        <option value="<?= h($value) ?>"<?= ($_GET[$name] ?? $default) === $value ? ' selected' : '' ?>><?= h($text) ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endforeach; ?>
            <noscript><button class="btn">Filter</button></noscript>
            <a class="btn ghost" data-live-clear href="<?= h(page_url($page)) ?>">Clear filters</a>
            <span class="muted" id="employee-count" role="status"><?= count($list) ?> <?= count($list) === 1 ? 'person' : 'people' ?></span>
        </form>
        <div id="employee-results">
        <div class="table-wrap">
            <table class="data">
                <thead><tr><th>Name</th><th>Job title</th><th>Type</th><th>Role</th><th>Start date</th><th>Today</th><th class="num">Actions</th></tr></thead>
                <tbody>
                    <?php if (!$list): ?><tr><td colspan="8"><div class="empty"><strong>No one matches these filters</strong><?php link_to($page, 'Clear filters', [], 'btn sm'); ?></div></td></tr><?php endif; ?>
                    <?php foreach ($pagination['rows'] as $person):
                        $name = employee_name($person);
                        $profile = page_url($page, ['id' => $person['id']]);
                    ?>
                        <tr class="is-clickable" data-row-href="<?= h($profile) ?>">
                            <td class="emp-name"><a class="who" href="<?= h($profile) ?>"><?= person_avatar($name) ?><span><strong><?= h($name) ?></strong><small><?= h($person['email']) ?></small></span></a></td>
                            <td class="emp-title"><?= h($person['title']) ?><span class="emp-phone-only"> · <?= h($person['type']) ?></span></td>
                            <td class="emp-type"><?= h($person['type']) ?></td>
                            <td class="employee-role emp-role"><?php $role = employee_role_of((int) $person['id']); echo $role === 'nologin' ? '<span class="muted">No login</span>' : staff_role_badge($role); ?></td>
                            <td class="tabular emp-start"><?= $person['startDate'] ? '<span class="emp-phone-only">Since </span>' . h((new DateTimeImmutable($person['startDate']))->format('M j, Y')) : '<span class="muted"><span class="emp-phone-only">Start date: </span>Not added yet</span>' ?></td>
                            <td class="emp-today"><?php status_badge($todayStatuses[$person['id']] ?? 'none'); ?></td>
                            <td class="actions"><a class="sq" href="<?= h(page_url($page, ['edit' => $person['id']] + array_intersect_key($_GET, ['p' => true]) + $filters)) ?>" data-edit-employee="<?= html_json($person + ['loginUsername' => $accounts[$person['id']]['username'] ?? '']) ?>" aria-label="<?= h("Edit $name") ?>" title="<?= h("Edit $name") ?>"><?= icon('edit', 14) ?></a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php pagination($pagination, $page, $filters, 'employees'); ?>
        </div>
    </section>
    <?php record_change_hr_panel($changes, $changesOpen); ?>
    </section>
    <script src="<?= h(versioned_asset('assets/js/slide-tabs.js')) ?>" defer></script>
    <script>
        // Clicking anywhere on a person's row opens their PDS, like the other lists (links and buttons keep their own action).
        document.addEventListener('click', function (event) {
            var row = event.target.closest('tr[data-row-href]');
            if (!row || event.target.closest('a, button, input, select, textarea, summary, form')) return;
            if (window.getSelection && String(window.getSelection()).trim() !== '') return;
            window.location.href = row.dataset.rowHref;
        });
    </script>
    <?php
}
