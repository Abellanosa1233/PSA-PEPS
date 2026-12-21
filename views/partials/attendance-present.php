<?php
/* "Who is in today" on HR's Attendance page, from attendance_presence (api/lib/dtr.php), or who was in on an earlier day, from
   attendance_presence_on (the day opened from the calendar). Today's is also sent on its own by the route
   attendance-live: the page then swaps in the parts marked data-presence-part. */
function attendance_presence_card(array $presence): void
{
    $date = $presence['date'] ?? null; // null: today
    $labels = $date === null ? PRESENCE_LABELS : array_diff_key(PRESENCE_LABELS, ['out' => 1, 'away' => 1]); // a finished day has neither
    $counts = array_count_values(array_column($presence['rows'], 1));
    $totals = [];
    foreach ($labels as $key => [$label]) if (isset($counts[$key]) || $key === 'present') $totals[] = ($counts[$key] ?? 0) . ' ' . strtolower($label);
    ?>
    <div class="card-head attendance-register-head" data-presence-part="head">
        <div>
            <h3 id="attendance-presence-title"><?= $date === null ? 'Who is in today' : 'Who was in on <span class="attendance-date-mark">' . h(date('l, F j', strtotime($date))) . '</span>' ?></h3>
            <p><?= h(implode(' · ', $totals)) ?></p>
        </div>
        <?php if ($date === null): ?><p><?= $presence['scan'] !== null ? 'Last scanner time imported: ' . h(date('g:i A', strtotime($presence['scan']))) : 'No scanner log imported today' ?></p><?php endif; ?>
    </div>
    <div class="card-body toolbar attendance-directory-filter">
        <div class="grow employee-search"><input autocomplete="off" class="input" type="search" placeholder="Find a person" aria-label="Find a person in this list"></div>
        <select class="input" aria-label="Status">
            <option value="">Everyone</option>
            <?php foreach ($labels as $key => [$label]): ?><option value="<?= h($key) ?>"><?= h($label) ?></option><?php endforeach; ?>
        </select>
        <span class="attendance-match-count" role="status"></span>
    </div>
    <div class="table-wrap attendance-table-wrap">
        <table class="data attendance-table presence-table">
            <thead><tr><th scope="col">Employee</th><th scope="col">Status</th><th scope="col">Details</th></tr></thead>
            <tbody data-presence-part="rows">
                <?php foreach ($presence['rows'] as [$person, $key, $detail]): $name = employee_name($person); [$label, $tone] = PRESENCE_LABELS[$key]; ?>
                    <tr data-status="<?= h($key) ?>">
                        <td><div class="who"><?= person_avatar($name) ?><span><strong><?= h($name) ?></strong><small><?= h($person['title']) ?></small></span></div></td>
                        <td><span class="badge <?= $tone === 'plain' ? 'is-plain' : h($tone) ?>"><?= h($label) ?></span></td>
                        <td><?= h($detail) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <div class="empty" data-presence-none hidden><strong>Nobody matches</strong></div>
    </div>
    <nav class="card-foot list-pagination" aria-label="Pages of this list" hidden><span></span><div class="toolbar"></div></nav>
    <?php
}
