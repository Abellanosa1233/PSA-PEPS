<?php
/* Employee My profile, organized into tabbed sections for overview, PDS, documents and account details. */
$meId = (int) $state['user']['employeeId'];
$people = array_column($state['employees'], null, 'id');
$me = $people[$meId];
$profileTabs = [
    'overview' => 'Overview',
    'pds' => 'Personal Data Sheet',
    'documents' => 'Documents & contacts',
    'account' => 'Account & privacy',
];
$profileTab = (string) ($_GET['tab'] ?? (($_GET['changePassword'] ?? '') === '1' ? 'account' : 'overview'));
if (!isset($profileTabs[$profileTab])) $profileTab = 'overview';
?>
<div class="employee-dashboard employee-profile-dashboard">
<div class="page-head">
    <div><h1>My profile</h1></div>
</div>
<?php record_change_pending_note($meId, false); ?>
<div class="settings-layout employee-profile-sections" data-settings-root>
    <nav class="settings-tabs" role="tablist" aria-label="My profile sections">
        <?php foreach ($profileTabs as $key => $label): ?>
            <button class="settings-tab" id="settings-tab-<?= h($key) ?>" type="button" role="tab" aria-selected="<?= $key === $profileTab ? 'true' : 'false' ?>" aria-controls="settings-panel-<?= h($key) ?>" tabindex="<?= $key === $profileTab ? '0' : '-1' ?>" data-settings-tab><?= h($label) ?></button>
        <?php endforeach; ?>
    </nav>
    <div class="settings-tab-panels">
        <section class="settings-tab-panel" id="settings-panel-overview" role="tabpanel" aria-labelledby="settings-tab-overview" data-settings-panel<?= $profileTab !== 'overview' ? ' hidden' : '' ?>>
            <?php self_profile_header_card($me, $state['user']['avatarUrl'] ?? null); ?>
            <div class="grid employee-dashboard-split">
                <?php self_personal_card($me, true, isset($_GET['edit'])); ?>
                <?php self_employment_card($me, $people); ?>
            </div>
        </section>
        <section class="settings-tab-panel" id="settings-panel-pds" role="tabpanel" aria-labelledby="settings-tab-pds" data-settings-panel<?= $profileTab !== 'pds' ? ' hidden' : '' ?>>
            <?php self_pds_card($me); ?>
        </section>
        <section class="settings-tab-panel" id="settings-panel-documents" role="tabpanel" aria-labelledby="settings-tab-documents" data-settings-panel<?= $profileTab !== 'documents' ? ' hidden' : '' ?>>
            <div class="grid employee-dashboard-split">
                <?php self_documents_card($state, $meId); ?>
                <?php self_emergency_card($me, true); ?>
            </div>
        </section>
        <section class="settings-tab-panel" id="settings-panel-account" role="tabpanel" aria-labelledby="settings-tab-account" data-settings-panel<?= $profileTab !== 'account' ? ' hidden' : '' ?>>
            <?php self_account_card($me, $state['user'], ($_GET['changePassword'] ?? '') === '1'); ?>
            <?php self_protected_card(); ?>
        </section>
    </div>
</div>
</div>
<script src="<?= h(versioned_asset('assets/js/settings-tabs.js')) ?>" defer></script>
