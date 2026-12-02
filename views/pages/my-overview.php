<?php
/* Employee home page (employee accounts see this instead of HR's Overview). */
$me = (int) $state['user']['employeeId'];
$firstName = trim($state['user']['name']);
$firstName = $firstName === '' ? 'Employee' : explode(' ', $firstName)[0];
$hour = (int) date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
?>
<div class="employee-dashboard employee-overview">
<div class="page-head">
    <div><h1><?= h("$greeting, $firstName") ?></h1><p>Manage your workday, leave, attendance, and updates.</p></div>
    <div class="actions"><a class="btn primary" href="<?= h(page_url('request-leave')) ?>"><?= icon('plus') ?> Request leave</a></div>
</div>
<?php self_leave_cards($state, $me); ?>
<div class="grid employee-dashboard-split">
    <?php self_leave_requests_card($state, $me, 3); ?>
    <?php self_today_attendance_card($state, $me); ?>
</div>
<div class="grid employee-overview-bottom">
    <?php self_schedule_card($state); ?>
    <?php self_company_updates_card($state); ?>
</div>
</div>
