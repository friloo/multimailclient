<?php /** @var string $content @var string $base @var string $title */ ?>
<!DOCTYPE html>
<html lang="<?= e(\App\Core\I18n::lang()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#2563eb">
    <title><?= e(tr($title ?? 'MultiMailClient')) ?> · MultiMailClient</title>
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="MultiMail">
    <link rel="icon" href="<?= e($base) ?>/assets/img/icon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="<?= e($base) ?>/assets/img/icon-192.png">
    <link rel="manifest" href="<?= e($base) ?>/manifest.webmanifest">
    <link rel="stylesheet" href="<?= e($base) ?>/assets/css/app.css?v=<?= e(\App\App::VERSION) ?>">
</head>
<body class="page">
<main class="page-card">
    <div class="brand">
        <img src="<?= e($base) ?>/assets/img/icon.svg" alt="" width="40" height="40">
        <span>MultiMailClient</span>
    </div>
    <?= $content ?>
</main>
</body>
</html>
