<?php
declare(strict_types=1);

namespace App\Support;

use App\Ai\AiException;
use App\Ai\Assistant;
use App\Ai\Providers;
use App\Calendar\Calendar;
use App\Calendar\Ics;
use App\Core\Audit;
use App\Core\Config;
use App\Core\Database;
use App\Core\Log;
use App\Core\Settings;
use App\Mail\Accounts;
use App\Mail\MailService;
use App\Mail\MessageBuilder;
use App\Mail\Sync;

/**
 * Morgen-Mail: der Tagesüberblick jeden Morgen als E-Mail an sich selbst – ungelesene wichtige Post,
 * Termine von heute und morgen, offene Einladungen und KI-Freigaben. Verschickt vom Cronjob.
 *
 * Mit eingerichteter KI (und eingeschalteter Option) schreibt die KI die Einleitung und wählt das Wichtigste aus;
 * sonst enthält die Mail eine schlichte Liste. Ungelesene Mails bleiben ungelesen.
 */
final class MorningMail
{
    /** Spätestens so viele Stunden nach der eingestellten Uhrzeit wird noch verschickt (Cron war aus). */
    private const LATE_HOURS = 4;
    private const DAYS = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];

    /** @return array{enabled: bool, time: string, weekend: bool, ai: bool, account_id: ?int, last: ?string} */
    public static function config(): array
    {
        $acc = Settings::get('morning_mail_account');
        return [
            'enabled' => (bool) Settings::get('morning_mail', false),
            'time' => self::normTime((string) Settings::get('morning_mail_time', '07:00')),
            'weekend' => (bool) Settings::get('morning_mail_weekend', false),
            'ai' => (bool) Settings::get('morning_mail_ai', true),
            'account_id' => $acc !== null && $acc !== '' ? (int) $acc : null,
            'last' => Settings::get('morning_mail_last') ?: null,
        ];
    }

    public static function save(array $in): array
    {
        if (array_key_exists('enabled', $in)) {
            Settings::set('morning_mail', filter_var($in['enabled'], FILTER_VALIDATE_BOOLEAN));
        }
        if (array_key_exists('time', $in)) {
            $t = (string) $in['time'];
            if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $t)) {
                throw new \InvalidArgumentException('Bitte eine Uhrzeit wie 07:00 angeben.');
            }
            Settings::set('morning_mail_time', self::normTime($t));
        }
        if (array_key_exists('weekend', $in)) {
            Settings::set('morning_mail_weekend', filter_var($in['weekend'], FILTER_VALIDATE_BOOLEAN));
        }
        if (array_key_exists('ai', $in)) {
            Settings::set('morning_mail_ai', filter_var($in['ai'], FILTER_VALIDATE_BOOLEAN));
        }
        if (array_key_exists('account_id', $in)) {
            $id = (int) $in['account_id'];
            if ($id > 0 && Accounts::find($id) === null) {
                throw new \InvalidArgumentException('Konto nicht gefunden.');
            }
            Settings::set('morning_mail_account', $id > 0 ? $id : null);
        }
        return self::config();
    }

    private static function normTime(string $t): string
    {
        return preg_match('/^(\d{1,2}):(\d{2})$/', $t, $m) ? sprintf('%02d:%02d', (int) $m[1], (int) $m[2]) : '07:00';
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', Ics::zone(Calendar::timezone()) ?? new \DateTimeZone('UTC'));
    }

    /** Ist heute eine Morgen-Mail fällig? */
    public static function due(?\DateTimeImmutable $now = null, ?array $cfg = null): bool
    {
        $cfg ??= self::config();
        $now ??= self::now();
        if (!$cfg['enabled']) {
            return false;
        }
        if (!$cfg['weekend'] && (int) $now->format('N') >= 6) {
            return false;
        }
        if ($cfg['last'] === $now->format('Y-m-d')) {
            return false;
        }
        [$h, $m] = array_map('intval', explode(':', $cfg['time']));
        $at = $now->setTime($h, $m);
        return $now >= $at && $now < $at->modify('+' . self::LATE_HOURS . ' hours');
    }

    /** Vom Cronjob aufgerufen. */
    public static function run(): bool
    {
        if (!self::due()) {
            return false;
        }
        // Zuerst vermerken: Lieber einmal keine Mail als zwei, falls etwas schiefgeht
        Settings::set('morning_mail_last', self::now()->format('Y-m-d'));
        try {
            self::send();
            return true;
        } catch (\Throwable $e) {
            Log::exception($e, 'Morgen-Mail');
            return false;
        }
    }

    /**
     * Daten wie für den Tagesüberblick: ungelesene Mails (ohne eigene automatische Mails) und Termine.
     * @return array{list: array, mails: list<array>, events: list<array>}
     */
    public static function collect(int $eventDays = 3): array
    {
        $svc = new MailService();
        $list = $svc->list('unread', '', 80, 0);
        // Eigene Mails (frühere Morgen-Mails, Erinnerungen an sich selbst) gehören nicht in den Überblick
        $own = Sync::ownAddresses();
        $items = array_values(array_filter($list['items'], static fn ($m) => !isset($own[strtolower((string) $m['from_email'])])));
        $list['total'] = max(0, (int) $list['total'] - (count($list['items']) - count($items)));
        $mails = array_map(static fn ($m) => [
            'id' => $m['id'],
            'from' => $m['from_name'] !== '' ? $m['from_name'] . ' <' . $m['from_email'] . '>' : $m['from_email'],
            'subject' => (string) $m['subject'],
            'snippet' => (string) $m['snippet'],
            'date' => (string) $m['date'],
            'account' => (string) ($m['account_name'] ?? ''),
        ], array_values(array_filter($items, static fn ($m) => !$m['is_newsletter'] || count($items) < 30)));
        $events = [];
        foreach (Calendar::upcoming($eventDays, 30) as $e) {
            $row = ['all_day' => $e['all_day'] ? 1 : 0,
                'start_at' => $e['all_day'] ? $e['occ_start'] . ' 00:00:00' : str_replace(['T', 'Z'], [' ', ''], $e['occ_start']),
                'end_at' => $e['all_day'] ? $e['occ_end'] . ' 00:00:00' : str_replace(['T', 'Z'], [' ', ''], $e['occ_end'])];
            $events[] = [
                'when' => Calendar::when($row, true),
                'summary' => $e['summary'],
                'location' => $e['location'],
                'status' => $e['my_partstat'] === 'NEEDS-ACTION' ? 'Einladung noch nicht beantwortet' : '',
                'start' => $e['occ_start'],
            ];
        }
        $list['items'] = $items;
        return ['list' => $list, 'mails' => $mails, 'events' => $events];
    }

    public static function todayLabel(?\DateTimeImmutable $now = null): string
    {
        $now ??= self::now();
        return self::DAYS[(int) $now->format('N') - 1] . ', ' . $now->format('d.m.Y H:i');
    }

    /** Morgen-Mail jetzt zusammenstellen und verschicken (auch für „Probe senden“). */
    public static function send(): array
    {
        $cfg = self::config();
        $account = $cfg['account_id'] ? Accounts::find($cfg['account_id']) : null;
        $account ??= Accounts::all(true)[0] ?? null;
        if ($account === null) {
            throw new \InvalidArgumentException('Es ist kein aktives Konto eingerichtet.');
        }
        $now = self::now();
        $data = self::collect(2);
        $byId = [];
        foreach ($data['list']['items'] as $m) {
            $byId[$m['id']] = $m;
        }
        $ai = null;
        if ($cfg['ai'] && ($claude = Providers::fromSettings()) !== null) {
            try {
                $ai = (new Assistant($claude))->briefing($data['mails'], $data['events'], self::todayLabel($now)) + ['by' => $claude->label()];
                Audit::log('ai.briefing', ['mails' => count($data['mails']), 'events' => count($data['events']), 'model' => $claude->model(), 'mail' => true], 'cron');
            } catch (AiException $e) {
                Log::warning('Morgen-Mail ohne KI: ' . $e->getMessage());
            }
        }
        $pending = (int) Database::get()->value("SELECT COUNT(*) FROM #__drafts WHERE status = 'pending_approval'");
        $content = self::render($now, $data, $ai, $pending, $byId, HealthAlerts::forMorningMail());

        $me = ['name' => (string) $account['display_name'], 'email' => (string) $account['email']];
        $b = new MessageBuilder();
        $b->from = $me;
        $b->to = [$me];
        $b->subject = 'Ihr Tag: ' . self::DAYS[(int) $now->format('N') - 1] . ', ' . $now->format('j.n.') . ' – '
            . $data['list']['total'] . ' ungelesen, ' . count(array_filter($data['events'], static fn ($e) => self::isToday($e, $now))) . ' Termine heute';
        $b->text = $content['text'];
        $b->html = $content['html'];
        $b->extraHeaders = ['Auto-Submitted' => 'auto-generated', 'X-Auto-Response-Suppress' => 'All'];
        Accounts::smtp($account)->send((string) $account['email'], [(string) $account['email']], $b->build());
        Audit::log('morning_mail.sent', ['account' => (int) $account['id'], 'unread' => $data['list']['total']], 'cron');
        return ['ok' => true, 'to' => (string) $account['email']];
    }

    private static function isToday(array $e, \DateTimeImmutable $now): bool
    {
        $s = (string) $e['start'];
        if (strlen($s) === 10) {
            return $s === $now->format('Y-m-d');
        }
        return (new \DateTimeImmutable($s))->setTimezone($now->getTimezone())->format('Y-m-d') === $now->format('Y-m-d');
    }

    /**
     * @return array{text: string, html: string}
     */
    public static function render(\DateTimeImmutable $now, array $data, ?array $ai, int $pending, array $byId, array $health = []): array
    {
        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $base = rtrim(Push::siteUrl(), '/');
        $link = static fn (string $hash): string => $base !== '' ? $base . '/' . $hash : '';
        $hour = (int) $now->format('G');
        $greet = $hour < 11 ? 'Guten Morgen' : ($hour < 17 ? 'Guten Tag' : 'Guten Abend');
        $title = $greet . ' – ' . self::DAYS[(int) $now->format('N') - 1] . ', ' . $now->format('j.n.Y');
        $text = [$title, ''];
        $html = ['<h1 style="font-size:20px;margin:0 0 12px">' . $esc($title) . '</h1>'];

        if ($ai !== null && $ai['overview'] !== '') {
            $text[] = $ai['overview'];
            $text[] = '';
            $html[] = '<p style="margin:0 0 16px;line-height:1.5">' . $esc($ai['overview']) . '</p>';
        }

        $h2 = static fn (string $t): string => '<h2 style="font-size:15px;margin:20px 0 8px;color:#0f172a">' . $t . '</h2>';
        $li = static fn (string $main, string $sub = '', string $href = ''): string => '<li style="margin:0 0 8px">'
            . ($href !== '' ? '<a href="' . $href . '" style="color:#1d4ed8;text-decoration:none;font-weight:600">' . $main . '</a>' : '<b>' . $main . '</b>')
            . ($sub !== '' ? '<br><span style="color:#475569">' . $sub . '</span>' : '') . '</li>';

        // Termine heute und morgen
        $today = array_values(array_filter($data['events'], static fn ($e) => self::isToday($e, $now)));
        $later = array_values(array_filter($data['events'], static fn ($e) => !self::isToday($e, $now)));
        $text[] = 'TERMINE HEUTE';
        $html[] = $h2('Termine heute');
        if ($today) {
            $html[] = '<ul style="padding-left:18px;margin:0">';
            foreach ($today as $e) {
                $sub = trim($e['when'] . ($e['location'] !== '' ? ' · ' . $e['location'] : '') . ($e['status'] !== '' ? ' · ' . $e['status'] : ''));
                $text[] = '- ' . $e['when'] . ': ' . $e['summary'] . ($e['location'] !== '' ? ' (' . $e['location'] . ')' : '') . ($e['status'] !== '' ? ' [' . $e['status'] . ']' : '');
                $html[] = $li($esc($e['summary']), $esc($sub), $esc($link('#/calendar')));
            }
            $html[] = '</ul>';
        } else {
            $text[] = '(keine)';
            $html[] = '<p style="color:#64748b;margin:0">Keine Termine.</p>';
        }
        if ($later) {
            $text[] = '';
            $text[] = 'MORGEN';
            $html[] = $h2('Morgen');
            $html[] = '<ul style="padding-left:18px;margin:0">';
            foreach (array_slice($later, 0, 8) as $e) {
                $text[] = '- ' . $e['when'] . ': ' . $e['summary'];
                $html[] = $li($esc($e['summary']), $esc($e['when'] . ($e['location'] !== '' ? ' · ' . $e['location'] : '')));
            }
            $html[] = '</ul>';
        }

        // Wichtige Mails
        $text[] = '';
        $total = (int) $data['list']['total'];
        $text[] = 'POST (' . $total . ' ungelesen)';
        $html[] = $h2('Post · ' . $total . ' ungelesen');
        $important = [];
        if ($ai !== null) {
            foreach ($ai['important'] as $i) {
                if (isset($byId[$i['id']])) {
                    $important[] = [$byId[$i['id']], $i['why']];
                }
            }
        } else {
            foreach (array_slice(array_values(array_filter($data['list']['items'], static fn ($m) => !$m['is_newsletter'])), 0, 8) as $m) {
                $important[] = [$m, ''];
            }
        }
        if ($important) {
            $html[] = '<ul style="padding-left:18px;margin:0">';
            foreach ($important as [$m, $why]) {
                $from = (string) ($m['from_name'] ?: $m['from_email']);
                $text[] = '- ' . $from . ': ' . $m['subject'] . ($why !== '' ? ' – ' . $why : '');
                $html[] = $li($esc((string) $m['subject'] ?: '(ohne Betreff)'), $esc($from . ($why !== '' ? ' – ' . $why : '')), $esc($link('#/v/inbox/' . $m['id'])));
            }
            $html[] = '</ul>';
            $rest = $total - count($important);
            if ($rest > 0) {
                $text[] = '… und ' . $rest . ' weitere';
                $html[] = '<p style="color:#64748b;margin:4px 0 0">… und ' . $rest . ' weitere.</p>';
            }
        } else {
            $text[] = $total ? '(nichts Dringendes)' : '(alles gelesen)';
            $html[] = '<p style="color:#64748b;margin:0">' . ($total ? 'Nichts Dringendes.' : 'Alles gelesen.') . '</p>';
        }

        if ($ai !== null && $ai['todos']) {
            $text[] = '';
            $text[] = 'ZU TUN';
            $html[] = $h2('Zu tun');
            $html[] = '<ul style="padding-left:18px;margin:0">';
            foreach ($ai['todos'] as $t) {
                $text[] = '- ' . $t;
                $html[] = '<li style="margin:0 0 6px">' . $esc($t) . '</li>';
            }
            $html[] = '</ul>';
        }
        if ($pending > 0) {
            $msg = $pending === 1 ? 'Ein KI-Entwurf wartet auf Ihre Freigabe.' : $pending . ' KI-Entwürfe warten auf Ihre Freigabe.';
            $text[] = '';
            $text[] = $msg;
            $html[] = '<p style="margin:16px 0 0;padding:10px 12px;background:#f5f3ff;border-radius:8px">'
                . ($base !== '' ? '<a href="' . $esc($link('#/approvals')) . '" style="color:#6d28d9">' . $esc($msg) . '</a>' : $esc($msg)) . '</p>';
        }

        if ($health) {
            $bad = count(array_filter($health, static fn ($c) => $c['status'] === 'bad'));
            $head = $bad ? 'Systemzustand: ' . ($bad === 1 ? 'ein Problem' : $bad . ' Probleme') : 'Systemzustand: bitte prüfen';
            $text[] = '';
            $text[] = mb_strtoupper($head);
            $html[] = '<div style="margin:20px 0 0;padding:10px 12px;border-radius:8px;background:' . ($bad ? '#fef2f2' : '#fffbeb') . '">'
                . '<b style="color:' . ($bad ? '#b91c1c' : '#92400e') . '">' . ($base !== '' ? '<a href="' . $esc($link('#/settings/health')) . '" style="color:inherit">' . $esc($head) . '</a>' : $esc($head)) . '</b>'
                . '<ul style="padding-left:18px;margin:6px 0 0">';
            foreach (array_slice($health, 0, 8) as $c) {
                $text[] = '- ' . $c['group'] . ' · ' . $c['label'] . ': ' . $c['value'];
                $html[] = '<li style="margin:0 0 4px">' . $esc($c['group'] . ' · ' . $c['label']) . ': ' . $esc((string) $c['value']) . '</li>';
            }
            $html[] = '</ul></div>';
        }

        $foot = 'Morgen-Mail aus MultiMailClient' . ($ai !== null ? ' · Zusammenfassung von ' . ($ai['by'] ?? 'der KI') . ' – wichtige Angaben bitte in den Nachrichten prüfen' : '')
            . ' · Abschalten unter Einstellungen → Allgemein → Morgen-Mail';
        $text[] = '';
        $text[] = '– ' . $foot;
        if ($base !== '') {
            $text[] = $base . '/';
        }
        $html[] = '<p style="color:#94a3b8;font-size:12px;margin:24px 0 0">' . $esc($foot) . '</p>';

        return [
            'text' => implode("\n", $text),
            'html' => '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1f2937;max-width:640px">'
                . implode("\n", $html) . '</body></html>',
        ];
    }
}
