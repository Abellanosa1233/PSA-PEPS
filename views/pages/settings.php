<?php
declare(strict_types=1);

function settings_view(array $state): void
{
    $settings = $state['settings'];
    $isAdmin = is_admin($state['user']) && has_full_hr_access($state['user']);
    $ownProfile = $isAdmin && empty($state['user']['staffRole']);
    ?>
    <div class="settings-layout">
    <?php if ($isAdmin): ?>
    <section class="card web-card settings-organization">
    <h2>Organization</h2>
    <?php
    post_form('settings.save');
    ?>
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
    <?php endif; ?>
    <div class="settings-secondary-grid">
    <?php card('Profile photo', 'settings-profile-photo'); ?>
    <div class="profile-photo-settings">
        <div class="profile-photo-preview">
            <?= person_avatar($state['user']['name'], 'lg', $state['user']['avatarUrl'] ?? null, 'Current profile photo') ?>
            <div><strong><?= h($state['user']['name']) ?></strong><small>Shown beside your name in the header.</small></div>
        </div>
        <?php profile_photo_upload_form(); ?>
        <?php if (!empty($state['user']['avatarUrl'])): ?>
            <?php post_form('profile.photo.remove', [], true); ?>
                <button type="submit" class="btn">Remove photo</button>
            </form>
        <?php endif; ?>
    </div>
    </section>
        <div class="settings-secondary-stack">
    <?php
    card('Account & security', 'settings-account-card');
    ?>
    <p class="settings-card-description"><?= $ownProfile ? 'Manage your display name, role, and password.' : 'Change your password. Your name and position come from your employee record.' ?></p>
    <?php if (!empty($state['user']['mustChangePassword'])): ?>
        <p class="temp-password-note">You’re using the default administrator password. Choose a new one that only you know.</p>
    <?php endif; ?>
    <div class="toolbar settings-account-actions">
        <?php if ($ownProfile): ?>
        <details data-form-dialog="form">
            <summary class="btn">Edit profile</summary>
            <?php
            post_form('profile.save');
            field('name', 'Display name', $state['user']['name']);
            field('role', 'Role title', $state['user']['role']);
            end_form('Save profile');
            ?>
        </details>
        <?php endif; ?>
        <?php account_password_dialog(!empty($state['user']['mustChangePassword'])); ?>
    </div>
    </section>
    <?php
    if (can_manage_roles($state['user'])) roles_access_card();
    if ($isAdmin) {
        card('Employee positions');
        echo '<p class="settings-card-description">Add positions to the employment type dropdown in employee forms.</p>';
        echo '<details class="form-disclosure" data-form-dialog="form"><summary class="btn">Add position</summary>';
        post_form('employee.position.add');
        choice('type', 'Employment type', options(EMPLOYEE_TYPES));
        field('name', 'Position name', '', 'text', true, '', ['maxlength' => '120']);
        field('code', 'Abbreviation', '', 'text', false, '', ['maxlength' => '24']);
        end_form('Add position');
        echo '</details></section>';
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
        hr_company_documents_card($state);
    }
    echo '</div>';
    echo '</div></div>';
}

settings_view($state);
