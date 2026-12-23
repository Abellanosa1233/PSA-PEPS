<?php
declare(strict_types=1);

/* Printable SO/RTA (S.O. No. 2026-530 template): the Special Order, the Request for Travel
   Authority and the list of official participants, drawn by so_pages() so it matches the editor.
   HR can open any SO; an employee only one they are a participant of (checked in index.php). */
$id = (int) ($_GET['id'] ?? 0);
$order = null;
foreach ($state['employeeRequests'] as $r) {
    if ($r['id'] === $id && $r['type'] === 'special_order') $order = $r;
}
if ($order && $order['groupId'] !== null) {
    // A participant's row: print the SO it belongs to.
    foreach ($state['employeeRequests'] as $r) {
        if ($r['id'] === $order['docId']) $order = $r;
    }
}
$isAdmin = is_admin($user);
if ($order && ($_GET['form'] ?? '') === 'request') {
    // The employee's request on the office's paper form (Request for Special Order for Authority to Travel).
    require __DIR__ . '/../partials/special-order-request-form.php';
    return;
}
// ?rev=N (HR): the SO as it was saved at that revision (special_order_at_revision), marked as an earlier version.
$past = null;
if ($order && $isAdmin && isset($_GET['rev']) && is_numeric($_GET['rev'])) {
    $past = special_order_at_revision($state, $order, (int) $_GET['rev']);
    if ($past) { $state = $past['state']; $order = $past['order']; }
}
// Shown as a DRAFT, which can't be printed for signing, until the Secretary has approved it. Before the employee fills in the SO,
// it's their details on the office's template, without a number.
$stage = $order ? special_order_stage($order) : '';
$canPrint = is_admin($user) || $stage === 'signed'; // the Secretary prints it for the CSS
$unfilled = $order && !$order['generatedAt'] && $stage === 'requested';
$draft = $unfilled || (!$past && in_array($stage, ['for_review', 'returned'], true));
$doc = $order && ($order['generatedAt'] || $draft) ? special_order_document($state, $order) : null;
if ($unfilled) {
    $doc['number'] = '(to be assigned)';
    $doc['meta']['refNo'] = '';
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $doc ? h('S.O. No. ' . special_order_plain_text((string) $doc['number'])) : 'Special Order' ?> · HRMS</title>
<?php so_document_assets(); ?>
<script src="<?= h(versioned_asset('assets/js/fit-paper.js')) ?>" defer></script>
<style>
  body { margin: 0; background: #e9edf2; }
  .toolbar { position: sticky; top: 0; z-index: 2; display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 12px 20px; align-items: center; padding: 10px 16px; background: #fff; border-bottom: 1px solid #cfd8e3; box-shadow: 0 2px 8px rgba(27,42,61,.06); font: 13px/1.4 "Segoe UI", Arial, sans-serif; color: #1b2a3d; }
  .toolbar-actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
  .toolbar .btn { height: 32px; padding: 0 14px; border-radius: 6px; border: 1px solid #b9c5d4; background: #fff; font: 600 12px/30px "Segoe UI", Arial, sans-serif; color: #1b2a3d; text-decoration: none; cursor: pointer; }
  .toolbar .btn.primary { background: #1f4e8c; border-color: #1f4e8c; color: #fff; }
  .print-guide { justify-self: end; display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 3px 12px; max-width: 760px; padding: 8px 12px; border: 1px solid #d9e2ec; border-radius: 8px; background: #f5f8fc; color: #405065; font-size: 12px; line-height: 1.45; }
  .print-guide-title { grid-row: span 2; align-self: center; color: #1f4e8c; font-size: 11px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; white-space: nowrap; }
  .print-guide-followup { grid-column: 2; }
  .sheet-wrap { overflow-x: auto; padding: 16px 0; }
  .empty { max-width: 520px; margin: 40px auto; background: #fff; padding: 24px; border-radius: 8px; text-align: center; font-family: "Segoe UI", Arial, sans-serif; }
  .draft-note { max-width: 595pt; margin: 12px auto 0; padding: 10px 14px; border-radius: 8px; background: #fff7e0; border: 1px solid #f0d58a; font: 13px/1.45 "Segoe UI", Arial, sans-serif; color: #5c4400; }
  @media (max-width: 900px) { .toolbar { grid-template-columns: minmax(0, 1fr); } .print-guide { justify-self: stretch; max-width: none; } }
  /* DRAFT across each page, on screen and on paper, so an unprepared SO can't pass as issued. */
  .past-note { max-width: 595pt; margin: 12px auto 0; padding: 10px 14px; border-radius: 8px; background: #eef3fb; border: 1px solid #b9cbe6; font: 13px/1.45 "Segoe UI", Arial, sans-serif; color: #1f3a63; }
  .so-past .so-sheet::after { content: "EARLIER VERSION"; position: absolute; inset: 0; display: grid; place-items: center; font: 700 64pt/1 Arial, sans-serif; color: rgba(31, 78, 140, .08); transform: rotate(-32deg); pointer-events: none; }
  .so-draft .so-sheet::after { content: "DRAFT"; position: absolute; inset: 0; display: grid; place-items: center; font: 700 120pt/1 Arial, sans-serif; color: rgba(180, 30, 30, .09); transform: rotate(-32deg); pointer-events: none; }
  @media print { body { background: #fff; } .toolbar, .draft-note, .past-note { display: none; } .sheet-wrap { padding: 0; overflow: visible; } }
</style>
</head>
<body>
<div class="toolbar">
    <div class="toolbar-actions">
        <a class="btn" href="<?= h(page_url('special-orders')) ?>">Back to Special Orders</a>
        <?php if ($doc): ?>
            <?php if ($past): ?><a class="btn" href="<?= h(page_url('special-order-print', ['id' => $doc['id']])) ?>">Current version</a><?php endif; ?>
            <?php if ($isAdmin && document_view_only($user) === '' && !$doc['signed'] && !$past): ?><a class="btn" href="<?= h(page_url('special-order-edit', ['id' => $doc['id']])) ?>"><?= $unfilled ? 'Prepare SO' : 'Edit' ?></a><?php endif; ?>
            <?php if (!$draft && $canPrint): ?><button class="btn primary" type="button" onclick="window.print()">Print SO/RTA</button><?php endif; ?>
        <?php endif; ?>
    </div>
    <?php if ($doc && !$draft && $canPrint): ?>
        <aside class="print-guide" aria-label="Print instructions">
            <strong class="print-guide-title">Print setup</strong>
            <span>3 pages: Special Order, Request for Travel Authority, and participant list.</span>
            <span>Print on A4 paper with “Margins: None”.</span>
            <?php if ($isAdmin && !$doc['signed'] && !$past): ?><span class="print-guide-followup">After signing, scan the copy and use <b>Send signed copy</b>.</span><?php endif; ?>
        </aside>
    <?php endif; ?>
</div>
<?php if (!$doc): ?>
    <div class="empty"><strong><?= $order && special_order_stage($order) === 'declined' ? 'This Special Order request was declined.' : 'This Special Order was not found.' ?></strong><p><a href="<?= h(page_url('special-orders')) ?>">Back to Special Orders</a></p></div>
<?php else: ?>
    <?php if ($draft): ?>
        <p class="draft-note"><strong>Preview.</strong> <?= $unfilled
            ? ($isAdmin ? 'The employee hasn’t filled in this SO yet.' : 'This is how your Special Order will look. Next, fill it in and send it to the Secretary.')
            : ($isAdmin ? 'Check it, then open the request and choose <b>Approve for printing</b>. It can be printed for the CSS’s signature after that.' : 'The Secretary reviews it first, then prints it for the CSS’s signature.') ?></p>
    <?php endif; ?>
    <?php if ($past): ?>
        <p class="past-note"><strong>Revision <?= (int) $past['revision'] ?></strong>, saved <?= h(date('M j, Y g:i A', strtotime($past['savedAt']))) ?><?= $past['savedBy'] !== '' ? ' by ' . h($past['savedBy']) : '' ?>. This is an earlier version of the Special Order, kept for the record; the current one may differ.</p>
    <?php elseif (isset($_GET['rev']) && $isAdmin): ?>
        <p class="past-note">That revision wasn’t found, so the current version is shown.</p>
    <?php endif; ?>
    <div class="sheet-wrap<?= $draft ? ' so-draft' : '' ?><?= $past ? ' so-past' : '' ?>" data-fit-paper><?php so_pages($doc); ?></div>
<?php endif; ?>
</body>
</html>
