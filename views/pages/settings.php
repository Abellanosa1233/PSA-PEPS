<?php
declare(strict_types=1);

function settings_panel_start(string $title): void
{
    echo '<details class="settings-panel"><summary>' . h($title) . '</summary>';
}

function settings_panel_end(): void
{
    echo '</details>';
}

function settings_view(array $state): void
{
    $settings = $state['settings'];
    $isAdmin = is_admin($state['user']) && has_full_hr_access($state['user']);
    $ownProfile = $isAdmin && empty($state['user']['staffRole']);
    $canManageRoles = can_manage_roles($state['user']);
    $profileRole = trim((string) ($state['user']['role'] ?? ''));
    ?>
    <div class="settings-layout" data-settings-root>
        <nav class="settings-tabs" role="tablist" aria-label="Settings sections">
            <button class="settings-tab" id="settings-tab-profile" type="button" role="tab" aria-selected="true" aria-controls="settings-panel-profile" tabindex="0" data-settings-tab>Profile</button>
            <?php if ($isAdmin): ?>
                <button class="settings-tab" id="settings-tab-organization" type="button" role="tab" aria-selected="false" aria-controls="settings-panel-organization" tabindex="-1" data-settings-tab>Organization</button>
            <?php endif; ?>
            <button class="settings-tab" id="settings-tab-access" type="button" role="tab" aria-selected="false" aria-controls="settings-panel-access" tabindex="-1" data-settings-tab>Account &amp; security</button>
            <?php if ($isAdmin): ?>
                <button class="settings-tab" id="settings-tab-admin" type="button" role="tab" aria-selected="false" aria-controls="settings-panel-admin" tabindex="-1" data-settings-tab>Admin tools</button>
            <?php endif; ?>
        </nav>
        <div class="settings-tab-panels">
            <section class="settings-tab-panel" id="settings-panel-profile" role="tabpanel" aria-labelledby="settings-tab-profile" data-settings-panel>
                <div class="settings-profile-hero">
                    <div class="settings-profile-avatar">
                        <?= person_avatar($state['user']['name'], 'lg', $state['user']['avatarUrl'] ?? null, 'Profile photo') ?>
                    </div>
                    <h2><?= h($state['user']['name']) ?></h2>
                    <p><?= h($profileRole !== '' ? $profileRole : 'Account profile') ?></p>
                    <div class="settings-profile-actions">
                        <?php if ($ownProfile): ?>
                            <details data-form-dialog="form">
                                <summary class="btn primary">Edit profile</summary>
                                <?php
                                post_form('profile.save');
                                field('name', 'Display name', $state['user']['name']);
                                field('role', 'Role title', $state['user']['role']);
                                end_form('Save profile');
                                ?>
                            </details>
                        <?php endif; ?>
                        <details data-form-dialog="form">
                            <summary class="btn">Change photo</summary>
                            <?php profile_photo_upload_form(); ?>
                        </details>
                        <?php if (!empty($state['user']['avatarUrl'])): ?>
                            <?php post_form('profile.photo.remove', [], true); ?>
                                <button type="submit" class="btn ghost">Remove photo</button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <?php if (!$ownProfile): ?><small class="settings-profile-note">Your name and position come from your employee record.</small><?php endif; ?>
                </div>
            </section>

            <?php if ($isAdmin): ?>
                <section class="settings-tab-panel" id="settings-panel-organization" role="tabpanel" aria-labelledby="settings-tab-organization" data-settings-panel>
                    <section class="card web-card settings-organization">
                        <h2>Organization</h2>
                        <?php post_form('settings.save'); ?>
                        <fieldset class="settings-fields">
                            <legend>Workspace</legend>
                            <div class="settings-fields-grid">
                                <?php
                                field('company', 'Company name', $settings['company']);
                                field('workspace', 'Workspace name', $settings['workspace']);
                                ?>
                            </div>
                        </fieldset>
                        <fieldset class="settings-fields settings-leave">
                            <legend>Leave allowances (days)</legend>
                            <div class="settings-fields-grid settings-leave-grid">
                                <?php foreach (LEAVE_TYPES as $type) field('allowances[' . $type . ']', $type, $settings['allowances'][$type] ?? 0, 'number'); ?>
                            </div>
                        </fieldset>
                        <fieldset class="settings-fields">
                            <legend>Leave form signatories</legend>
                            <p class="muted">Printed on the Application for Leave and the CDO form. The HR Head certifies leave credits (7.A) and the Office Head approves (7.C).</p>
                            <div class="settings-fields-grid">
                                <?php
                                field('leaveRecommenderName', '7.B Recommendation — name', $settings['leaveRecommenderName'] ?? '', 'text', false, '', ['maxlength' => '80']);
                                field('leaveRecommenderTitle', '7.B Recommendation — position', $settings['leaveRecommenderTitle'] ?? '', 'text', false, '', ['maxlength' => '80']);
                                field('useChapterPresident', 'CDO: USE Chapter President', $settings['useChapterPresident'] ?? '', 'text', false, '', ['maxlength' => '80']);
                                ?>
                            </div>
                        </fieldset>
                        <fieldset class="settings-fields">
                            <legend>Office hours</legend>
                            <div class="settings-fields-grid">
                                <?php
                                field('workStart', 'Starts', $settings['workStart'] ?? '08:00', 'time');
                                field('workEnd', 'Ends', $settings['workEnd'] ?? '17:00', 'time');
                                ?>
                            </div>
                        </fieldset>
                        <div class="settings-actions"><button type="submit" class="btn primary">Save organization</button></div>
                        </form>
                    </section>
                </section>
            <?php endif; ?>

            <section class="settings-tab-panel" id="settings-panel-access" role="tabpanel" aria-labelledby="settings-tab-access" data-settings-panel>
                <div class="settings-access-grid">
                    <?php card('Account & security', 'settings-account-card'); ?>
                    <p class="settings-card-description">Change your password and review your account security.</p>
                    <?php if (!empty($state['user']['mustChangePassword'])): ?>
                        <p class="temp-password-note">You’re using the default administrator password. Choose a new one that only you know.</p>
                    <?php endif; ?>
                    <div class="toolbar settings-account-actions">
                        <?php account_password_dialog(!empty($state['user']['mustChangePassword'])); ?>
                    </div>
                    </section>
                    <?php if ($canManageRoles) roles_access_card(); ?>
                </div>
            </section>

            <?php if ($isAdmin): ?>
                <section class="settings-tab-panel" id="settings-panel-admin" role="tabpanel" aria-labelledby="settings-tab-admin" data-settings-panel>
                    <div class="settings-admin-sections">
        <?php
        settings_panel_start('Employee positions');
        card('Employee positions');
        echo '<p class="settings-card-description">Add positions to the employment type dropdown in employee forms.</p>';
        echo '<details class="form-disclosure" data-form-dialog="form"><summary class="btn">Add position</summary>';
        post_form('employee.position.add');
        choice('type', 'Employment type', options(EMPLOYEE_TYPES));
        field('name', 'Position name', '', 'text', true, '', ['maxlength' => '120']);
        field('code', 'Abbreviation', '', 'text', false, '', ['maxlength' => '24']);
        end_form('Add position');
        echo '</details></section>';
        settings_panel_end();
        settings_panel_start('Official vehicles');
        card('Official vehicles');
        echo '<p class="settings-card-description">Vehicles to pick from on a Special Order. Drivers are the active employees whose position is AA IV – Administrative Aide IV - Driver (Job Order).</p>';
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
        settings_panel_start('Company updates');
        card('Company updates');
        echo '<p class="settings-card-description">Short notices shown to every employee on their Overview, newest first.</p>';
        echo '<details class="form-disclosure" data-form-dialog="form"><summary class="btn primary">Post an update</summary>';
        post_form('announcement.save');
        field('title', 'Headline', '', 'text', true, '', ['maxlength' => '120']);
        field('body', 'Message', '', 'text', false, '', ['maxlength' => '500']);
        end_form('Post update');
        echo '</details>';
        web_table(['Update', 'Posted', 'Actions'], array_map(function ($a) {
            return [
                function () use ($a) { echo '<strong>' . h($a['title']) . '</strong>' . ($a['body'] !== '' ? '<span class="sub">' . h($a['body']) . '</span>' : ''); },
                (new DateTimeImmutable($a['createdAt']))->format('M j, Y'),
                function () use ($a) { confirm_action('announcement.delete', 'Remove', 'Remove this update for everyone?', ['id' => $a['id']]); },
            ];
        }, $state['announcements'] ?? []));
        echo '</section>';
        settings_panel_end();
        settings_panel_start('Company documents');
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
