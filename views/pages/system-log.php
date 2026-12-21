<?php
declare(strict_types=1);

/* System log (api/lib/system-log.php): who changed what, newest first. Read-only. */
function system_log_view(array $state): void
{
    $filters = system_log_filters();
    $size = 15;
    $total = system_log_count($filters);
    $pages = max(1, (int) ceil($total / $size));
    $current = max(1, min($pages, (int) ($_GET['p'] ?? 1)));
    $rows = system_log_rows($filters, $size, ($current - 1) * $size);
    $query = array_filter(array_diff_key($filters, ['hideSuper' => true]), function ($v) { return $v !== '' && $v !== 0; });
    $employees = [];
    foreach ($state['employees'] as $e) $employees[$e['id']] = employee_name($e);
    asort($employees);
    $outcomes = ['done' => 'Done', 'blocked' => 'Refused (no permission)', 'failed' => 'Failed sign-in'];
    ?>
    <div class="page-head">
        <div><h1>System log</h1><p>Every change made in the system: who did it, with which role, to whom and when. Entries can’t be edited or deleted.</p></div>
        <div class="actions">
            <a class="btn" id="system-log-export" href="<?= h(page_url('system-log', $query + ['export' => 'csv'])) ?>"><?= icon('download') ?> Download CSV</a>
        </div>
    </div>

    <section class="card system-log-filters">
        <div class="card-body">
            <form method="get" action="<?= h(page_url('system-log')) ?>" class="web-fields" data-live-search=".system-log-card" data-live-links="#system-log-export">
                <?php field('q', 'Search', $filters['q'], 'search', false, '', ['placeholder' => 'Search by name']); ?>
                <?php choice('category', 'Area', ['' => 'All areas'] + options(SYSTEM_LOG_CATEGORIES), $filters['category']); ?>
                <?php choice('emp', 'Employee', ['' => 'Anyone'] + $employees, $filters['emp'] ?: ''); ?>
                <?php choice('outcome', 'Result', ['' => 'Any result'] + $outcomes, $filters['outcome']); ?>
                <?php field('from', 'From', $filters['from'], 'date', false); ?>
                <?php field('to', 'To', $filters['to'], 'date', false); ?>
                <div class="system-log-filter-actions">
                    <noscript><button type="submit" class="btn primary">Apply filters</button></noscript>
                    <a class="btn" data-live-clear href="<?= h(page_url('system-log')) ?>"<?= $query ? '' : ' hidden' ?>>Clear filters</a>
                </div>
            </form>
        </div>
    </section>

    <section class="card system-log-card">
        <div class="table-wrap">
            <table class="data system-log-table">
                <thead><tr><th scope="col">When</th><th scope="col">Who</th><th scope="col">Area</th><th scope="col">What happened</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $r):
                    $when = new DateTimeImmutable($r['created_at']); ?>
                    <tr class="system-log-<?= h($r['outcome']) ?>">
                        <td class="system-log-when"><strong><?= h($when->format('M j, Y')) ?></strong><span class="sub"><?= h($when->format('g:i:s A')) ?></span></td>
                        <td><strong><?= h($r['actor_name']) ?></strong><span class="sub"><?= h($r['actor_role']) ?></span></td>
                        <td><span class="badge plain"><?= h($r['category']) ?></span></td>
                        <td class="system-log-summary">
                            <?php if ($r['outcome'] === 'blocked'): ?><span class="badge bad">Refused</span>
                            <?php elseif ($r['outcome'] === 'failed'): ?><span class="badge warn">Failed</span><?php endif; ?>
                            <?= h($r['summary']) ?>
                            <?php if ($r['target_emp_id'] && isset($employees[(int) $r['target_emp_id']])): ?>
                                <a class="sub" href="<?= h(page_url('system-log', ['emp' => (int) $r['target_emp_id']])) ?>">History of <?= h($employees[(int) $r['target_emp_id']]) ?></a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$rows): ?><tr><td colspan="4"><?= $query ? 'Nothing matches these filters.' : 'Nothing has been recorded yet. Changes are logged from now on.' ?></td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php pagination(['total' => $total, 'current' => $current, 'pages' => $pages, 'first' => $total ? ($current - 1) * $size + 1 : 0, 'last' => min($current * $size, $total)], 'system-log', $query, 'entries'); ?>
    </section>
    <?php
}

system_log_view($state);
