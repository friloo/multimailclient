<?php
declare(strict_types=1);

/** HTML-Escaping für Vorlagen. */
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Text der Anmeldeseiten in der eingestellten Sprache (siehe App\Core\I18n). */
function tr(string $s): string
{
    return \App\Core\I18n::t($s);
}
