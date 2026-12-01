<?php
/* Certificate of Employment (employee): request a COE and follow your requests. Uses the same
   form (coe_request_fields) and action (coe.request) as the button on My time off, so HR sees
   them in COE requests as before. */
$me = (int) $user['employeeId'];
$employee = array_column($state['employees'], null, 'id')[$me] ?? null;
$documents = array_column($state['documents'] ?? [], null, 'id');
$mine = array_values(array_filter($state['employeeRequests'], function ($r) use ($me) { return $r['empId'] === $me && $r['type'] === 'coe'; }));
?>
<div class="page-head">
    <div><h1>Certificate of Employment</h1><p>Request a COE. HR prepares it, and you can open the soft copy here once it’s sent.</p></div>
    <?php if ($employee): ?>
    <div class="actions">
        <?php if (!empty($user['canViewCoeRequests'])): // Regular / Co-Term staff prepare everyone's COEs ?>
            <a class="btn" href="<?= h(page_url('coe-requests')) ?>">Manage COE requests</a>
        <?php endif; ?>
        <details class="form-disclosure coe-request" data-form-dialog="form"><summary class="btn primary">Request Certificate of Employment</summary>
            <?php
            post_form('coe.request', ['empId' => $me]);
            echo '<div class="field"><span>Name</span><strong>' . h(mb_strtoupper(employee_name($employee), 'UTF-8')) . '</strong></div>';
            echo '<div class="field"><span>Contact number</span><strong>' . h($employee['phone'] ?: 'Not set in My profile') . '</strong></div>';
            coe_request_fields(['position' => $employee['title'] === 'Employee' ? '' : $employee['title']]);
            end_form('Submit request');
            ?>
        </details>
    </div>
    <?php endif; ?>
</div>
<?php if ($employee && !$employee['phone']): ?>
    <p class="card web-message">Add your phone number in <a href="<?= h(page_url('my-profile')) ?>">My profile</a> first. It’s printed on the certificate.</p>
<?php endif; ?>
<?php
card('My COE requests');
web_table(['Project', 'Area of assignment', 'Period covered', 'Status', 'Actions'], array_map(function ($request) use ($me, $documents) {
    $document = $documents[$request['coeDocumentId'] ?? 0] ?? null;
    $hasCopy = ($document['empId'] ?? null) === $me;
    return [
        $request['purpose'],
        $request['destination'],
        $request['start'] . ($request['end'] ? ' – ' . $request['end'] : ''),
        function () use ($hasCopy) {
            if ($hasCopy) echo '<span class="badge ok">Soft copy available</span>';
            else status_badge('submitted');
        },
        function () use ($request, $me, $document, $hasCopy) {
            if ($hasCopy) {
                echo '<a class="btn sm" href="' . h(page_url('document', ['id' => $document['id']])) . '" target="_blank" rel="noopener">View COE</a>';
            } elseif (empty($request['coeDocumentId'])) {
                confirm_action('employee.request.cancel', 'Cancel', 'Cancel this request?', ['id' => $request['id'], 'empId' => $me]);
            }
        },
    ];
}, $mine));
echo '</section>';
