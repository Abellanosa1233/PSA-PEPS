<?php
declare(strict_types=1);

/* Settings › Employees by position: everyone under their position, from the highest to the lowest (PSA_POSITION_RANK).
   A position not in that ranking (one HR added) comes after it, A–Z, and people with none come last. */
function position_list_card(array $state): void
{
    $search = trim((string) ($_GET['positionQ'] ?? ''));
    $type = (string) ($_GET['positionType'] ?? '');
    $status = (string) ($_GET['positionStatus'] ?? '');

    $people = array_values(array_filter($state['employees'], function ($e) use ($search, $type, $status) {
        $active = $e['status'] === 'Active';
        if ($status === '' && $search === '' && !$active) return false; // a search finds people who left too, as in Roles & access
        if ($status === 'inactive' && $active) return false;
        if ($type !== '' && $e['type'] !== $type) return false;
        return $search === '' || mb_stripos(employee_name($e), $search) !== false;
    }));
    $titles = array_values(array_unique(array_filter(array_map(function ($e) { return trim((string) $e['title']); }, $people))));
    $order = array_flip(sort_positions_by_rank($titles));
    usort($people, function ($a, $b) use ($order) {
        return [$order[trim((string) $a['title'])] ?? PHP_INT_MAX, $a['status'] !== 'Active', mb_strtolower(employee_name($a))]
            <=> [$order[trim((string) $b['title'])] ?? PHP_INT_MAX, $b['status'] !== 'Active', mb_strtolower(employee_name($b))];
    });
    $held = array_count_values(array_map(function ($e) { return trim((string) $e['title']); }, $people));

    card('Employees by position', 'settings-roles-card');
    echo '<p class="settings-card-description">Everyone under their position, from the highest to the lowest. Choose a name to open their record, where their position can be changed.</p>';
    echo '<form method="get" action="' . h(page_url('preferences')) . '" class="settings-access-filters" data-live-search="[data-position-count], #position-results"><input type="hidden" name="tab" value="positions">'
        . '<input class="input" type="search" name="positionQ" autocomplete="off" value="' . h($search) . '" placeholder="Search by name" aria-label="Search by name">'
        . '<select class="input" name="positionType" aria-label="Employment type">';
    foreach (['' => 'All types'] + options(EMPLOYEE_TYPES) as $value => $label) echo '<option value="' . h($value) . '"' . ($type === (string) $value ? ' selected' : '') . '>' . h($label) . '</option>';
    echo '</select><select class="input" name="positionStatus" aria-label="Status">';
    foreach (['' => 'Active', 'inactive' => 'Inactive', 'all' => 'Active and inactive'] as $value => $label) echo '<option value="' . h($value) . '"' . ($status === $value ? ' selected' : '') . '>' . h($label) . '</option>';
    echo '</select><noscript><button class="btn" type="submit">Filter</button></noscript>';
    echo '<a class="btn ghost" data-live-clear href="' . h(page_url('preferences', ['tab' => 'positions'])) . '"' . ($search !== '' || $type !== '' || $status !== '' ? '' : ' hidden') . '>Clear</a>';
    echo '<span class="muted" role="status" data-position-count>' . count($people) . ' ' . (count($people) === 1 ? 'person' : 'people') . '</span></form>';

    $list = paginate($people, 'positionPage', 10);
    echo '<div id="position-results"><div class="table-wrap"><table class="data position-list-table"><thead><tr><th scope="col">Employee</th><th scope="col">Employment type</th><th scope="col">Salary grade</th></tr></thead>';
    if (!$list['rows']) echo '<tbody><tr><td colspan="3"><div class="empty"><strong>No one matches</strong></div></td></tr></tbody>';
    $current = null;
    foreach ($list['rows'] as $e) {
        $title = trim((string) $e['title']);
        if ($title !== $current) { // also at the top of a page that continues a position
            echo ($current === null ? '' : '</tbody>') . '<tbody><tr class="position-list-group"><th scope="rowgroup" colspan="3">' . h($title !== '' ? $title : 'No position yet')
                . ' <span>' . $held[$title] . ' ' . ($held[$title] === 1 ? 'person' : 'people') . '</span></th></tr>';
            $current = $title;
        }
        $name = employee_name($e);
        echo '<tr><td><span class="settings-access-person">' . person_avatar($name, 'sm') . '<span><a href="' . h(page_url('pds', ['id' => $e['id'], 'tab' => 'record'])) . '"><strong>' . h($name) . '</strong></a>'
            . ($e['status'] === 'Active' ? '' : ' <span class="badge bad">Inactive</span>') . '</span></span></td><td>' . h($e['type'] ?: '—') . '</td><td>'
            . (!empty($e['salaryGrade']) ? 'SG ' . (int) $e['salaryGrade'] : '<span class="muted">—</span>') . '</td></tr>';
    }
    if ($current !== null) echo '</tbody>';
    echo '</table></div>';
    pagination($list, 'preferences', array_filter(['tab' => 'positions', 'positionQ' => $search, 'positionType' => $type, 'positionStatus' => $status]), 'people', 'positionPage');
    echo '</div></section>';
}
