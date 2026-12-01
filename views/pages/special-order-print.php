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
// A request HR hasn't prepared yet is shown as a DRAFT, like a certificate preview: the employee's
// details on the office's template, with the number, date and signatory filled in when HR prepares it.
$draft = $order && !$order['generatedAt'] && special_order_stage($order) === 'requested';
$doc = $order && ($order['generatedAt'] || $draft) ? special_order_document($state, $order) : null;
if ($draft) {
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
<style>
  body { margin: 0; background: #e9edf2; }
  .toolbar { position: sticky; top: 0; z-index: 2; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 12px 16px; background: #fff; border-bottom: 1px solid #cfd8e3; font: 13px/1.4 "Segoe UI", Arial, sans-serif; color: #1b2a3d; }
  .toolbar .btn { height: 32px; padding: 0 14px; border-radius: 6px; border: 1px solid #b9c5d4; background: #fff; font: 600 12px/30px inherit; color: #1b2a3d; text-decoration: none; cursor: pointer; }
  .toolbar .btn.primary { background: #1f4e8c; border-color: #1f4e8c; color: #fff; }
  .toolbar .hint { color: #405065; }
  .sheet-wrap { overflow-x: auto; padding: 16px 0; }
  .empty { max-width: 520px; margin: 40px auto; background: #fff; padding: 24px; border-radius: 8px; text-align: center; font-family: "Segoe UI", Arial, sans-serif; }
  .draft-note { max-width: 595pt; margin: 12px auto 0; padding: 10px 14px; border-radius: 8px; background: #fff7e0; border: 1px solid #f0d58a; font: 13px/1.45 "Segoe UI", Arial, sans-serif; color: #5c4400; }
  /* DRAFT across each page, on screen and on paper, so an unprepared SO can't pass as issued. */
  .so-draft .so-sheet::after { content: "DRAFT"; position: absolute; inset: 0; display: grid; place-items: center; font: 700 120pt/1 Arial, sans-serif; color: rgba(180, 30, 30, .09); transform: rotate(-32deg); pointer-events: none; }
  @media print { body { background: #fff; } .toolbar, .draft-note { display: none; } .sheet-wrap { padding: 0; overflow: visible; } }
</style>
</head>
<body>
<div class="toolbar">
    <a class="btn" href="<?= h(page_url('special-orders')) ?>">Back to Special Orders</a>
    <?php if ($doc): ?>
        <?php if ($isAdmin && !$doc['signed']): ?><a class="btn<?= $draft ? ' primary' : '' ?>" href="<?= h(page_url('special-order-edit', ['id' => $doc['id']])) ?>"><?= $draft ? 'Prepare SO' : 'Edit' ?></a><?php endif; ?>
        <?php if (!$draft): ?>
            <button class="btn primary" type="button" onclick="window.print()">Print SO/RTA</button>
            <span class="hint">3 pages: Special Order, Request for Travel Authority, list of participants. Print on A4 with “Margins: None”.<?= $isAdmin && !$doc['signed'] ? ' After signing, scan it and use <b>Send signed copy</b>.' : '' ?></span>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php if (!$doc): ?>
    <div class="empty"><strong><?= $order && special_order_stage($order) === 'declined' ? 'This Special Order request was declined.' : 'This Special Order was not found.' ?></strong><p><a href="<?= h(page_url('special-orders')) ?>">Back to Special Orders</a></p></div>
<?php else: ?>
    <?php if ($draft): ?>
        <p class="draft-note"><strong>Preview.</strong> This is how the Special Order will look. <?= $isAdmin
            ? 'Choose <b>Prepare SO</b> to complete it: the SO number, date and signatory are set then, and it can be printed for signing.'
            : 'HR hasn’t prepared it yet. The SO number, date and signatory are set when HR does, and then you can print it.' ?></p>
    <?php endif; ?>
    <div class="sheet-wrap<?= $draft ? ' so-draft' : '' ?>"><?php so_pages($doc); ?></div>
<?php endif; ?>
</body>
</html>
