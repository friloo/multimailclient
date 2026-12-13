<?php
/** @var int $step @var ?string $error @var array $checks @var bool $ok @var array $db @var string $csrf @var string $base @var array $old */
$action = $base . '/index.php?step=';
$steps = [1 => 'Systemprüfung', 2 => 'Datenbank', 3 => 'Zugang', 4 => 'Fertig'];
?>
<ol class="steps">
    <?php foreach ($steps as $n => $label): ?>
        <li class="<?= $n === $step ? 'active' : ($n < $step ? 'done' : '') ?>"><span><?= $n ?></span><?= e($label) ?></li>
    <?php endforeach; ?>
</ol>

<?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>

<?php if ($step === 1): ?>
    <h1>Willkommen</h1>
    <p>Dieser Assistent richtet MultiMailClient in drei Schritten ein. Zuerst wird geprüft, ob der Server alles Nötige mitbringt.</p>
    <ul class="checks">
        <?php foreach ($checks as $c): ?>
            <li class="<?= $c['ok'] ? 'ok' : ($c['required'] ? 'fail' : 'warn') ?>">
                <strong><?= $c['ok'] ? '✓' : ($c['required'] ? '✗' : '!') ?></strong>
                <span><?= e($c['label']) ?><?php if (!$c['ok']): ?><small><?= e($c['hint']) ?><?= $c['required'] ? '' : ' (optional)' ?></small><?php endif; ?></span>
            </li>
        <?php endforeach; ?>
    </ul>
    <?php if ($ok): ?>
        <a class="btn btn-primary btn-block" href="<?= e($action) ?>2">Weiter zur Datenbank</a>
    <?php else: ?>
        <div class="alert alert-error">Bitte die rot markierten Punkte beheben und die Seite neu laden.</div>
    <?php endif; ?>

<?php elseif ($step === 2): ?>
    <h1>Datenbank</h1>
    <p class="muted">Die Zugangsdaten finden Sie in der Verwaltung Ihres Hosters. Die Datenbank muss bereits existieren.</p>
    <form method="post" action="<?= e($action) ?>2" class="form">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <div class="row">
            <label class="grow">Server
                <input type="text" name="host" value="<?= e($old['host'] ?? $db['host'] ?? 'localhost') ?>" required>
            </label>
            <label class="w-port">Port
                <input type="number" name="port" value="<?= e($old['port'] ?? $db['port'] ?? 3306) ?>" required>
            </label>
        </div>
        <label>Datenbankname
            <input type="text" name="name" value="<?= e($old['name'] ?? $db['name'] ?? '') ?>" required>
        </label>
        <label>Benutzer
            <input type="text" name="user" value="<?= e($old['user'] ?? $db['user'] ?? '') ?>" autocomplete="off" required>
        </label>
        <label>Passwort
            <input type="password" name="pass" autocomplete="new-password">
        </label>
        <label>Tabellenpräfix
            <input type="text" name="prefix" value="<?= e($old['prefix'] ?? $db['prefix'] ?? 'mmc_') ?>" pattern="[A-Za-z0-9_]{0,20}">
            <small>Nützlich, wenn sich mehrere Programme eine Datenbank teilen.</small>
        </label>
        <button type="submit" class="btn btn-primary btn-block">Verbindung prüfen und weiter</button>
    </form>

<?php elseif ($step === 3): ?>
    <h1>Ihr Zugang</h1>
    <p class="muted">Mit diesen Daten melden Sie sich künftig an. Die Mailkonten richten Sie danach in der Anwendung ein.</p>
    <form method="post" action="<?= e($action) ?>3" class="form">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <label>Benutzername
            <input type="text" name="username" value="<?= e($old['username'] ?? '') ?>" autocomplete="username" required minlength="3">
        </label>
        <label>Passwort (mind. 10 Zeichen)
            <input type="password" name="password" autocomplete="new-password" required minlength="10">
        </label>
        <label>Passwort wiederholen
            <input type="password" name="password2" autocomplete="new-password" required minlength="10">
        </label>
        <button type="submit" class="btn btn-primary btn-block">Jetzt installieren</button>
    </form>

<?php else: ?>
    <h1>Geschafft!</h1>
    <p>MultiMailClient ist installiert.</p>
    <div class="alert alert-info">
        <strong>Abruf im Hintergrund (empfohlen):</strong> Richten Sie in Ihrer Hosting-Verwaltung einen Cronjob ein, der alle 5 Minuten läuft:
        <code class="block">php <?= e($root ?? '') ?>/cron.php</code>
        oder als Webcron:
        <code class="block"><?= e(($base_url ?? '') . '/cron?key=' . ($cron_key ?? '')) ?></code>
        Ohne Cronjob werden neue Mails abgerufen, solange die Anwendung geöffnet ist.
    </div>
    <a class="btn btn-primary btn-block" href="<?= e($base) ?>/login">Zur Anmeldung</a>
<?php endif; ?>
