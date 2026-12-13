<?php /** @var string $mode @var ?string $error @var string $csrf @var string $base */ ?>
<?php if ($mode === 'totp'): ?>
    <h1>Bestätigungscode</h1>
    <p class="muted">Bitte den 6-stelligen Code aus Ihrer Authenticator-App eingeben.</p>
    <?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
    <form method="post" action="<?= e($base) ?>/login/totp" class="form">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <label>Code
            <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" required autofocus>
        </label>
        <button type="submit" class="btn btn-primary btn-block">Bestätigen</button>
    </form>
<?php else: ?>
    <h1>Anmelden</h1>
    <?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
    <form method="post" action="<?= e($base) ?>/login" class="form">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <label>Benutzername
            <input type="text" name="username" autocomplete="username" required autofocus>
        </label>
        <label>Passwort
            <input type="password" name="password" autocomplete="current-password" required>
        </label>
        <button type="submit" class="btn btn-primary btn-block">Anmelden</button>
    </form>
<?php endif; ?>
