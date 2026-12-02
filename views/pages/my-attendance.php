<?php
/* My attendance page: current status, weekly log, support cards, and DTR. */
$me = (int) $state['user']['employeeId'];
$openCorrection = isset($_GET['correct']);
?>
<div class="employee-dashboard my-attendance-page">
<div class="page-head">
    <div><h1>My attendance</h1><p>Start with today’s status and clock action, then review your monthly and weekly records.</p></div>
    <div class="actions"><a class="btn primary" href="<?= h(page_url('my-attendance', ['correct' => 1])) ?>#correction">Request correction</a></div>
</div>
<div class="my-attendance-overview">
    <div class="my-attendance-current">
        <?php self_today_attendance_card($state, $me, true, false); ?>
    </div>
    <?php self_attendance_summary($state, $me); ?>
</div>
<?php self_attendance_log($state, $me); ?>
<div class="grid my-attendance-support">
    <?php self_week_tiles($state, $me); ?>
    <div class="my-attendance-side">
        <?php self_correction_card($state, $me, $openCorrection); ?>
        <?php dtr_card_form($me, true); ?>
    </div>
</div>
</div>
