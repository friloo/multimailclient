<?php /** @var string $mode @var ?string $error @var string $csrf @var string $base @var string $username */ ?>
<?php if ($mode === 'totp'): ?>
    <div class="login-head">
        <span class="login-badge" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg></span>
        <h1><?= e(tr('Bestätigungscode')) ?></h1>
        <p class="muted"><?= e(tr('Bitte den 6-stelligen Code aus Ihrer Authenticator-App eingeben.')) ?></p>
    </div>
    <?php if ($error): ?><div class="alert alert-error" role="alert"><?= e(tr($error)) ?></div><?php endif; ?>
    <form method="post" action="<?= e($base) ?>/login/totp" class="form login-form">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <label class="login-field"><span><?= e(tr('Code')) ?></span>
            <input class="login-code" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7" placeholder="123 456" required autofocus>
        </label>
        <button type="submit" class="btn btn-primary btn-block login-submit"><?= e(tr('Bestätigen')) ?></button>
    </form>
    <form method="post" action="<?= e($base) ?>/logout" class="login-alt">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <button type="submit" class="link-btn"><?= e(tr('Abbrechen und neu anmelden')) ?></button>
    </form>
<?php else: ?>
    <div class="login-head">
        <h1><?= e(tr('Willkommen zurück')) ?></h1>
        <p class="muted"><?= e(tr('Melden Sie sich an, um Ihre Postfächer zu öffnen.')) ?></p>
    </div>
    <?php if ($error): ?><div class="alert alert-error" role="alert"><?= e(tr($error)) ?></div><?php endif; ?>
    <form method="post" action="<?= e($base) ?>/login" class="form login-form" id="login-form">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <label class="login-field"><span><?= e(tr('Benutzername')) ?></span>
            <span class="login-input">
                <svg class="li-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21v-1a7 7 0 0 1 16 0v1"/></svg>
                <input type="text" name="username" value="<?= e($username ?? '') ?>" autocomplete="username" autocapitalize="none" spellcheck="false" required<?= ($username ?? '') === '' ? ' autofocus' : '' ?>>
            </span>
        </label>
        <label class="login-field"><span><?= e(tr('Passwort')) ?></span>
            <span class="login-input">
                <svg class="li-icon" viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
                <input type="password" name="password" id="login-password" autocomplete="current-password" required<?= ($username ?? '') !== '' ? ' autofocus' : '' ?>>
                <button type="button" class="li-toggle" id="pw-toggle" hidden aria-pressed="false" aria-label="<?= e(tr('Passwort anzeigen')) ?>" title="<?= e(tr('Passwort anzeigen')) ?>"
                    data-show="<?= e(tr('Passwort anzeigen')) ?>" data-hide="<?= e(tr('Passwort verbergen')) ?>">
                    <svg class="eye-open" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                    <svg class="eye-closed" viewBox="0 0 24 24" aria-hidden="true"><path d="M17.9 17.9A10.6 10.6 0 0 1 12 19c-6.5 0-10-7-10-7a18 18 0 0 1 4.1-5M9.9 5.2A9.7 9.7 0 0 1 12 5c6.5 0 10 7 10 7a18 18 0 0 1-2.2 3.2M14.1 14.1a3 3 0 0 1-4.2-4.2M2 2l20 20"/></svg>
                </button>
            </span>
        </label>
        <p class="login-caps" id="caps-hint" hidden role="status"><?= e(tr('Feststelltaste ist aktiv.')) ?></p>
        <button type="submit" class="btn btn-primary btn-block login-submit" id="login-submit" data-busy="<?= e(tr('Wird angemeldet …')) ?>">
            <span class="ls-label"><?= e(tr('Anmelden')) ?></span>
            <svg class="ls-arrow" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
        </button>
    </form>
    <div class="passkey-login" id="passkey-login" hidden>
        <div class="or-line"><span><?= e(tr('oder')) ?></span></div>
        <button type="button" class="btn btn-block login-passkey" id="passkey-btn" data-base="<?= e($base) ?>" data-csrf="<?= e($csrf) ?>">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="8" cy="9" r="4"/><path d="M2 21v-1a6 6 0 0 1 10-4.5"/><path d="M16 14a3 3 0 1 1 3 3v4l-1.5-1.5L19 18"/></svg>
            <?= e(tr('Mit Passkey anmelden')) ?>
        </button>
        <p class="muted small" id="passkey-msg" role="status" aria-live="polite"></p>
    </div>
    <script type="module" src="<?= e($base) ?>/assets/js/login.js?v=<?= e(\App\App::VERSION) ?>"></script>
<?php endif; ?>
