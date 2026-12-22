<?php
/* "Scan with phone": the page the desktop's QR code opens (api/coe-scan-web.php), for the signed copy of a COE or a
   Special Order. The scanner itself is assets/js/document-scanner.js; without JavaScript, photos are attached as taken. */
$scanning = $pair && $verified;
$document = $pair ? COE_SCAN_DOCUMENTS[$pair['request_type']] : null;
$title = $document ? 'Scan the signed ' . $document['name'] : 'Scan a signed document';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title><?= h($title) ?></title>
    <link rel="stylesheet" href="<?= h(versioned_asset('assets/css/app.css')) ?>">
    <link rel="stylesheet" href="<?= h(versioned_asset('assets/css/php.css')) ?>">
    <?php if ($scanning): ?><link rel="stylesheet" href="<?= h(versioned_asset('assets/css/document-scanner.css')) ?>"><?php endif; ?>
</head>
<?php if ($scanning): ?>
<body class="scanner-page">
<main class="scanner" data-scanner data-token="<?= h($csrf) ?>" data-page-ratio="<?= h($document['ratio']) ?>"
      data-max-pages="<?= COE_SCAN_MAX_PAGES ?>" data-max-bytes="<?= coe_scan_byte_limit() ?>">
    <header class="scan-head">
        <h1><?= h($title) ?></h1>
        <p><?= h($pair['employee_name']) ?><?= $document['pages'] !== '' ? ' · ' . h($document['pages']) : '' ?></p>
    </header>
    <p class="scan-status<?= $error !== '' ? ' is-error' : '' ?>" data-scan-status<?= $error !== '' ? ' role="alert"' : ' role="status" hidden' ?>><?= h($error) ?></p>

    <form method="post" enctype="multipart/form-data" class="scan-screen scan-start" data-plain-form>
        <?php hidden_inputs(['_token' => $csrf]); ?>
        <label>Photos of the signed pages, in order <input type="file" name="pages[]" accept="image/jpeg" multiple required></label>
        <button class="scan-btn primary" type="submit">Attach</button>
    </form>

    <section class="scan-screen scan-start" data-screen="start" hidden>
        <ul class="scan-tips">
            <li>Lay the page flat on something darker than the paper.</li>
            <li>Fit the whole page in the picture, with a little of the table around it.</li>
            <li>A shadow, an angle or a sideways page is fine: it is straightened, turned upright and cleaned for you.</li>
        </ul>
        <label class="scan-btn primary"><?= icon('image', 18) ?> Take a photo<input type="file" accept="image/*" capture="environment" data-take></label>
        <label class="scan-btn">Choose from the gallery<input type="file" accept="image/*" multiple data-take></label>
    </section>

    <section class="scan-screen" data-screen="crop" hidden>
        <div class="scan-stage" data-stage>
            <canvas data-photo></canvas>
            <svg data-overlay aria-hidden="true"><polygon points=""/></svg>
            <?php foreach (['Top left', 'Top right', 'Bottom right', 'Bottom left'] as $corner): ?>
                <button class="scan-corner" type="button" data-corner aria-label="<?= h($corner) ?> corner"></button>
            <?php endforeach; ?>
            <canvas class="scan-loupe" width="240" height="240" data-loupe hidden></canvas>
        </div>
        <p class="scan-note" data-crop-note></p>
        <div class="scan-bar">
            <button class="scan-btn" type="button" data-crop-back>Back</button>
            <button class="scan-btn" type="button" data-crop-whole>Whole photo</button>
            <button class="scan-btn primary" type="button" data-crop-use>Use page</button>
        </div>
    </section>

    <section class="scan-screen" data-screen="pages" hidden>
        <div class="scan-view"><img data-page-image alt=""></div>
        <div class="scan-looks" role="group" aria-label="How the page looks">
            <button type="button" data-look="clean">Clean</button>
            <button type="button" data-look="gray">Black &amp; white</button>
            <button type="button" data-look="photo">Photo</button>
        </div>
        <div class="scan-tools">
            <button class="scan-tool" type="button" data-crop><?= icon('edit', 15) ?> Crop</button>
            <button class="scan-tool" type="button" data-turn><?= icon('refresh', 15) ?> Turn</button>
            <button class="scan-tool" type="button" data-delete><?= icon('trash', 15) ?> Remove</button>
        </div>
        <div class="scan-strip" data-page-strip aria-label="Pages"></div>
        <div class="scan-bar">
            <label class="scan-btn" data-add-page><?= icon('plus', 16) ?> Add page<input type="file" accept="image/*" capture="environment" data-take></label>
            <button class="scan-btn primary" type="button" data-send>Attach</button>
        </div>
    </section>
</main>
<script src="<?= h(versioned_asset('assets/js/document-scanner.js')) ?>" defer></script>
</body>
<?php else: ?>
<body>
<main class="auth web-auth">
    <section class="auth-card">
        <h1><?= h($title) ?></h1>
        <?php web_message($error, $success ? 'Attached. Review and send the PDF from the desktop. You can close this page.' : ''); ?>
        <?php if ($pair): ?>
            <p>Sign in with the same account you’re using on the desktop.</p>
            <form method="post" class="web-fields">
                <?php hidden_inputs(['_token' => $csrf]); ?>
                <?php field('username', 'Username', '', 'text', true, '', ['autocomplete' => 'username']); ?>
                <?php field('password', 'Password', '', 'password', true, '', ['autocomplete' => 'current-password']); ?>
                <button class="btn primary" type="submit">Sign in to scan</button>
            </form>
        <?php endif; ?>
    </section>
</main>
</body>
<?php endif; ?>
</html>
