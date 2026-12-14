<?php /** @var string $mode @var ?string $error @var string $csrf @var string $base */ ?>
<?php if ($mode === 'totp'): ?>
    <h1><?= e(tr('Bestätigungscode')) ?></h1>
    <p class="muted"><?= e(tr('Bitte den 6-stelligen Code aus Ihrer Authenticator-App eingeben.')) ?></p>
    <?php if ($error): ?><div class="alert alert-error"><?= e(tr($error)) ?></div><?php endif; ?>
    <form method="post" action="<?= e($base) ?>/login/totp" class="form">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <label><?= e(tr('Code')) ?>
            <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" required autofocus>
        </label>
        <button type="submit" class="btn btn-primary btn-block"><?= e(tr('Bestätigen')) ?></button>
    </form>
<?php else: ?>
    <h1><?= e(tr('Anmelden')) ?></h1>
    <?php if ($error): ?><div class="alert alert-error"><?= e(tr($error)) ?></div><?php endif; ?>
    <form method="post" action="<?= e($base) ?>/login" class="form">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <label><?= e(tr('Benutzername')) ?>
            <input type="text" name="username" autocomplete="username" required autofocus>
        </label>
        <label><?= e(tr('Passwort')) ?>
            <input type="password" name="password" autocomplete="current-password" required>
        </label>
        <button type="submit" class="btn btn-primary btn-block"><?= e(tr('Anmelden')) ?></button>
    </form>
    <div class="passkey-login" id="passkey-login" hidden>
        <div class="or-line"><span><?= e(tr('oder')) ?></span></div>
        <button type="button" class="btn btn-block" id="passkey-btn" data-base="<?= e($base) ?>" data-csrf="<?= e($csrf) ?>">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="8" cy="9" r="4"/><path d="M2 21v-1a6 6 0 0 1 10-4.5"/><path d="M16 14a3 3 0 1 1 3 3v4l-1.5-1.5L19 18"/></svg>
            <?= e(tr('Mit Passkey anmelden')) ?>
        </button>
        <p class="muted small" id="passkey-msg" role="status" aria-live="polite"></p>
    </div>
    <script type="module" src="<?= e($base) ?>/assets/js/login.js?v=<?= e(\App\App::VERSION) ?>"></script>
<?php endif; ?>
