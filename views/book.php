<?php
/**
 * Öffentliche Buchungsseite – funktioniert ohne Skripte: erst Zeit wählen (Link mit ?t=…), dann Name und Adresse.
 * Dazu die Seite des Gastes (manageView): Termin ansehen, absagen, verschieben, als .ics herunterladen.
 * book.js ergänzt nur die Ortszeit, wenn der Browser in einer anderen Zeitzone ist.
 * @var string $title @var string $base @var string $self @var array|null $page @var string $owner @var string $lang @var callable $L
 * @var array $days @var array|null $chosen @var bool $gone @var string $form @var array $values
 * @var string|null $error @var string|null $notice @var array|null $done @var string $when @var string $message @var string $manage
 * @var bool $manageView @var array $booking @var bool $can @var bool $moving @var string $tz @var string $tzOffset
 */
$page ??= null; $days ??= []; $chosen ??= null; $gone ??= false; $values ??= []; $error ??= null; $notice ??= null; $done ??= null; $owner ??= '';
$lang ??= 'de'; $L ??= static fn (string $s) => $s; $manageView ??= false; $tz ??= ''; $tzOffset ??= '';
$when ??= '';
$timesList = static function (array $days, string $link) use ($L, $tz, $tzOffset): void { ?>
    <h2 class="book-step"><?= e($L('Zeit wählen')) ?></h2>
    <?php foreach ($days as $d): ?>
        <section class="book-day">
            <h3><?= e($d['label']) ?></h3>
            <div class="book-times">
                <?php foreach ($d['times'] as $t): ?>
                    <a class="btn btn-small" data-start="<?= e($t['start']) ?>" href="<?= e($link . 't=' . rawurlencode($t['start'])) ?>"><?= e($t['label']) ?></a>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>
    <p class="muted small book-tz" data-tz="<?= e($tz) ?>" data-local="<?= e($L('In Klammern: Ihre Ortszeit')) ?>"><?= e($L('Zeiten in')) ?> <?= e($tz) ?> (UTC<?= e($tzOffset) ?>).</p>
<?php };
?>
<!DOCTYPE html>
<html lang="<?= e($lang) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($title) ?></title>
    <link rel="stylesheet" href="<?= e($base) ?>/assets/css/app.css?v=<?= e(\App\App::VERSION) ?>">
    <script src="<?= e($base) ?>/assets/js/book.js?v=<?= e(\App\App::VERSION) ?>" defer></script>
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
        <span><?= (int) $page['duration_min'] ?> <?= e($L('Minuten')) ?></span>
        <?php if ($page['location'] !== ''): ?><span><?= e($page['location']) ?></span><?php endif; ?>
    </p>

    <?php if ($manageView): ?>
        <?php
        $st = ['confirmed' => 'Bestätigt', 'requested' => 'Wartet auf Bestätigung', 'cancelled' => 'Abgesagt', 'declined' => 'Abgelehnt'][$booking['status']] ?? $booking['status'];
        ?>
        <?php if ($notice !== null): ?><div class="alert alert-success"><?= e($notice) ?></div><?php endif; ?>
        <?php if ($error !== null): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
        <div class="book-done">
            <h2><?= e($L('Ihr Termin')) ?></h2>
            <p><b class="book-when" data-start="<?= e(gmdate('c', strtotime($booking['start_at'] . ' UTC'))) ?>"><?= e($when) ?></b></p>
            <p class="book-status book-status-<?= e($booking['status']) ?>"><?= e($L($st)) ?></p>
            <?php if (in_array($booking['status'], ['requested', 'confirmed'], true)): ?>
                <p><a href="<?= e($self . '/termin.ics') ?>"><?= e($L('In den Kalender eintragen (.ics)')) ?></a></p>
            <?php endif; ?>
        </div>
        <?php if (!$can): ?>
            <?php if (in_array($booking['status'], ['requested', 'confirmed'], true)): ?><p class="muted"><?= e($L('Diesen Termin können Sie hier nicht mehr ändern.')) ?></p><?php endif; ?>
        <?php elseif ($moving && $chosen !== null): ?>
            <p class="book-chosen"><b><?= e(\App\Http\BookingController::when($chosen['start'], $chosen['end'], $lang)) ?></b>
                · <a href="<?= e($self . '?move=1') ?>"><?= e($L('andere Zeit wählen')) ?></a></p>
            <form method="post" action="<?= e($self) ?>" class="form">
                <input type="hidden" name="form" value="<?= e($form) ?>">
                <input type="hidden" name="action" value="move">
                <input type="hidden" name="start" value="<?= e($chosen['start']) ?>">
                <button class="btn btn-primary btn-block" type="submit"><?= e($L('Auf diese Zeit verschieben')) ?></button>
            </form>
        <?php elseif ($moving): ?>
            <?php if ($gone): ?><div class="alert alert-error"><?= e($L('Diese Zeit ist leider nicht mehr frei. Bitte eine andere wählen.')) ?></div><?php endif; ?>
            <?php if (!$days): ?>
                <p><?= e($L('Zurzeit sind keine Termine frei. Bitte später noch einmal vorbeischauen.')) ?></p>
            <?php else: $timesList($days, $self . '?move=1&'); endif; ?>
            <p><a href="<?= e($self) ?>"><?= e($L('zurück')) ?></a></p>
        <?php else: ?>
            <div class="book-actions">
                <a class="btn" href="<?= e($self . '?move=1') ?>"><?= e($L('Anderen Termin wählen')) ?></a>
                <details class="book-cancel">
                    <summary class="btn"><?= e($L('Termin absagen')) ?></summary>
                    <form method="post" action="<?= e($self) ?>" class="form">
                        <input type="hidden" name="form" value="<?= e($form) ?>">
                        <input type="hidden" name="action" value="cancel">
                        <p><?= e($L('Wirklich absagen?')) ?></p>
                        <button class="btn btn-danger" type="submit"><?= e($L('Ja, absagen')) ?></button>
                    </form>
                </details>
            </div>
        <?php endif; ?>

    <?php else: ?>
        <?php if ((string) $page['description'] !== '' && $done === null): ?><p class="book-desc"><?= nl2br(e($page['description'])) ?></p><?php endif; ?>

        <?php if ($done !== null): ?>
            <div class="book-done">
                <?php if ($done['status'] === 'confirmed'): ?>
                    <h2><?= e($L('Termin gebucht')) ?></h2>
                    <p><b class="book-when" data-start="<?= e($done['start']) ?>"><?= e($when) ?></b></p>
                    <p><?= e($L('Sie bekommen gleich eine Einladung per E-Mail, die Sie in Ihren Kalender übernehmen können.')) ?></p>
                <?php else: ?>
                    <h2><?= e($L('Anfrage gesendet')) ?></h2>
                    <p><b class="book-when" data-start="<?= e($done['start']) ?>"><?= e($when) ?></b></p>
                    <p><?= e($L('Der Termin ist für Sie vorgemerkt. Sobald er bestätigt ist, bekommen Sie eine Einladung per E-Mail.')) ?></p>
                <?php endif; ?>
                <p class="small"><?= e($L('Diesen Link sollten Sie aufheben – damit können Sie den Termin absagen oder verschieben:')) ?><br>
                    <a class="book-manage" href="<?= e($manage) ?>"><?= e($manage) ?></a></p>
                <p><a href="<?= e($manage . '/termin.ics') ?>"><?= e($L('In den Kalender eintragen (.ics)')) ?></a></p>
            </div>
        <?php elseif ($chosen !== null): ?>
            <p class="book-chosen"><b class="book-when" data-start="<?= e($chosen['start']) ?>"><?= e(\App\Http\BookingController::when($chosen['start'], $chosen['end'], $lang)) ?></b>
                · <a href="<?= e($self) ?>"><?= e($L('andere Zeit wählen')) ?></a></p>
            <?php if ($error !== null): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
            <form method="post" action="<?= e($self) ?>" class="form">
                <input type="hidden" name="start" value="<?= e($chosen['start']) ?>">
                <input type="hidden" name="form" value="<?= e($form) ?>">
                <label class="book-hp" aria-hidden="true"><?= e($L('Website')) ?> <input name="website" tabindex="-1" autocomplete="off"></label>
                <label><?= e($L('Ihr Name')) ?> <input name="name" required maxlength="100" autocomplete="name" value="<?= e($values['name'] ?? '') ?>"></label>
                <label><?= e($L('Ihre E-Mail-Adresse')) ?> <input type="email" name="email" required maxlength="254" autocomplete="email" value="<?= e($values['email'] ?? '') ?>"></label>
                <label><?= e($L('Worum geht es?')) ?> <small><?= e($L('(freiwillig)')) ?></small> <textarea name="note" rows="3" maxlength="2000"><?= e($values['note'] ?? '') ?></textarea></label>
                <button class="btn btn-primary btn-block" type="submit"><?= e($L((int) $page['auto_confirm'] ? 'Termin buchen' : 'Termin anfragen')) ?></button>
            </form>
        <?php else: ?>
            <?php if ($error !== null): ?><div class="alert alert-error"><?= e($error) ?></div>
            <?php elseif ($gone): ?><div class="alert alert-error"><?= e($L('Diese Zeit ist leider nicht mehr frei. Bitte eine andere wählen.')) ?></div><?php endif; ?>
            <?php if (!$days): ?>
                <p><?= e($L('Zurzeit sind keine Termine frei. Bitte später noch einmal vorbeischauen.')) ?></p>
            <?php else: $timesList($days, $self . '?'); endif; ?>
        <?php endif; ?>
    <?php endif; ?>
<?php endif; ?>
</main>
</body>
</html>
