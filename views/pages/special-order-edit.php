<?php
/* Generate SO/RTA (HR): the Special Order, the Request for Travel Authority and the list of
   participants, following the Misamis Oriental PSO template, typed on in place. Saving
   keeps it as a draft for the CSS's signature until the signed copy is uploaded.
   Employees on the SO can open it too ("Edit SO", once HR has prepared it): they edit the document
   like HR, but the SO number, the participant list and the header logo stay HR's (see the
   specialorder.generate rule in api/lib/dispatch.php). index.php gives them this SO's details in $soState. */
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
// A new SO also lists everyone else who requested the same activity on the same start date.
$suggested = [];
if (empty($order['generatedAt'])) {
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
$signed = $doc['signed'] || $viewOnly !== ''; // read-only either way
so_document_assets(!$signed);
?>
<form method="post" enctype="multipart/form-data" data-so-editor class="so-editor">
    <?php hidden_inputs(['_action' => 'specialorder.generate', '_token' => $_SESSION['web_csrf'], 'id' => $doc['id'], 'toManual' => 0]); ?>
    <div class="page-head so-editor-head">
        <div class="so-editor-copy">
            <h1><?= $doc['generated'] ? 'Special Order ' . h(special_order_plain_text((string) $doc['number'])) : 'Generate SO/RTA' ?></h1>
            <p class="so-editor-help"><?= $viewOnly !== '' ? h($viewOnly) : ($signed
                ? 'This Special Order is signed and can no longer be changed.'
                : ($isAdmin
                    ? 'Prepare the official three-page SO/RTA below. Format its content, update participants, and select the required RTA options. Font size and family follow the template.'
                    : 'Edit your Special Order below until it’s signed: format its content, add or remove participants on the list (the person who requested it always stays) and select the required RTA options. The SO number is set by HR.')) ?></p>
            <?php if ($suggested): ?>
                <p class="so-editor-suggestion" role="status"><?= count($suggested) ?> other employee<?= count($suggested) === 1 ? '' : 's' ?> requested the same activity and <?= count($suggested) === 1 ? 'is' : 'are' ?> already included in the participant list.</p>
            <?php endif; ?>
        </div>
    </div>
    <div class="so-editor-controls">
        <div class="so-editor-actions">
            <a class="btn" href="<?= h(page_url('special-orders')) ?>">Back to Special Orders</a>
            <?php if ($doc['generated']): ?><a class="btn" href="<?= h(page_url('special-order-print', ['id' => $doc['id']])) ?>" target="_blank" rel="noopener">Print SO/RTA</a><?php endif; ?>
            <?php if (!$signed): ?><button class="btn" type="button" data-so-print>Print current view</button><?php endif; ?>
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
            <button class="btn primary so-editor-save" type="submit"><?= $doc['generated'] ? 'Save changes' : 'Generate SO/RTA' ?></button>
        <?php endif; ?>
    </div>
    <?php if (!$signed) so_format_toolbar(); ?>
    <script src="<?= h(versioned_asset('assets/js/fit-paper.js')) ?>" defer></script>
    <div class="so-desk" data-fit-paper><?php so_pages($doc, !$signed, $active, true); // HR and the employees on the SO add/remove people (never the requester) ?></div>
</form>
