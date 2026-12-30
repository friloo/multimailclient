<?php
/**
 * Öffentliche Buchungsseite – ohne Skripte: erst Zeit wählen (Link mit ?t=…), dann Name und Adresse.
 * @var string $title @var string $base @var string $self @var array|null $page @var string $owner
 * @var array $days @var array|null $chosen @var bool $gone @var string $form @var array $values
 * @var string|null $error @var array|null $done @var string $when @var string $message
 */
$page ??= null; $days ??= []; $chosen ??= null; $gone ??= false; $values ??= []; $error ??= null; $done ??= null; $owner ??= '';
$fmt = static fn (string $iso) => \App\Http\BookingController::when($iso, $iso);
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($title) ?></title>
    <link rel="stylesheet" href="<?= e($base) ?>/assets/css/app.css?v=<?= e(\App\App::VERSION) ?>">
</head>
<body class="page book-page">
<main class="page-card book-card">
<?php if ($page === null): ?>
    <h1><?= e($title) ?></h1>
    <p><?= e($message ?? '') ?></p>
<?php else: ?>
    <?php if ($owner !== ''): ?><div class="book-owner"><?= e($owner) ?></div><?php endif; ?>
    <h1><?= e($page['title']) ?></h1>
    <p class="book-meta">
        <span><?= (int) $page['duration_min'] ?> Minuten</span>
        <?php if ($page['location'] !== ''): ?><span><?= e($page['location']) ?></span><?php endif; ?>
    </p>
    <?php if ((string) $page['description'] !== '' && $done === null): ?><p class="book-desc"><?= nl2br(e($page['description'])) ?></p><?php endif; ?>

    <?php if ($done !== null): ?>
        <div class="book-done">
            <?php if ($done['status'] === 'confirmed'): ?>
                <h2>Termin gebucht</h2>
                <p><b><?= e($when) ?></b></p>
                <p>Sie bekommen gleich eine Einladung per E-Mail, die Sie in Ihren Kalender übernehmen können.</p>
            <?php else: ?>
                <h2>Anfrage gesendet</h2>
                <p><b><?= e($when) ?></b></p>
                <p>Der Termin ist für Sie vorgemerkt. Sobald er bestätigt ist, bekommen Sie eine Einladung per E-Mail.</p>
            <?php endif; ?>
        </div>
    <?php elseif ($chosen !== null): ?>
        <p class="book-chosen"><b><?= e(\App\Http\BookingController::when($chosen['start'], $chosen['end'])) ?></b>
            · <a href="<?= e($self) ?>">andere Zeit wählen</a></p>
        <?php if ($error !== null): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
        <form method="post" action="<?= e($self) ?>" class="form">
            <input type="hidden" name="start" value="<?= e($chosen['start']) ?>">
            <input type="hidden" name="form" value="<?= e($form) ?>">
            <label class="book-hp" aria-hidden="true">Website <input name="website" tabindex="-1" autocomplete="off"></label>
            <label>Ihr Name <input name="name" required maxlength="100" autocomplete="name" value="<?= e($values['name'] ?? '') ?>"></label>
            <label>Ihre E-Mail-Adresse <input type="email" name="email" required maxlength="254" autocomplete="email" value="<?= e($values['email'] ?? '') ?>"></label>
            <label>Worum geht es? <small>(freiwillig)</small> <textarea name="note" rows="3" maxlength="2000"><?= e($values['note'] ?? '') ?></textarea></label>
            <button class="btn btn-primary btn-block" type="submit"><?= (int) $page['auto_confirm'] ? 'Termin buchen' : 'Termin anfragen' ?></button>
        </form>
    <?php else: ?>
        <?php if ($error !== null): ?><div class="alert alert-error"><?= e($error) ?></div>
        <?php elseif ($gone): ?><div class="alert alert-error">Diese Zeit ist leider nicht mehr frei. Bitte eine andere wählen.</div><?php endif; ?>
        <?php if (!$days): ?>
            <p>Zurzeit sind keine Termine frei. Bitte später noch einmal vorbeischauen.</p>
        <?php else: ?>
            <h2 class="book-step">Zeit wählen</h2>
            <?php foreach ($days as $d): ?>
                <section class="book-day">
                    <h3><?= e($d['label']) ?></h3>
                    <div class="book-times">
                        <?php foreach ($d['times'] as $t): ?>
                            <a class="btn btn-small" href="<?= e($self . '?t=' . rawurlencode($t['start'])) ?>"><?= e($t['label']) ?></a>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endforeach; ?>
            <p class="muted small">Zeiten in <?= e(\App\Calendar\Calendar::timezone()) ?>.</p>
        <?php endif; ?>
    <?php endif; ?>
<?php endif; ?>
</main>
</body>
</html>
