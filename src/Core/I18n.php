<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Sprache der serverseitig erzeugten Seiten (Anmeldung). Die Oberfläche selbst übersetzt
 * im Browser (assets/js/i18n.js); Deutsch ist Standard.
 */
final class I18n
{
    private const EN = [
        'Anmelden' => 'Sign in',
        'Alle Postfächer.' => 'All your mailboxes.',
        'Ein Ort.' => 'One place.',
        'Ihre Mails, Termine und Kontakte – auf Ihrem eigenen Server, auf jedem Gerät.' => 'Your mail, calendar and contacts – on your own server, on every device.',
        'Alle Konten in einem Posteingang' => 'All accounts in one inbox',
        'Kalender und Kontakte, auch auf dem Telefon' => 'Calendar and contacts, on your phone too',
        'Verschlüsselt mit S/MIME und PGP' => 'Encrypted with S/MIME and PGP',
        'KI hilft – nur, wenn Sie es möchten' => 'AI helps – only when you want it to',
        'Willkommen zurück' => 'Welcome back',
        'Melden Sie sich an, um Ihre Postfächer zu öffnen.' => 'Sign in to open your mailboxes.',
        'Passwort anzeigen' => 'Show password',
        'Passwort verbergen' => 'Hide password',
        'Feststelltaste ist aktiv.' => 'Caps Lock is on.',
        'Wird angemeldet …' => 'Signing in …',
        'Abbrechen und neu anmelden' => 'Cancel and sign in again',
        'Bestätigungscode' => 'Verification code',
        'Bitte den 6-stelligen Code aus Ihrer Authenticator-App eingeben.' => 'Please enter the 6-digit code from your authenticator app.',
        'Code' => 'Code',
        'Bestätigen' => 'Confirm',
        'Benutzername' => 'Username',
        'Passwort' => 'Password',
        'oder' => 'or',
        'Mit Passkey anmelden' => 'Sign in with passkey',
        'Die Seite war zu lange geöffnet. Bitte erneut versuchen.' => 'The page was open for too long. Please try again.',
        'Zu viele fehlgeschlagene Versuche. Bitte in 15 Minuten erneut versuchen.' => 'Too many failed attempts. Please try again in 15 minutes.',
        'Benutzername oder Passwort ist falsch.' => 'Username or password is incorrect.',
        'Die Anmeldung ist abgelaufen. Bitte erneut anmelden.' => 'The sign-in has expired. Please sign in again.',
        'Der Code ist ungültig.' => 'The code is invalid.',
        'Die Anfrage ist abgelaufen. Bitte erneut versuchen.' => 'The request has expired. Please try again.',
        'Der Passkey hat Sie nicht bestätigt (PIN, Fingerabdruck oder Gesicht).' => 'The passkey did not verify you (PIN, fingerprint or face).',
        'Dieser Passkey ist hier nicht (mehr) eingerichtet.' => 'This passkey is not (or no longer) set up here.',
        'Dieser Passkey gehört zu einem anderen Benutzer.' => 'This passkey belongs to another user.',
        'Antwort des Passkeys ist ungültig.' => 'The passkey response is invalid.',
        'Antwort des Passkeys passt nicht zum Vorgang.' => 'The passkey response does not match the request.',
        'Der Passkey wurde für eine andere Adresse verwendet.' => 'The passkey was used for a different address.',
        'Der Passkey gehört zu einer anderen Adresse.' => 'The passkey belongs to a different address.',
        'Der Passkey wurde nicht bestätigt.' => 'The passkey was not confirmed.',
        'Die Signatur des Passkeys ist ungültig.' => 'The passkey signature is invalid.',
        'Dieser Passkey wurde möglicherweise kopiert. Anmeldung abgelehnt.' => 'This passkey may have been copied. Sign-in rejected.',
        'Dieser Passkey-Typ wird nicht unterstützt.' => 'This passkey type is not supported.',
        'Für MultiMailClient wird JavaScript benötigt.' => 'MultiMailClient requires JavaScript.',
        'Archivieren' => 'Archive',
        'Gelesen' => 'Mark read',
        'Später' => 'Later',
        'Datei zum Herunterladen' => 'File to download',
        'Dateien zum Herunterladen' => 'Files to download',
        'Der Link ist bis %s gültig.' => 'The link is valid until %s.',
        'Dieser Download-Link ist abgelaufen oder wurde zurückgezogen.' => 'This download link has expired or was withdrawn.',
        'Bitte fragen Sie den Absender nach einem neuen Link.' => 'Please ask the sender for a new link.',
        'Download nicht verfügbar' => 'Download not available',
    ];

    private static ?string $lang = null;

    public static function lang(): string
    {
        if (self::$lang === null) {
            try {
                self::$lang = Settings::get('language', 'de') === 'en' ? 'en' : 'de';
            } catch (\Throwable) {
                self::$lang = 'de';
            }
        }
        return self::$lang;
    }

    public static function set(?string $lang): void
    {
        self::$lang = $lang === null ? null : ($lang === 'en' ? 'en' : 'de');
    }

    public static function t(string $s): string
    {
        return self::lang() === 'en' ? (self::EN[$s] ?? $s) : $s;
    }
}
