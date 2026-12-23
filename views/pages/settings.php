<?php
declare(strict_types=1);

/* Settings (HR workspace).
   - Office: agency and office names, leave allowances, leave form signatories, office hours.
   - Roles & access: who holds a role (Office Head, HR Head; see api/lib/roles.php).
   - Employees by position: group people by position, organization or employment type (views/partials/position-list.php).
   - Admin tools: Special Order setup, positions, announcements and office documents.
   People with an employee record change their photo and password on My profile; only the built-in
   administrator account (no employee record) has the Profile and password parts here. */

function settings_panel_start(string $title, bool $open = false): void
{
    echo '<details class="settings-panel"' . ($open ? ' open' : '') . '><summary>' . h($title) . '</summary>';
}

function settings_panel_end(): void
{
    echo '</details>';
}

/* Everyday leave types first; the rest are under "Special leaves". */
const SETTINGS_COMMON_LEAVE = ['Vacation leave', 'Mandatory/forced leave', 'Sick leave', 'Special privilege leave', 'Wellness leave', LEAVE_CDO];

function settings_view(array $state): void
{
    $settings = $state['settings'];
    $fullAccess = is_admin($state['user']) && has_full_hr_access($state['user']);
    $builtInAdmin = empty($state['user']['staffRole']); // the Super Admin account, with no employee record
    $canManageRoles = can_manage_roles($state['user']);
    $profileRole = trim((string) ($state['user']['role'] ?? ''));
    $tabs = [];
    if ($builtInAdmin) $tabs['profile'] = 'Profile';
    if ($fullAccess) $tabs['organization'] = 'Office';
    if ($builtInAdmin) $tabs['access'] = 'Account & security';
    elseif ($canManageRoles) $tabs['access'] = 'Roles & access';
    elseif (staff_level($state['user']) !== '') $tabs['access'] = 'Your role'; // Admin, Secretary, Temporary: only Step down
    if ($fullAccess) $tabs['positions'] = 'Employees by position';
    if ($fullAccess) $tabs['email'] = 'Email notifications';
    if ($fullAccess) $tabs['admin'] = 'Admin tools';
    $importing = isset($tabs['admin']) && !empty($_SESSION['leave_import']); // a workbook waiting for HR to check it
    $defaultTab = '';
    if ($tabs) {
        reset($tabs);
        $defaultTab = (string) key($tabs);
    }
    $first = $importing ? 'admin' : (isset($tabs[(string) ($_GET['tab'] ?? '')]) ? (string) $_GET['tab'] : $defaultTab);
    ?>
    <div class="page-head">
        <div><h1>Settings</h1><p>Office details, leave allowances and the lists used across the system.<?= $builtInAdmin ? '' : ' Your photo, username and password are on <a href="' . h(page_url('my-profile')) . '">My profile</a>.' ?></p></div>
    </div>
    <?php if (!$tabs): ?>
        <section class="card"><div class="empty"><strong>Nothing to set up here for your role</strong><span>Your photo, username and password are on <a href="<?= h(page_url('my-profile')) ?>">My profile</a>.</span></div></section>
        <?php return; endif; ?>
    <div class="settings-layout" data-settings-root>
        <nav class="settings-tabs" role="tablist" aria-label="Settings sections">
            <?php foreach ($tabs as $key => $label): ?>
                <button class="settings-tab" id="settings-tab-<?= $key ?>" type="button" role="tab" aria-selected="<?= $key === $first ? 'true' : 'false' ?>" aria-controls="settings-panel-<?= $key ?>" tabindex="<?= $key === $first ? '0' : '-1' ?>" data-settings-tab><?= h($label) ?></button>
            <?php endforeach; ?>
        </nav>
        <div class="settings-tab-panels">
            <?php if (isset($tabs['profile'])): ?>
            <section class="settings-tab-panel" id="settings-panel-profile" role="tabpanel" aria-labelledby="settings-tab-profile" data-settings-panel>
                <div class="settings-profile-layout">
                    <div class="settings-profile-hero">
                        <div class="settings-profile-avatar">
                            <?= person_avatar($state['user']['name'], 'lg', $state['user']['avatarUrl'] ?? null, 'Profile photo') ?>
                        </div>
                        <h2><?= h($state['user']['name']) ?></h2>
                        <p><?= h($profileRole !== '' ? $profileRole : 'Account profile') ?></p>
                        <div class="settings-profile-actions">
                            <details data-form-dialog="form">
                                <summary class="btn primary">Edit profile</summary>
                                <?php
                                post_form('profile.save');
                                field('name', 'Display name', $state['user']['name']);
                                field('role', 'Role title', $state['user']['role']);
                                end_form('Save profile');
                                ?>
                            </details>
                            <details data-form-dialog="form">
                                <summary class="btn">Change photo</summary>
                                <?php profile_photo_upload_form($state['user']['avatarUrl'] ?? null); ?>
                            </details>
                            <?php if (!empty($state['user']['avatarUrl'])): ?>
                                <?php post_form('profile.photo.remove', [], true); ?>
                                    <button type="submit" class="btn ghost">Remove photo</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php if ($builtInAdmin): ?>
                        <?php card('Administrator password', 'settings-account-card'); ?>
                        <?php if (!empty($state['user']['mustChangePassword'])): ?>
                            <p class="temp-password-note settings-security-warning">You’re using the default administrator password. Choose a new one that only you know.</p>
                        <?php endif; ?>
                        <div class="settings-security-summary">
                            <div class="settings-security-copy">
                                <strong>Administrator sign-in</strong>
                                <p>Update the password used to sign in. You’ll need your current password.</p>
                            </div>
                            <div class="settings-account-actions">
                                <?php account_password_dialog(!empty($state['user']['mustChangePassword'])); ?>
                            </div>
                        </div>
                        </section>
                    <?php endif; ?>
                </div>
            </section>
            <?php endif; ?>

            <?php if (isset($tabs['organization'])): ?>
                <section class="settings-tab-panel" id="settings-panel-organization" role="tabpanel" aria-labelledby="settings-tab-organization" data-settings-panel>
                    <section class="card web-card settings-organization">
                        <h2>Office</h2>
                        <?php post_form('settings.save'); ?>
                        <fieldset class="settings-fields">
                            <legend>Names</legend>
                            <p class="muted">The agency name is printed on Special Orders and reports. Both names show at the top of the sidebar.</p>
                            <div class="settings-fields-grid">
                                <?php
                                field('company', 'Agency name', $settings['company'], 'text', true, '', ['maxlength' => '80']);
                                field('workspace', 'Office name', $settings['workspace'], 'text', true, '', ['maxlength' => '80', 'placeholder' => 'e.g. PSO Misamis Oriental']);
                                ?>
                            </div>
                        </fieldset>
                        <fieldset class="settings-fields settings-leave">
                            <legend>Leave allowances (days a year)</legend>
                            <div class="settings-fields-grid settings-leave-grid">
                                <?php foreach (SETTINGS_COMMON_LEAVE as $type) field('allowances[' . $type . ']', $type, $settings['allowances'][$type] ?? 0, 'number', true, '', ['min' => '0', 'max' => '365']); ?>
                            </div>
                            <details class="settings-more-leave">
                                <summary>Special leaves <span class="muted">(maternity, paternity, solo parent, study and others)</span></summary>
                                <div class="settings-fields-grid settings-leave-grid">
                                    <?php foreach (LEAVE_TYPES as $type) if (!in_array($type, SETTINGS_COMMON_LEAVE, true) && $type !== LEAVE_CTO /* COC hours, per employee */) field('allowances[' . $type . ']', $type, $settings['allowances'][$type] ?? 0, 'number', true, '', ['min' => '0', 'max' => '365']); ?>
                                </div>
                            </details>
                        </fieldset>
                        <fieldset class="settings-fields">
                            <legend>Leave form signatories</legend>
                            <p class="muted">Printed on the Application for Leave and the CDO form. The HR Head certifies leave credits (7.A) and the Office Head approves (7.C); they come from Roles &amp; access.</p>
                            <div class="settings-fields-grid">
                                <?php
                                field('leaveRecommenderName', '7.B Recommendation — name', $settings['leaveRecommenderName'] ?? '', 'text', false, '', ['maxlength' => '80']);
                                field('leaveRecommenderTitle', '7.B Recommendation — position', $settings['leaveRecommenderTitle'] ?? '', 'text', false, '', ['maxlength' => '80']);
                                field('useChapterPresident', 'CDO: USE Chapter President', $settings['useChapterPresident'] ?? '', 'text', false, '', ['maxlength' => '80']);
                                ?>
                            </div>
                        </fieldset>
                        <fieldset class="settings-fields">
                            <legend>Office hours — general shift</legend>
                            <p class="muted">Everyone’s schedule, used for lates, undertime and half days. Now: <strong><?= h(office_hours_text($settings)) ?></strong>.</p>
                            <div class="settings-fields-grid settings-shift-grid">
                                <?php field('workStart', 'Morning starts', $settings['workStart'] ?? '08:00', 'time'); ?>
                                <div class="field settings-lunch"><span>Lunch break</span><strong><?= h((new DateTimeImmutable('2000-01-01 ' . OFFICE_LUNCH_START))->format('g:i A') . ' – ' . (new DateTimeImmutable('2000-01-01 ' . OFFICE_LUNCH_END))->format('g:i A')) ?></strong><small class="hint">Fixed for now.</small></div>
                                <?php field('workEnd', 'Afternoon ends', $settings['workEnd'] ?? '17:00', 'time'); ?>
                            </div>
                            <p class="muted settings-shift-note">Shifts for other employment types can be added here once their hours are known.</p>
                        </fieldset>
                        <div class="settings-actions"><button type="submit" class="btn primary">Save office settings</button></div>
                        </form>
                    </section>
                </section>
            <?php endif; ?>

            <?php if (isset($tabs['access'])): ?>
            <section class="settings-tab-panel" id="settings-panel-access" role="tabpanel" aria-labelledby="settings-tab-access" data-settings-panel>
                <div class="settings-access-grid is-single">
                    <?php if ($canManageRoles) roles_access_card($state); ?>
                    <?php if (!$builtInAdmin && !$canManageRoles): ?>
                        <?php card('Your role', 'settings-roles-card'); ?>
                        <p class="settings-card-description">What you can do in the HR screens. Roles are given by the HR Head or the Office Head; step down here to go back to employee access.</p>
                        <?php your_role_strip($state); ?>
                        <p class="muted system-access-hint"><?= h(STAFF_ROLE_HINTS[staff_level($state['user'])] ?? '') ?></p>
                        </section>
                    <?php endif; ?>
                </div>
            </section>
            <?php endif; ?>

            <?php if (isset($tabs['positions'])): require_once __DIR__ . '/../partials/position-list.php'; ?>
            <section class="settings-tab-panel" id="settings-panel-positions" role="tabpanel" aria-labelledby="settings-tab-positions" data-settings-panel>
                <div class="settings-access-grid is-single"><?php position_list_card($state); ?></div>
            </section>
            <?php endif; ?>

            <?php if (isset($tabs['email'])): ?>
                <section class="settings-tab-panel" id="settings-panel-email" role="tabpanel" aria-labelledby="settings-tab-email" data-settings-panel>
                    <?php email_settings_panel($state['user']); ?>
                </section>
            <?php endif; ?>

            <?php if (isset($tabs['admin'])): ?>
                <section class="settings-tab-panel" id="settings-panel-admin" role="tabpanel" aria-labelledby="settings-tab-admin" data-settings-panel>
                    <div class="settings-admin-sections">
        <?php
        // Special Orders: the vehicles to pick from, and where SO numbering is set.
        settings_panel_start('Special Orders');
        card('Official vehicles');
        echo '<p class="settings-card-description">Vehicles to pick from on a Special Order. Drivers are the active employees whose position is AA IV – Administrative Aide IV - Driver (Job Order). '
            . 'SO numbering is set on the <a href="' . h(page_url('special-orders')) . '">Special Orders</a> page (SO numbering).</p>';
        echo '<details class="form-disclosure" data-form-dialog="form"><summary class="btn">Add vehicle</summary>';
        post_form('vehicle.add');
        field('plate', 'Plate number', '', 'text', true, '', ['maxlength' => '20', 'placeholder' => 'e.g. SAA 1234']);
        field('name', 'Vehicle', '', 'text', false, '', ['maxlength' => '80', 'placeholder' => 'e.g. Toyota Hilux (white)']);
        end_form('Add vehicle');
        echo '</details>';
        web_table(['Plate number', 'Vehicle', 'Actions'], array_map(function ($v) {
            return [
                function () use ($v) { echo '<strong>' . h($v['plate']) . '</strong>'; },
                $v['name'] !== '' ? $v['name'] : '—',
                function () use ($v) { confirm_action('vehicle.delete', 'Remove', 'Remove ' . $v['plate'] . ' from the vehicle list? Special Orders that already use it keep the plate number.', ['id' => $v['id']]); },
            ];
        }, official_vehicles()));
        echo '</section>';
        settings_panel_end();

        settings_leave_import_panel($state, $importing);

        // People: positions added to the built-in list, so they can be seen and removed.
        settings_panel_start('Employee positions');
        card('Employee positions');
        echo '<p class="settings-card-description">The position dropdown on an employee’s record has the standard PSA positions for each employment type. Add any others here; removing one only takes it off the dropdown, and people who hold it keep their title.</p>';
        echo '<details class="form-disclosure" data-form-dialog="form"><summary class="btn">Add position</summary>';
        post_form('employee.position.add');
        choice('type', 'Employment type', options(EMPLOYEE_TYPES));
        field('name', 'Position name', '', 'text', true, '', ['maxlength' => '120']);
        field('code', 'Abbreviation', '', 'text', false, '', ['maxlength' => '24']);
        end_form('Add position');
        echo '</details>';
        $custom = employee_custom_positions();
        if ($custom) {
            web_table(['Position', 'Employment type', 'Actions'], array_map(function ($p) {
                return [
                    function () use ($p) { echo '<strong>' . h($p['name']) . '</strong>' . ($p['code'] !== '' ? '<span class="sub">' . h($p['code']) . '</span>' : ''); },
                    $p['type'],
                    function () use ($p) { confirm_action('employee.position.delete', 'Remove', 'Remove ' . $p['name'] . ' (' . $p['type'] . ') from the position list? People who hold it keep their title.', ['id' => $p['id']]); },
                ];
            }, $custom));
        } else {
            echo '<p class="muted settings-empty-note">No positions added yet; the dropdown has the standard list only.</p>';
        }
        echo '</section>';
        settings_panel_end();

        settings_panel_start('Announcements');
        card('Announcements');
        echo '<p class="settings-card-description">Short notices shown to every employee on their Overview, newest first.</p>';
        echo '<details class="form-disclosure" data-form-dialog="form"><summary class="btn primary">Post an announcement</summary>';
        post_form('announcement.save');
        field('title', 'Headline', '', 'text', true, '', ['maxlength' => '120']);
        field('body', 'Message', '', 'text', false, '', ['maxlength' => '500']);
        end_form('Post announcement');
        echo '</details>';
        web_table(['Announcement', 'Posted', 'Actions'], array_map(function ($a) {
            return [
                function () use ($a) { echo '<strong>' . h($a['title']) . '</strong>' . ($a['body'] !== '' ? '<span class="sub">' . h($a['body']) . '</span>' : ''); },
                (new DateTimeImmutable($a['createdAt']))->format('M j, Y'),
                function () use ($a) { confirm_action('announcement.delete', 'Remove', 'Remove this announcement for everyone?', ['id' => $a['id']]); },
            ];
        }, $state['announcements'] ?? []));
        echo '</section>';
        settings_panel_end();

        settings_panel_start('Office documents');
        hr_company_documents_card($state);
        settings_panel_end();
        ?>
                    </div>
                </section>
            <?php endif; ?>
        </div>
    </div>
    <script src="<?= h(versioned_asset('assets/js/settings-tabs.js')) ?>" defer></script>
    <?php
}

settings_view($state);

/* Admin tools › Leave monitoring workbook (api/lib/leave-import.php): upload the office's workbook, check who each name
   is, then import the credits, COC batches and leave taken. */
function settings_leave_import_panel(array $state, bool $importing): void
{
    settings_panel_start('Leave monitoring workbook', $importing);
    card('Leave monitoring workbook');
    $import = $_SESSION['leave_import'] ?? null;
    if (!$import) {
        echo '<p class="settings-card-description">Bring in the office’s leave monitoring workbook (.xlsx): each person’s vacation and sick leave earned, their COC batches, and the leave in its logs. '
            . 'You’ll see who each name was matched to before anything is saved. Leave already on record isn’t added twice.</p>';
        post_form('leave.import.preview', [], false, 'multipart/form-data');
        echo '<label class="field"><span>Workbook (.xlsx)</span><input class="input" type="file" name="workbook" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required></label>';
        end_form('Read workbook');
        echo '</section>';
        settings_panel_end();
        return;
    }
    leave_import_review($state);
    echo '</section>';
    settings_panel_end();
}
