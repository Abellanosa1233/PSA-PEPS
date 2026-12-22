<?php
if (!$certificate) http_response_code(404);
$details = $certificate ? json_decode($certificate['details'], true) : [];
$details = is_array($details) ? $details : [];
$complete = $certificate && !empty($details['name']) && !empty($details['position'])
    && $certificate['destination'] !== '' && $certificate['end'] !== null;
// Nothing is printed until a focal person verified the request. Certificates already sent (some before verifying was required) still can be.
$printBlocked = $complete && !$certificate['verifiedAt'] && !$certificate['archived'] ? coe_unverified_reason((int) $certificate['empId']) : '';
$viewOnly = document_view_only($user); // HR Head and Admin / HR: no editing tools, and the text can't be typed on
$editable = $viewOnly === '' ? 'true' : 'false';
$trainingStart = $details['trainingStart'] ?? $details['training'] ?? null;
$trainingEnd = $details['trainingEnd'] ?? $trainingStart;
$onContract = in_array($certificate['employmentType'] ?? '', ['Job Order', 'Contract of Service Worker', 'Contract'], true);
$issueDate = new DateTimeImmutable();
$chiefSpecialists = $chiefSpecialists ?? [];
$chiefName = count($chiefSpecialists) === 1 ? mb_strtoupper($chiefSpecialists[0], 'UTF-8') : '';
$mandays = function (string $start, string $end): string {
    $days = (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days + 1;
    return '(' . $days . ($days === 1 ? ' MANDAY)' : ' MANDAYS)');
};
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Certificate of Employment · HRMS</title>
    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: #eef1f5;
            color: #111;
            font: 12pt/1.6 Arial, sans-serif;
        }

        /* Laid out like the SO editor: title, an actions bar, then a centred toolbar of grouped tools. */
        .controls {
            width: min(1480px, calc(100% - 32px));
            margin: 20px auto 0;
            font: 14px/1.4 Arial, sans-serif;
            color: #172033;
        }
        .editor-top, .editor-group {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px 12px;
        }
        .editor-top { justify-content: space-between; }
        .editor-top strong { font-size: 18px; }
        .editor-group label { display: inline-flex; align-items: center; gap: 6px; }
        .controls .editor-title h1 { margin: 0; font: 700 26px/1.2 Arial, sans-serif; letter-spacing: -.01em; text-align: left; text-decoration: none; }
        .controls .editor-help { margin: 4px 0 0; color: #4b5b70; font-size: 13px; line-height: 1.5; }
        .controls .editor-warning { width: fit-content; margin: 10px 0 0; padding: 8px 10px; border: 1px solid #f2d39b; border-radius: 8px; background: #fff7e6; color: #7a4b00; font-size: 12px; }
        .editor-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px;
            margin-top: 14px;
            padding: 10px 12px;
            border: 1px solid #d7e0ec;
            border-radius: 10px;
            background: #fff;
        }
        .view-only .editor-toolbar, .view-only #certificate-restore-defaults { display: none; }
        .view-only .certificate { pointer-events: none; }
        .view-only .certificate * { outline: 0 !important; }
        .editor-actions :is(button, .editor-btn), .preview-bar button {
            display: inline-flex;
            align-items: center;
            min-height: 36px;
            padding: 7px 13px;
            border: 1px solid #cbd8e8;
            border-radius: 7px;
            background: #fff;
            color: #172033;
            font: 600 13px Arial, sans-serif;
            text-decoration: none;
            cursor: pointer;
        }
        .editor-actions :is(button, .editor-btn):hover, .preview-bar button:hover { background: #eaf1ff; border-color: #9bb8e8; }
        .controls #print-certificate { background: #0038a8; color: #fff; border-color: #0038a8; }
        .controls #print-certificate:hover { background: #002f8f; }
        .editor-toolbar {
            position: sticky;
            top: 8px;
            z-index: 2;
            width: min(1080px, 100%);
            margin: 12px auto 8px;
            padding: 10px 12px;
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            align-items: center;
            gap: 7px;
            border: 1px solid #d5deea;
            border-radius: 10px;
            background: #fff;
            box-shadow: 0 5px 16px rgba(27, 42, 61, .07);
            color: #405065;
            font: 12px/1.2 Arial, sans-serif;
        }
        .tool-group { display: inline-flex; flex-wrap: wrap; align-items: center; gap: 4px; max-width: 100%; padding: 4px; border: 1px solid #e1e7ef; border-radius: 7px; background: #f7f9fc; }
        .editor-toolbar button { min-width: 32px; height: 30px; padding: 0 7px; border: 1px solid #cbd5e1; border-radius: 5px; background: #fff; color: #1b2a3d; font: 14px Arial, sans-serif; cursor: pointer; transition: background .15s ease, border-color .15s ease; }
        .editor-toolbar button:hover, .editor-toolbar button:focus-visible, .editor-toolbar button[aria-pressed="true"] { background: #eef4fc; border-color: #1f4e8c; }
        .editor-toolbar #certificate-clear-text, .editor-toolbar #certificate-save-logo-sizes { font-size: 12px; }
        .editor-toolbar select { height: 28px; max-width: 170px; padding: 0 5px; border: 1px solid #b9c5d4; border-radius: 4px; background: #fff; color: #1b2a3d; font: 11px Arial, sans-serif; }
        .editor-toolbar .tool-field { display: inline-flex; align-items: center; gap: 4px; color: #405065; font: 11px Arial, sans-serif; }
        .editor-toolbar input[type="number"] { width: 54px; height: 28px; padding: 0 5px; border: 1px solid #b9c5d4; border-radius: 4px; background: #fff; color: #1b2a3d; font: 11px Arial, sans-serif; }
        .editor-toolbar :is(button, select, input):focus-visible { outline: 2px solid rgba(31, 78, 140, .35); outline-offset: 1px; }
        .controls [hidden] { display: none; }
        .controls :is(button, input):disabled { opacity: .5; cursor: default; }
        .controls #certificate-branding-message:empty { display: none; }
        .controls #certificate-branding-message { width: fit-content; margin: 0 auto 8px; color: #4b5b70; font-size: 12px; }
        .certificate [hidden] { display: none; }
        #certificate-preview {
            width: min(940px, calc(100vw - 24px));
            max-height: 94vh;
            padding: 0;
            border: 1px solid #cbd8e8;
            border-radius: 12px;
            background: #eef1f5;
            color: #172033;
            overflow: auto;
        }
        #certificate-preview::backdrop { background: #17203399; }
        .preview-bar {
            position: sticky;
            top: 0;
            z-index: 2;
            padding: 12px 16px;
            background: #fff;
            border-bottom: 1px solid #cbd8e8;
            font: 14px/1.4 Arial, sans-serif;
        }
        .preview-bar .editor-top { margin: 0; }
        .preview-bar p { margin: 6px 0 0; color: #4b5b70; }
        .preview-bar p[data-warning] { color: #92400e; font-weight: 600; }
        .preview-content { overflow-x: auto; padding: 16px; }
        .editable {
            position: relative;
            left: var(--text-x, 0px);
            top: var(--text-y, 0px);
        }
        .editable img {
            display: inline-block;
            width: auto;
            height: auto;
            max-width: 100%;
            max-height: .85in;
            object-fit: contain;
            vertical-align: middle;
        }
        .letterhead img, .letter-footer img {
            position: relative;
            left: var(--image-x, 0px);
            top: var(--image-y, 0px);
        }
        .certificate-image-layer {
            position: absolute;
            inset: .25in .95in .55in;
            z-index: 1;
            pointer-events: none;
        }
        .certificate-image-layer img {
            position: absolute;
            width: 16%;
            max-height: 18%;
            object-fit: contain;
            pointer-events: auto;
            touch-action: none;
            cursor: grab;
        }
        .certificate-image-layer img:active { cursor: grabbing; }

        .controls p {
            margin: 8px 0 0;
            font-size: 10pt;
        }

        .certificate {
            position: relative;
            isolation: isolate;
            display: flex;
            flex-direction: column;
            width: min(8.5in, 100%);
            min-height: 14in;
            margin: 0 auto 24px;
            padding: .25in .95in .55in;
            background: white;
        }

        .watermark {
            position: absolute;
            z-index: -1;
            top: 28%;
            left: 50%;
            width: 77.6%;
            transform: translateX(-50%);
            opacity: .16;
            pointer-events: none;
        }

        .letterhead {
            display: flex;
            align-items: center;
            gap: 10px;
            color: #444;
            font-size: 10pt;
            line-height: 1.35;
        }

        .letterhead > img {
            width: calc(1in * var(--logo-scale, 1));
            height: calc(1in * var(--logo-scale, 1));
            flex-shrink: 0;
            object-fit: contain;
        }

        .letterhead-copy {
            flex: 1;
            min-width: 0;
        }

        .letterhead-agency {
            font-size: 15pt;
        }

        .letterhead-office {
            font-size: 13pt;
        }

        .editable {
            min-height: 1em;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
        }

        h1 {
            margin: 12pt 0 30pt;
            font-size: 32pt;
            line-height: 1.1;
            text-align: center;
            text-decoration: underline;
            text-underline-offset: .08em;
        }

        .letter {
            min-height: 6in;
        }

        .letter p {
            margin: 0 0 11pt;
        }

        .letter .paragraph {
            text-align: justify;
            text-indent: 2em;
            font-size: 20px;
        }

        .signature {
            align-self: flex-end;
            margin: 26pt 0 24pt;
            width: 66%;
            text-align: center;
            font-size: 11pt;
            line-height: 1.25;
        }

        .signature-name {
            font-size: 20px;
        }

        .signature-title {
            font-size: 18px;
        }

        .letter-footer {
            display: flex;
            align-items: center;
            gap: 9pt;
            margin-top: auto;
            padding: 18pt 0 0 .75in;
            font-size: 9pt;
            line-height: 1.3;
        }

        .letter-footer > img {
            width: calc(1.03in * var(--logo-scale, 1));
            max-width: 45%;
            height: auto;
            object-fit: contain;
        }

        .letter-footer .editable {
            flex: 1;
            min-width: 0;
        }

        @media screen {
            #certificate-document .editable:is(:hover, :focus, [data-active]) { outline: 1px solid #829ecd; outline-offset: 3px; }
            #certificate-document img[data-selected] { outline: 2px solid #0038a8; }
            .letterhead > img, .letter-footer > img { cursor: grab; touch-action: none; }
            .letterhead > img:active, .letter-footer > img:active { cursor: grabbing; }
        }

        @media screen and (max-width: 620px) {
            .certificate {
                padding-inline: 20px;
            }
            .certificate-image-layer { inset-inline: 20px; }

            .letterhead > img {
                width: calc(60px * var(--logo-scale, 1));
                height: calc(60px * var(--logo-scale, 1));
            }

            .letter-footer {
                padding-left: 0;
            }
        }

        @page {
            size: legal portrait;
            margin: .25in .95in .55in;
        }

        .certificate.preview-page {
            width: 8.5in;
            min-height: 14in;
            padding: .25in .95in .55in;
            margin: 0 auto;
            box-shadow: 0 2px 10px #17203326;
            pointer-events: none;
        }
        .preview-page .certificate-image-layer { inset: .25in .95in .55in; }
        .preview-page .letterhead > img { width: calc(1in * var(--logo-scale, 1)); height: calc(1in * var(--logo-scale, 1)); }
        .preview-page .letter-footer { padding-left: .75in; }
        .preview-page .certificate-image-layer img { pointer-events: none; }

        @media print {
            body {
                background: white;
            }

            .controls, #certificate-preview {
                display: none;
            }

            .certificate {
                width: 100%;
                min-height: calc(13.2in - 1pt);
                margin: 0;
                padding: 0;
            }

            .watermark {
                width: 100%;
            }
            .certificate-image-layer { inset: 0; }

            .signature,
            .letter-footer {
                break-inside: avoid;
            }

            /* Also when printed from the browser's own menu (Ctrl+P). */
            body.print-blocked > * { display: none !important; }
            body.print-blocked::before { content: "This certificate can’t be printed yet. A focal person has to verify the request first."; }
        }
        .controls button[aria-disabled="true"], #certificate-preview button[aria-disabled="true"] { opacity: .55; cursor: not-allowed; }
    </style>
</head>

<body class="<?= trim(($printBlocked !== '' ? 'print-blocked' : '') . ($viewOnly !== '' ? ' view-only' : '')) ?>">
    <div class="controls" id="certificate-editor">
        <div class="editor-top">
            <div class="editor-title">
                <h1>Certificate of Employment</h1>
                <?php if ($complete && $viewOnly === ''): ?><p class="editor-help">Click a text area to edit it, or choose a section in the toolbar. Changes apply to this print copy.</p><?php endif; ?>
            </div>
        </div>
        <?php if ($complete && $chiefName === ''): ?>
            <p class="editor-warning" role="status"><?= $chiefSpecialists ? 'Multiple active employees hold the Chief Statistical Specialist position. Confirm the assignment in Employees.' : 'Assign the Chief Statistical Specialist position to an active employee to fill the signatory name.' ?></p>
        <?php endif; ?>
        <!-- Same layout as the SO editor: an actions bar, then a toolbar of grouped tools. -->
        <div class="editor-actions">
            <a class="editor-btn" href="<?= h(page_url('coe-requests')) ?>">Back to COE requests</a>
            <?php if ($complete): ?>
                <button type="button" id="certificate-restore-defaults">Restore defaults</button>
                <button type="button" id="certificate-preview-open">Print preview</button>
                <button type="button" id="print-certificate"<?= $printBlocked !== '' ? ' aria-disabled="true"' : '' ?>>Print certificate</button>
            <?php endif; ?>
        </div>
        <?php if ($printBlocked !== ''): // shown when Print certificate is clicked ?>
            <p class="editor-warning" id="certificate-print-blocked" role="alert" hidden><?= h($printBlocked) ?></p>
        <?php endif; ?>
        <?php if ($complete): ?>
            <div class="editor-toolbar" role="toolbar" aria-label="Certificate formatting">
                <span class="tool-group" role="group" aria-label="History">
                    <button type="button" id="certificate-undo" aria-label="Undo" title="Undo" disabled>↶</button>
                    <button type="button" id="certificate-redo" aria-label="Redo" title="Redo" disabled>↷</button>
                </span>
                <span class="tool-group" role="group" aria-label="Section">
                    <select id="certificate-section" aria-label="Section to format" title="Section to format">
                        <option value="certificate-country">Header country</option>
                        <option value="certificate-agency" selected>Header agency</option>
                        <option value="certificate-office">Header office</option>
                        <option value="certificate-footer-text">Footer text</option>
                    </select>
                    <button type="button" id="certificate-clear-text" title="Clear section">Clear</button>
                </span>
                <span class="tool-group" role="group" aria-label="Text style">
                    <button type="button" data-format="bold" aria-pressed="false" aria-label="Bold" title="Bold"><b>B</b></button>
                    <button type="button" data-format="underline" aria-pressed="false" aria-label="Underline" title="Underline"><u>U</u></button>
                    <label class="tool-field" title="Font size (px)">Size <input id="certificate-font-size" type="number" min="6" max="48" step="1" aria-label="Section font size in pixels"></label>
                    <button type="button" id="certificate-reset-font" aria-label="Reset size" title="Reset size">↺</button>
                </span>
                <span class="tool-group" role="group" aria-label="Alignment and position">
                    <select id="certificate-align" aria-label="Text alignment" title="Text alignment"><option value="left">Align left</option><option value="center">Center</option><option value="right">Align right</option></select>
                    <label class="tool-field" title="Move left or right (px)">↔ <input id="certificate-x" type="number" min="-96" max="96" value="0" aria-label="Horizontal text offset in pixels"></label>
                    <label class="tool-field" title="Move up or down (px)">↕ <input id="certificate-y" type="number" min="-96" max="96" value="0" aria-label="Vertical text offset in pixels"></label>
                    <button type="button" id="certificate-reset-position" aria-label="Reset position" title="Reset position">↺</button>
                </span>
                <span class="tool-group" role="group" aria-label="Images">
                    <select id="certificate-image-target" aria-label="Image placement" title="Image placement">
                        <option value="inline">Inside selected text area</option>
                        <option value="free">Anywhere on the certificate</option>
                        <option value="certificate-logo">PSA logo</option>
                        <option value="certificate-right-logo">Bagong Pilipinas logo</option>
                        <option value="certificate-footer-image">Footer certification and QR</option>
                    </select>
                    <input id="certificate-image-file" type="file" accept="image/png,image/jpeg,image/webp" hidden>
                    <button type="button" id="certificate-add-image" aria-label="Insert image" title="Insert image">▧</button>
                    <button type="button" id="certificate-remove-image" aria-label="Remove image" title="Remove image">✕</button>
                    <label class="tool-field" title="Image left or right (px)">X <input id="certificate-image-x" type="number" min="-160" max="160" value="0" aria-label="Horizontal image offset in pixels" disabled></label>
                    <label class="tool-field" title="Image up or down (px)">Y <input id="certificate-image-y" type="number" min="-160" max="160" value="0" aria-label="Vertical image offset in pixels" disabled></label>
                    <button type="button" id="certificate-reset-image" aria-label="Reset image position" title="Reset image position" disabled>↺</button>
                    <label class="tool-field" title="Logo size (%)">Logo % <input id="certificate-logo-size" type="number" min="25" max="175" value="100" aria-label="Selected logo size as a percentage" disabled></label>
                    <button type="button" id="certificate-save-logo-sizes" title="Save logo sizes for future certificates">Save sizes</button>
                </span>
            </div>
            <p id="certificate-branding-message" role="status"></p>
        <?php else: ?>
            <p><?= $certificate ? 'Complete the employment details on the request before printing.' : 'COE request not found.' ?></p>
        <?php endif; ?>
    </div>
    <?php if ($complete): ?>
        <article class="certificate" id="certificate-document">
            <div class="certificate-image-layer" id="certificate-image-layer"></div>
            <img class="watermark" src="assets/psa-logo.svg" alt="">
            <header class="letterhead">
                <img id="certificate-logo" src="assets/coe-psa-seal.webp" alt="Philippine Statistics Authority seal">
                <div class="letterhead-copy">
                    <div id="certificate-country" class="editable" contenteditable="<?= $editable ?>" role="textbox" aria-label="Header country">Republic of the Philippines</div>
                    <div id="certificate-agency" class="editable letterhead-agency" contenteditable="<?= $editable ?>" role="textbox" aria-label="Header agency"><u>Philippine Statistics Authority</u></div>
                    <div id="certificate-office" class="editable letterhead-office" contenteditable="<?= $editable ?>" role="textbox" aria-label="Header office">Misamis Oriental</div>
                </div>
                <img id="certificate-right-logo" src="assets/coe-bagong-pilipinas.png" alt="Bagong Pilipinas logo">
            </header>
            <div class="letter">
                <h1>CERTIFICATION</h1>
                <p style="font-size: 20px;">TO WHOM IT MAY CONCERN:</p><br>
                <p class="paragraph">This is to certify that <strong><?= h($details['name']) ?></strong> has been employed in this office as <strong><?= h($details['position']) ?></strong><?= $onContract ? ' on contract basis' : '' ?> assigned in <?= h($certificate['destination']) ?> during <?= h(rtrim($certificate['purpose'], " .")) ?>, covering the period from <?= h(self_date_range($certificate['start'], $certificate['end'])) ?> <strong><?= h($mandays($certificate['start'], $certificate['end'])) ?></strong><?php if ($trainingStart && $trainingEnd): $activity = coe_activity_name($details) ?: 'Training'; ?>, with <?= h(in_array($activity, COE_ACTIVITIES, true) ? mb_strtolower($activity, 'UTF-8') : $activity) ?> from <?= h(self_date_range($trainingStart, $trainingEnd)) ?> <strong><?= h($mandays($trainingStart, $trainingEnd)) ?></strong><?php endif; ?>.</p>
                <br><p class="paragraph">Further, the above-mentioned person is <strong>CLEARED</strong> of all <?= h(['MR.' => 'his', 'MS.' => 'her', 'MRS.' => 'her'][strtok((string) $details['name'], ' ')] ?? 'his/her') ?> accountabilities during the said operation. This certification is issued upon the request of the above-named person for whatever purpose it may serve.</p>
                <br><p class="paragraph">Issued this <?= h($issueDate->format('jS')) ?> day of <?= h($issueDate->format('F Y')) ?> at Cagayan de Oro City, Misamis Oriental, Philippines.</p>
            </div><br><br><br><br>
            <div class="signature">
                <?php if ($chiefName !== ''): ?><strong class="signature-name"><?= h($chiefName) ?></strong><br><?php endif; ?>
                <span class="signature-title">Chief Statistical Specialist</span><br>
                <span style="font-size: 18px;">Provincial Statistical Office – Misamis Oriental</span>
            </div>
            <footer class="letter-footer">
                <img id="certificate-footer-image" src="assets/coe-footer-certification.png" alt="Certification and QR code">
                <div id="certificate-footer-text" class="editable" contenteditable="<?= $editable ?>" role="textbox" aria-label="Certificate footer" aria-multiline="true">3rd Floor, Limketkai Module-2 BPO &amp; Cyberpark Bldg., Rosario Crescent<br>Limketkai Center, Brgy. 31, Cagayan de Oro City<br>Contact Number: 09565766106<br>Email: misamisoriental@psa.gov.ph</div>
            </footer>
        </article>
        <dialog id="certificate-preview" aria-labelledby="certificate-preview-title">
            <div class="preview-bar">
                <div class="editor-top">
                    <strong id="certificate-preview-title">Print preview · Legal</strong>
                    <form method="dialog" class="editor-group">
                        <button type="submit">Close preview</button>
                        <button type="button" id="certificate-preview-print"<?= $printBlocked !== '' ? ' aria-disabled="true"' : '' ?>>Print certificate</button>
                    </form>
                </div>
                <p id="certificate-preview-status" role="status"></p>
            </div>
            <div class="preview-content" id="certificate-preview-content"></div>
        </dialog>
        <script src="<?= h(versioned_asset('assets/js/coe-certificate-editor.js')) ?>" defer></script>
    <?php endif; ?>
</body>

</html>
