<?php /** @var string $base @var string $csrf @var string $version @var string $theme @var string $lang @var string $density */ ?>
<!DOCTYPE html>
<html lang="<?= e($lang ?? 'de') ?>" data-theme="<?= e($theme) ?>" data-density="<?= e($density ?? 'comfortable') ?>"<?= ($ui_style ?? 'modern') === 'modern' ? ' class="ui-modern"' : '' ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#2563eb">
    <meta name="mmc-base" content="<?= e($base) ?>">
    <meta name="mmc-csrf" content="<?= e($csrf) ?>">
    <meta name="mmc-version" content="<?= e($version) ?>">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="MultiMail">
    <title>MultiMailClient</title>
    <link rel="icon" href="<?= e($base) ?>/assets/img/icon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="<?= e($base) ?>/assets/img/icon-192.png">
    <link rel="manifest" href="<?= e($base) ?>/manifest.webmanifest">
    <link rel="stylesheet" href="<?= e($base) ?>/assets/vendor/quill/quill.snow.css?v=<?= e($version) ?>">
    <link rel="stylesheet" href="<?= e($base) ?>/assets/css/app.css?v=<?= e($version) ?>">
    <link rel="stylesheet" href="<?= e($base) ?>/assets/css/modern.css?v=<?= e($version) ?>">
    <script src="<?= e($base) ?>/assets/vendor/quill/quill.js?v=<?= e($version) ?>" defer></script>
    <script src="<?= e($base) ?>/assets/vendor/qrcode/qrcode.js?v=<?= e($version) ?>" defer></script>
    <script type="module" src="<?= e($base) ?>/assets/js/main.js?v=<?= e($version) ?>"></script>
</head>
<body class="app">
<div id="app" class="loading">
    <div class="boot"><div class="spinner big"></div></div>
</div>
<noscript><p class="noscript"><?= e(tr('Für MultiMailClient wird JavaScript benötigt.')) ?></p></noscript>
</body>
</html>
