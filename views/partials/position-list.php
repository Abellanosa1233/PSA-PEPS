<?php
declare(strict_types=1);

/* Settings › Employees by position: group by position, department or employment type. Within positions,
   the PSA_POSITION_RANK order is used; custom positions follow A–Z, and people without a position come last. */
function position_list_card(array $state): void
{
    $search = trim((string) ($_GET['positionQ'] ?? ''));
    $type = (string) ($_GET['positionType'] ?? '');
    $status = (string) ($_GET['positionStatus'] ?? '');
    $groupBy = (string) ($_GET['positionGroup'] ?? 'position');
    if (!in_array($groupBy, ['position', 'department', 'type'], true)) $groupBy = 'position';

    $people = array_values(array_filter($state['employees'], function ($e) use ($search, $type, $status) {
        $active = $e['status'] === 'Active';
        if ($status === '' && $search === '' && !$active) return false; // a search finds people who left too, as in Roles & access
        if ($status === 'inactive' && $active) return false;
        if ($type !== '' && $e['type'] !== $type) return false;
        return $search === '' || mb_stripos(employee_name($e), $search) !== false;
    }));
    $titles = array_values(array_unique(array_filter(array_map(function ($e) { return trim((string) $e['title']); }, $people))));
    $positionOrder = array_flip(sort_positions_by_rank($titles));
    $typeOrder = array_flip(EMPLOYEE_TYPES);
    $groupFor = function (array $employee) use ($groupBy): string {
        if ($groupBy === 'department') return trim((string) ($employee['department'] ?? '')) ?: 'Unassigned';
        if ($groupBy === 'type') return trim((string) ($employee['type'] ?? '')) ?: 'Not set';
        return trim((string) ($employee['title'] ?? '')) ?: 'No position yet';
    };
    usort($people, function ($a, $b) use ($groupBy, $groupFor, $positionOrder, $typeOrder) {
        $groupA = $groupFor($a);
        $groupB = $groupFor($b);
        if ($groupBy === 'department') {
            $groupSortA = [$groupA === 'Unassigned', mb_strtolower($groupA)];
            $groupSortB = [$groupB === 'Unassigned', mb_strtolower($groupB)];
        } elseif ($groupBy === 'type') {
            $groupSortA = [$typeOrder[$groupA] ?? PHP_INT_MAX, mb_strtolower($groupA)];
            $groupSortB = [$typeOrder[$groupB] ?? PHP_INT_MAX, mb_strtolower($groupB)];
        } else {
            $groupSortA = [$positionOrder[$groupA] ?? PHP_INT_MAX, mb_strtolower($groupA)];
            $groupSortB = [$positionOrder[$groupB] ?? PHP_INT_MAX, mb_strtolower($groupB)];
        }
        if ($groupSortA !== $groupSortB) return $groupSortA <=> $groupSortB;

        $titleA = trim((string) $a['title']);
        $titleB = trim((string) $b['title']);
        return [
            $groupBy === 'position' ? 0 : ($positionOrder[$titleA] ?? PHP_INT_MAX),
            $a['status'] !== 'Active',
            mb_strtolower(employee_name($a)),
        ] <=> [
            $groupBy === 'position' ? 0 : ($positionOrder[$titleB] ?? PHP_INT_MAX),
            $b['status'] !== 'Active',
            mb_strtolower(employee_name($b)),
        ];
    });
    $held = [];
    foreach ($people as $employee) {
        $groupName = $groupFor($employee);
        $held[$groupName] = ($held[$groupName] ?? 0) + 1;
    }

    $groupOptions = ['position' => 'Position', 'department' => 'Organization / department', 'type' => 'Employment type'];
    $cardTitle = ['position' => 'Employees by position', 'department' => 'Employees by organization', 'type' => 'Employees by employment type'][$groupBy];
    $description = [
        'position' => 'Everyone under their position, from the highest to the lowest. Choose a name to open their record, where their position can be changed.',
        'department' => 'Employees grouped by organization or department, with positions ordered from highest to lowest within each group.',
        'type' => 'Employees grouped by employment type, with positions ordered from highest to lowest within each group.',
    ][$groupBy];
    $headers = ['Employee'];
    if ($groupBy === 'department') $headers[] = 'Position';
    if ($groupBy === 'type') $headers[] = 'Position';
    if ($groupBy === 'position') $headers[] = 'Employment type';
    if ($groupBy === 'department') $headers[] = 'Employment type';
    if ($groupBy === 'type') $headers[] = 'Organization / department';
    $headers[] = 'Salary grade';

    echo '<section class="card web-card settings-roles-card position-list-card"><h2 id="position-list-title">' . h($cardTitle) . '</h2>';
    echo '<p class="settings-card-description" id="position-list-description">' . h($description) . '</p>';
    echo '<form method="get" action="' . h(page_url('preferences')) . '" class="settings-access-filters" data-live-search="[data-position-count], #position-results, #position-list-title, #position-list-description"><input type="hidden" name="tab" value="positions">'
        . '<input class="input" type="search" name="positionQ" autocomplete="off" value="' . h($search) . '" placeholder="Search by name" aria-label="Search by name">'
        . '<select class="input" name="positionGroup" aria-label="Group by">';
    foreach ($groupOptions as $value => $label) echo '<option value="' . h($value) . '"' . ($groupBy === $value ? ' selected' : '') . '>' . h($label) . '</option>';
    echo '</select><select class="input" name="positionType" aria-label="Employment type">';
    foreach (['' => 'All types'] + options(EMPLOYEE_TYPES) as $value => $label) echo '<option value="' . h($value) . '"' . ($type === (string) $value ? ' selected' : '') . '>' . h($label) . '</option>';
    echo '</select><select class="input" name="positionStatus" aria-label="Status">';
    foreach (['' => 'Active', 'inactive' => 'Inactive', 'all' => 'Active and inactive'] as $value => $label) echo '<option value="' . h($value) . '"' . ($status === $value ? ' selected' : '') . '>' . h($label) . '</option>';
    echo '</select><noscript><button class="btn" type="submit">Filter</button></noscript>';
    echo '<a class="btn ghost" data-live-clear href="' . h(page_url('preferences', ['tab' => 'positions'])) . '"' . ($search !== '' || $type !== '' || $status !== '' || $groupBy !== 'position' ? '' : ' hidden') . '>Clear</a>';
    echo '<span class="muted" role="status" data-position-count>' . count($people) . ' ' . (count($people) === 1 ? 'person' : 'people') . '</span></form>';

    echo '<div id="position-results"><div class="table-wrap"><table class="data position-list-table"><thead><tr>';
    foreach ($headers as $header) echo '<th scope="col">' . h($header) . '</th>';
    echo '</tr></thead>';
    if (!$people) echo '<tbody><tr><td colspan="' . count($headers) . '"><div class="empty"><strong>No one matches</strong></div></td></tr></tbody>';
    $current = null;
    foreach ($people as $e) {
        $groupName = $groupFor($e);
        if ($groupName !== $current) {
            echo ($current === null ? '' : '</tbody>') . '<tbody><tr class="position-list-group"><th scope="rowgroup" colspan="' . count($headers) . '">' . h($groupName)
                . ' <span>' . $held[$groupName] . ' ' . ($held[$groupName] === 1 ? 'person' : 'people') . '</span></th></tr>';
            $current = $groupName;
        }
        $name = employee_name($e);
        echo '<tr><td><span class="settings-access-person">' . person_avatar($name, 'sm') . '<span><a href="' . h(page_url('pds', ['id' => $e['id'], 'tab' => 'record'])) . '"><strong>' . h($name) . '</strong></a>'
            . ($e['status'] === 'Active' ? '' : ' <span class="badge bad">Inactive</span>') . '</span></span></td>';
        if ($groupBy !== 'position') echo '<td>' . h(trim((string) $e['title']) ?: 'No position yet') . '</td>';
        if ($groupBy === 'position' || $groupBy === 'department') echo '<td>' . h($e['type'] ?: '—') . '</td>';
        if ($groupBy === 'type') echo '<td>' . h(trim((string) ($e['department'] ?? '')) ?: 'Unassigned') . '</td>';
        echo '<td>' . (!empty($e['salaryGrade']) ? 'SG ' . (int) $e['salaryGrade'] : '<span class="muted">—</span>') . '</td></tr>';
    }
    if ($current !== null) echo '</tbody>';
    echo '</table></div></div></section>';
}
