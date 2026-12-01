<?php
/* Generate SO/RTA (HR): the Special Order, the Request for Travel Authority and the list of
   participants, following the Misamis Oriental PSO template, typed on in place. Saving
   keeps it as a draft for the CSS's signature until the signed copy is uploaded. */
$id = (int) ($_GET['id'] ?? 0);
$order = null;
foreach ($state['employeeRequests'] as $r) {
    if ($r['id'] === $id && $r['type'] === 'special_order') $order = $r;
}
if ($order && $order['groupId'] !== null) {
    foreach ($state['employeeRequests'] as $r) if ($r['id'] === $order['docId']) $order = $r;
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
    foreach ($state['employeeRequests'] as $r) {
        if ($r['type'] === 'special_order' && $r['groupId'] === null && $r['id'] !== $order['id'] && empty($r['generatedAt']) && $r['status'] !== 'rejected'
            && $r['start'] === $order['start'] && mb_strtolower(trim($r['purpose'])) === mb_strtolower(trim($order['purpose']))) {
            $suggested[] = $r;
        }
    }
}
$doc = special_order_document($state, $order, $suggested);
$active = array_values(array_filter($state['employees'], function ($e) { return $e['status'] === 'Active'; }));
usort($active, function ($a, $b) { return [$a['lastName'], $a['firstName']] <=> [$b['lastName'], $b['firstName']]; });
$signed = $doc['signed'];
so_document_assets(!$signed);
?>
<form method="post" enctype="multipart/form-data" data-so-editor class="so-editor">
    <?php hidden_inputs(['_action' => 'specialorder.generate', '_token' => $_SESSION['web_csrf'], 'id' => $doc['id'], 'toManual' => empty($doc['autoTo']) ? 1 : 0]); ?>
    <div class="page-head so-editor-head">
        <div class="so-editor-copy">
            <h1><?= $doc['generated'] ? 'Special Order ' . h(special_order_plain_text((string) $doc['number'])) : 'Generate SO/RTA' ?></h1>
            <p class="so-editor-help"><?= $signed
                ? 'This Special Order is signed and can no longer be changed.'
                : 'Prepare the official three-page SO/RTA below. Format its content, update participants, and select the required RTA options. Font size and family follow the template.' ?></p>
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
            <div class="so-editor-branding">
                <label class="so-logo-control"><span>Header logo (all SOs)</span><input type="file" name="soHeaderLogo" accept="image/png,image/jpeg"></label>
                <label class="so-logo-reset"><input type="checkbox" name="resetSoLogo" value="1"> Restore default</label>
            </div>
            <button class="btn primary so-editor-save" type="submit"><?= $doc['generated'] ? 'Save changes' : 'Generate SO/RTA' ?></button>
        <?php endif; ?>
    </div>
    <?php if (!$signed) so_format_toolbar(); ?>
    <div class="so-desk"><?php so_pages($doc, !$signed, $active); ?></div>
</form>
