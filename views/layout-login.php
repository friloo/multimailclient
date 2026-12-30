<?php /** @var string $content @var string $base @var string $title */ ?>
<!DOCTYPE html>
<html lang="<?= e(\App\Core\I18n::lang()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#1e3a8a">
    <meta name="color-scheme" content="light dark">
    <title><?= e(tr($title ?? 'Anmelden')) ?> · MultiMailClient</title>
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="MultiMail">
    <link rel="icon" href="<?= e($base) ?>/assets/img/icon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="<?= e($base) ?>/assets/img/icon-192.png">
    <link rel="manifest" href="<?= e($base) ?>/manifest.webmanifest">
    <link rel="stylesheet" href="<?= e($base) ?>/assets/css/app.css?v=<?= e(\App\App::VERSION) ?>">
</head>
<body class="login-page">
<div class="login-shell">
    <aside class="login-hero">
        <div class="login-glow login-glow-a" aria-hidden="true"></div>
        <div class="login-glow login-glow-b" aria-hidden="true"></div>
        <div class="login-brand">
            <img src="<?= e($base) ?>/assets/img/icon.svg" alt="" width="40" height="40">
            <span>MultiMailClient</span>
        </div>
        <div class="login-pitch">
            <h2><?= e(tr('Alle Postfächer.')) ?><br><span><?= e(tr('Ein Ort.')) ?></span></h2>
            <p><?= e(tr('Ihre Mails, Termine und Kontakte – auf Ihrem eigenen Server, auf jedem Gerät.')) ?></p>
            <ul class="login-features">
                <li><span class="lf-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M22 12h-6l-2 3h-4l-2-3H2"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/></svg></span><?= e(tr('Alle Konten in einem Posteingang')) ?></li>
                <li><span class="lf-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg></span><?= e(tr('Kalender und Kontakte, auch auf dem Telefon')) ?></li>
                <li><span class="lf-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg></span><?= e(tr('Verschlüsselt mit S/MIME und PGP')) ?></li>
                <li><span class="lf-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m12 3-1.9 5.8a2 2 0 0 1-1.3 1.3L3 12l5.8 1.9a2 2 0 0 1 1.3 1.3L12 21l1.9-5.8a2 2 0 0 1 1.3-1.3L21 12l-5.8-1.9a2 2 0 0 1-1.3-1.3Z"/></svg></span><?= e(tr('KI hilft – nur, wenn Sie es möchten')) ?></li>
            </ul>
        </div>
        <div class="login-stack" aria-hidden="true">
            <div class="ls-card ls-1"><i class="ls-av" style="--c:#f59e0b">A</i><div><b></b><s></s><s class="short"></s></div><em style="--c:#22c55e"></em></div>
            <div class="ls-card ls-2"><i class="ls-av" style="--c:#8b5cf6">M</i><div><b></b><s></s><s class="short"></s></div><em style="--c:#3b82f6"></em></div>
            <div class="ls-card ls-3"><i class="ls-av" style="--c:#ec4899">K</i><div><b></b><s></s><s class="short"></s></div><em style="--c:#f97316"></em></div>
        </div>
    </aside>
    <main class="login-main">
        <div class="login-box">
            <div class="login-brand login-brand-small">
                <img src="<?= e($base) ?>/assets/img/icon.svg" alt="" width="36" height="36">
                <span>MultiMailClient</span>
            </div>
            <?= $content ?>
        </div>
        <p class="login-foot">MultiMailClient <?= e(\App\App::VERSION) ?></p>
    </main>
</div>
</body>
</html>
