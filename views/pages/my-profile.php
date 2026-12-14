<?php
/* My profile, following the team's design: identity, employment summary, personal information, the
   Personal Data Sheet, emergency contact, documents and a privacy note. */
$meId = (int) $state['user']['employeeId'];
$people = array_column($state['employees'], null, 'id');
$me = $people[$meId];
?>
<div class="employee-dashboard employee-profile-dashboard">
<div class="page-head">
    <div><h1>My profile</h1></div>
</div>
<?php record_change_pending_note($meId, false); ?>
<?php self_profile_header_card($me, $state['user']['avatarUrl'] ?? null); ?>
<div class="grid employee-dashboard-split">
    <?php self_personal_card($me, true, isset($_GET['edit'])); ?>
    <?php self_employment_card($me, $people); ?>
</div>
<?php self_pds_card($me); ?>
<div class="grid employee-dashboard-split">
    <?php self_documents_card($state, $meId); ?>
    <?php self_emergency_card($me, true); ?>
</div>
<?php self_account_card($me, $state['user'], ($_GET['changePassword'] ?? '') === '1'); ?>
<?php self_protected_card(); ?>
</div>
