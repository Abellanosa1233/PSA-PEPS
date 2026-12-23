<?php
/* The SO/RTA: the Special Order, the Request for Travel Authority and the list of
   participants, following the Misamis Oriental PSO template, typed on in place. The employee
   fills it in after their request, which sends it to the Secretary for review; the Secretary can
   correct it until it's signed, the employee until it's approved for printing. The SO number and
   the header logo stay the Secretary's (see the specialorder.generate rule in api/lib/dispatch.php). index.php gives them this SO's details in $soState. */
$isAdmin = is_admin($user);
$soData = $soState ?? $state; // (a separate name: the layout keeps using $state)
$id = (int) ($_GET['id'] ?? 0);
$order = null;
foreach ($soData['employeeRequests'] as $r) {
    if ($r['id'] === $id && $r['type'] === 'special_order') $order = $r;
}
if ($order && $order['groupId'] !== null) {
    foreach ($soData['employeeRequests'] as $r) if ($r['id'] === $order['docId']) $order = $r;
}
if (!$order) {
    echo '<div class="page-head"><div><h1>Special Order</h1></div></div><p class="card web-message">That Special Order request no longer exists. ';
    link_to('special-orders', 'Back to Special Orders');
    echo '</p>';
    return;
}
// A new SO the Secretary prepares also lists everyone else who requested the same activity on the same start date.
$suggested = [];
if ($isAdmin && empty($order['generatedAt'])) {
    foreach ($soData['employeeRequests'] as $r) {
        if ($r['type'] === 'special_order' && $r['groupId'] === null && $r['id'] !== $order['id'] && empty($r['generatedAt']) && $r['status'] !== 'rejected'
            && $r['start'] === $order['start'] && mb_strtolower(trim($r['purpose'])) === mb_strtolower(trim($order['purpose']))) {
            $suggested[] = $r;
        }
    }
}
$doc = special_order_document($soData, $order, $suggested);
// Who can be added: active Regular, Co-Term and COSW employees (special_order_type_allowed), and anyone already on it.
$onDoc = array_map('strval', array_column($doc['participants'], 'empId'));
$active = array_values(array_filter($soData['employees'], function ($e) use ($onDoc) {
    return $e['status'] === 'Active' && (special_order_type_allowed($e) || in_array((string) $e['id'], $onDoc, true));
}));
usort($active, function ($a, $b) { return [$a['lastName'], $a['firstName']] <=> [$b['lastName'], $b['firstName']]; });
$viewOnly = document_view_only($user);
$stage = special_order_stage($order);
$locked = !$isAdmin && $stage === 'for_signature'; // approved for printing: the Secretary's from here
$signed = $doc['signed'] || $viewOnly !== '' || $locked; // read-only either way
$sends = !$isAdmin && in_array($stage, ['requested', 'returned'], true); // saving sends it to the Secretary
so_document_assets(!$signed);
?>
<form method="post" enctype="multipart/form-data" data-so-editor class="so-editor">
    <?php hidden_inputs(['_action' => 'specialorder.generate', '_token' => $_SESSION['web_csrf'], 'id' => $doc['id'], 'toManual' => 0]); ?>
    <div class="page-head so-editor-head">
        <div class="so-editor-copy">
            <h1><?= $doc['generated'] ? 'Special Order ' . h(special_order_plain_text((string) $doc['number'])) : ($isAdmin ? 'Prepare the Special Order' : 'Fill in your Special Order') ?></h1>
            <p class="so-editor-help"><?= $viewOnly !== '' ? h($viewOnly) : ($signed
                ? ($locked ? h(SO_REVIEWED_REASON) : 'This Special Order is signed and can no longer be changed.')
                : ($isAdmin
                    ? ($stage === 'requested' ? 'The employee hasn’t filled in this SO yet. You can prepare it for them: check the three pages, the participants and the RTA options, then save.'
                        : 'Check the three pages, the participants and the RTA options, and correct anything wrong. Then approve it for printing from the request.')
                    : ($sends ? 'Check the three pages below, the participants and the RTA options (vehicle, expenses). Then send it to the Secretary, who reviews it and has it signed.'
                        : 'The Secretary is reviewing this. You can still correct it until it’s approved for printing.'))) ?></p>
            <?php if ($order['returnNote'] !== '' && in_array($stage, ['returned', 'for_review'], true)): ?>
                <p class="signed-copy-reopened"><strong><?= $stage === 'returned' ? 'To fix' : 'Returned earlier' ?>:</strong> <?= h($order['returnNote']) ?></p>
            <?php endif; ?>
            <?php if ($suggested): ?>
                <p class="so-editor-suggestion" role="status"><?= count($suggested) ?> other employee<?= count($suggested) === 1 ? '' : 's' ?> requested the same activity and <?= count($suggested) === 1 ? 'is' : 'are' ?> already included in the participant list.</p>
            <?php endif; ?>
        </div>
    </div>
    <div class="so-editor-controls">
        <div class="so-editor-actions">
            <a class="btn" href="<?= h(page_url('special-orders')) ?>">Back to Special Orders</a>
            <?php if ($isAdmin && $doc['generated']): // the Secretary prints it ?><a class="btn" href="<?= h(page_url('special-order-print', ['id' => $doc['id']])) ?>" target="_blank" rel="noopener"><?= in_array($stage, ['for_signature', 'signed'], true) ? 'Print SO/RTA' : 'Preview SO/RTA' ?></a><?php endif; ?>
            <?php if (!$signed && $isAdmin && $stage === 'for_signature'): ?><button class="btn" type="button" data-so-print>Print current view</button><?php endif; ?>
        </div>
        <?php if (!$signed): ?>
            <?php // The travel dates: past ones too, for an SO made after the trip (act_special_order_generate). ?>
            <div class="so-editor-dates" title="Past dates are allowed, e.g. when the SO is made after the trip. The SO text follows the dates when you save, unless it was rewritten.">
                <label><span>Travel from</span><input class="input" type="date" name="start" required value="<?= h($doc['start']) ?>" data-so-date="start"></label>
                <label><span>to</span><input class="input" type="date" name="end" value="<?= h((string) ($doc['end'] ?? '')) ?>" data-so-date="end" aria-label="Last day of travel (if more than one day)"></label>
            </div>
            <?php if ($isAdmin): ?><div class="so-editor-branding">
                <label class="so-logo-control"><span>Header logo (all SOs)</span><input type="file" name="soHeaderLogo" accept="image/png,image/jpeg"></label>
                <label class="so-logo-reset"><input type="checkbox" name="resetSoLogo" value="1"> Restore default</label>
            </div><?php endif; ?>
            <button class="btn primary so-editor-save" type="submit"><?= $sends ? 'Send to the Secretary' : ($doc['generated'] ? 'Save changes' : 'Save SO/RTA') ?></button>
        <?php endif; ?>
    </div>
    <?php if (!$signed) so_format_toolbar($stage === 'for_signature'); ?>
    <script src="<?= h(versioned_asset('assets/js/fit-paper.js')) ?>" defer></script>
    <div class="so-desk" data-fit-paper><?php so_pages($doc, !$signed, $active, true); // HR and the employees on the SO add/remove people (never the requester) ?></div>
</form>
