<?php
/* Printable "Request for Special Order for Authority to Travel", laid out like the office's paper form.
   Opened from special-order-print?id=…&form=request (access is checked in index.php). Expects $order,
   $state and $isAdmin from views/pages/special-order-print.php. */
$defaults = special_order_defaults();
$people = special_order_request_people($order, $state);
$filed = new DateTimeImmutable((string) ($order['createdAt'] ?? 'now'));
$plain = function ($value): string { return special_order_plain_text((string) $value); };
$office = $plain($defaults['office']) ?: 'Misamis Oriental';
$approver = $plain($defaults['signatoryName']) ?: 'MARIA LIZA M. BIGORNIA';
$approverTitle = $plain($defaults['signatoryTitle']) ?: 'Chief Statistical Specialist';
$approverOffice = $plain($defaults['signatoryDesignation']) ?: 'Provincial Statistical Office - Misamis Oriental';
$requester = $people[0] ?? null;
$nameLines = array_map(function ($e) { return mb_strtoupper(employee_name($e), 'UTF-8') . ($e['title'] ? ' — ' . $e['title'] : ''); }, $people);
// The paper has room for 3 names; with more, it reads "All concerned…", like the SO's TO line.
if (count($people) > SO_NAMED_PEOPLE) $nameLines = [special_order_recipient_line($people)];
while (count($nameLines) < SO_NAMED_PEOPLE) $nameLines[] = ''; // the paper form's blank lines
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Request for Special Order · <?= h($requester ? employee_name($requester) : 'HRMS') ?></title>
<style>
  @page { size: A4; margin: 14mm; }
  * { box-sizing: border-box; }
  body { margin: 0; background: #e9edf2; color: #111; font: 11pt/1.35 Arial, Helvetica, sans-serif; }
  .toolbar { position: sticky; top: 0; display: flex; gap: 8px; padding: 10px 16px; background: #fff; border-bottom: 1px solid #cfd8e3; font: 13px "Segoe UI", Arial, sans-serif; }
  .toolbar .btn { height: 32px; padding: 0 14px; border-radius: 6px; border: 1px solid #b9c5d4; background: #fff; font: 600 12px/30px "Segoe UI", Arial, sans-serif; color: #1b2a3d; text-decoration: none; cursor: pointer; }
  .toolbar .btn.primary { background: #1f4e8c; border-color: #1f4e8c; color: #fff; }
  .sheet { width: 182mm; margin: 18px auto; padding: 10mm 12mm 14mm; background: #fff; border: 1.5px solid #222; box-shadow: 0 2px 10px rgba(0, 0, 0, .12); }
  .head { display: flex; align-items: center; gap: 12px; }
  .head img { width: 62px; height: 62px; }
  .head small { display: block; font-variant: small-caps; font-family: "Times New Roman", serif; font-size: 10.5pt; }
  .head strong { display: inline-block; padding-bottom: 1px; border-bottom: 1.5px solid #1f3f7a; color: #1f3f7a; font: 400 17pt "Times New Roman", serif; font-variant: small-caps; letter-spacing: .02em; }
  .head span { display: block; font: 12pt "Times New Roman", serif; font-variant: small-caps; }
  h1 { margin: 34px 0 26px; text-align: center; font-size: 11pt; font-weight: 700; text-transform: uppercase; }
  .row { display: grid; grid-template-columns: 44mm 6mm minmax(0, 1fr); align-items: end; margin-bottom: 6px; }
  .label { font-weight: 700; font-size: 9.5pt; text-transform: uppercase; }
  .line { min-height: 22px; padding: 0 4px 2px; border-bottom: 1px solid #333; }
  .lines .line + .line { margin-top: 4px; }
  .gap { margin-top: 18px; }
  .sign { display: grid; grid-template-columns: 1fr 1.6fr; gap: 20px; margin-top: 34px; }
  .sign .label { display: block; margin-bottom: 40px; }
  .sign .who { display: inline-block; min-width: 62mm; padding-top: 2px; border-top: 1px solid #333; font-weight: 700; text-transform: uppercase; text-align: center; }
  .sign .approver { text-align: center; }
  .sign .approver strong { text-decoration: underline; text-transform: uppercase; }
  .sign .approver div { font-weight: 700; text-transform: uppercase; font-size: 10pt; }
  .sign small { display: block; font-weight: 400; text-transform: none; font-size: 9pt; }
  @media print { body { background: #fff; } .toolbar { display: none; } .sheet { margin: 0 auto; box-shadow: none; } }
</style>
<script src="<?= h(versioned_asset('assets/js/fit-paper.js')) ?>" defer></script>
</head>
<body>
<div class="toolbar">
    <a class="btn" href="<?= h(page_url('special-orders')) ?>">Back to Special Orders</a>
    <button class="btn primary" type="button" onclick="window.print()">Print request</button>
    <?php if ($isAdmin && document_view_only($user) === '' && !$order['generatedAt'] && special_order_stage($order) !== 'declined'): ?><a class="btn" href="<?= h(page_url('special-order-edit', ['id' => $order['id']])) ?>">Prepare SO</a><?php endif; ?>
</div>
<div data-fit-paper>
<article class="sheet">
    <header class="head">
        <img src="assets/psa-logo.svg" alt="Philippine Statistics Authority">
        <div>
            <small>Republic of the Philippines</small>
            <strong>Philippine Statistics Authority</strong>
            <span><?= h($office) ?></span>
        </div>
    </header>
    <h1>Request for Special Order for Authority to Travel</h1>

    <div class="row"><span class="label">Date of file</span><span>:</span><span class="line"><?= h($filed->format('F j, Y')) ?></span></div>
    <div class="row" style="align-items: start;"><span class="label">Name/s of person/s</span><span>:</span>
        <span class="lines"><?php foreach ($nameLines as $line): ?><span class="line" style="display:block"><?= h($line) ?></span><?php endforeach; ?></span></div>
    <div class="row gap" style="align-items: start;"><span class="label">Purpose of travel</span><span>:</span>
        <span class="lines"><span class="line" style="display:block"><?= h($order['purpose']) ?></span></span></div>
    <div class="row gap"><span class="label">Date of travel</span><span>:</span><span class="line"><?= h(special_order_dates($order['start'], $order['end'])) ?></span></div>
    <div class="row"><span class="label">Place/places</span><span>:</span><span class="line"><?= h((string) $order['destination']) ?></span></div>

    <div class="sign">
        <div>
            <span class="label">Requested by:</span>
            <span class="who"><?= h($requester ? employee_name($requester) : '') ?><?php if ($requester && $requester['title']): ?><small><?= h($requester['title']) ?></small><?php endif; ?></span>
        </div>
        <div class="approver">
            <span class="label">Approved/Authorized by:</span>
            <strong><?= h($approver) ?></strong>
            <div><?= h($approverTitle) ?></div>
            <div><?= h($approverOffice) ?></div>
        </div>
    </div>
</article>
</div>
</body>
</html>
