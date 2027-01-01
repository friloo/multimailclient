<?php
declare(strict_types=1);

namespace App\Http;

use App\Calendar\Calendar;
use App\Mail\SavedSearches;
use App\Mail\Tags;
use App\Ai\Claude;
use App\Ai\Providers;
use App\App;
use App\Core\Auth;
use App\Core\Config;
use App\Core\Database;
use App\Core\Log;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Settings;
use App\Core\View;
use App\Mail\Accounts;
use App\Mail\Attachments;
use App\Mail\AutoReply;
use App\Calendar\Reminders;
use App\Calendar\Subscriptions;
use App\Mail\MailService;
use App\Mail\MailboxMove;
use App\Mail\SearchIndex;
use App\Mail\Rules;
use App\Support\Push;
use App\Support\MorningMail;
use App\Mail\Contacts;
use App\Mail\Drafts;
use App\Mail\Folders;
use App\Mail\SharedFiles;
use App\Mail\Snooze;
use App\Mail\Sync;
use App\Mail\Threads;
use App\Update\Version;

final class AppController
{
    /** Die Oberfläche (Single-Page-App). */
    public function shell(Request $req): Response
    {
        self::rememberSiteUrl($req);
        return Response::html(View::render('app', [
            'base' => $req->basePath,
            'csrf' => Session::csrfToken(),
            'version' => App::VERSION,
            'theme' => (string) Settings::get('theme', 'auto'),
            'lang' => Settings::get('language', 'de') === 'en' ? 'en' : 'de',
            'density' => Settings::get('density', 'comfortable') === 'compact' ? 'compact' : 'comfortable',
            'ui_style' => Settings::get('ui_style', 'modern') === 'classic' ? 'classic' : 'modern',
        ], null))->header('Cache-Control', 'no-store');
    }

    /**
     * Service Worker unter der Adresse der App, damit er die ganze App abdeckt (Offline-Lesen, Push).
     * Der Inhalt liegt in assets/js/sw.js.
     */
    public function serviceWorker(Request $req): Response
    {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/js/sw.js');
        return (new Response($js, 200))
            ->header('Content-Type', 'text/javascript; charset=utf-8')
            ->header('Cache-Control', 'no-cache');
    }

    public function manifest(Request $req): Response
    {
        $base = $req->basePath;
        $data = [
            'name' => App::NAME,
            'short_name' => 'Mail',
            'start_url' => $base . '/',
            'scope' => $base . '/',
            'display' => 'standalone',
            'background_color' => '#0f172a',
            'theme_color' => '#4f46e5',
            'icons' => [
                ['src' => $base . '/assets/img/icon.svg', 'sizes' => 'any', 'type' => 'image/svg+xml', 'purpose' => 'any maskable'],
                ['src' => $base . '/assets/img/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png'],
                ['src' => $base . '/assets/img/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png'],
            ],
        ];
        return Response::json($data)->header('Content-Type', 'application/manifest+json');
    }

    /** Startdaten für die Oberfläche. */
    public function bootstrap(Request $req): Response
    {
        $user = Auth::user();
        return Response::json([
            'user' => ['username' => $user['username'], 'is_admin' => (bool) $user['is_admin'], 'totp_enabled' => (bool) $user['totp_enabled']],
            'csrf' => Session::csrfToken(),
            'version' => (new Version())->full(),
            'settings' => self::publicSettings(),
        ] + self::countsData());
    }

    /** Befehlspalette (Strg+K): passende Mails, Kontakte und Termine zu einem Suchbegriff. */
    public function palette(Request $req): Response
    {
        Session::release();
        $q = trim(mb_substr((string) ($req->query['q'] ?? ''), 0, 200));
        if (mb_strlen($q) < 2) {
            return Response::json(['mails' => [], 'contacts' => [], 'events' => []]);
        }
        $db = Database::get();
        $mails = [];
        try {
            foreach ((new MailService())->list('all', $q, 6)['items'] as $m) {
                $mails[] = ['id' => $m['id'], 'subject' => $m['subject'], 'from' => $m['from_name'] !== '' ? $m['from_name'] : $m['from_email'], 'date' => $m['date']];
            }
        } catch (\Throwable $e) {
            Log::warning('Befehlspalette, Mailsuche: ' . $e->getMessage());
        }
        $contacts = array_slice(\App\Mail\Contacts::matching($q), 0, 5);
        // Termine: Titel und Ort sind verschlüsselt – gefiltert wird nach dem Lesen
        $ql = mb_strtolower($q);
        $events = [];
        foreach ($db->all(
            'SELECT id, summary, location, start_at, all_day FROM #__events WHERE hidden = 0 AND start_at >= :from ORDER BY start_at ASC LIMIT 5000',
            ['from' => gmdate('Y-m-d H:i:s', time() - 30 * 86400)]
        ) as $e) {
            if (str_contains(mb_strtolower((string) $e['summary']), $ql) || str_contains(mb_strtolower((string) $e['location']), $ql)) {
                $events[] = [
                    'id' => (int) $e['id'], 'summary' => $e['summary'], 'location' => $e['location'],
                    'start' => MailService::iso($e['start_at']), 'all_day' => (bool) $e['all_day'],
                ];
                if (count($events) >= 5) {
                    break;
                }
            }
        }
        return Response::json([
            'mails' => $mails,
            'contacts' => array_map(static fn ($c) => ['id' => (int) $c['id'], 'email' => $c['email'], 'name' => $c['name']], $contacts),
            'events' => $events,
        ]);
    }

    public function counts(Request $req): Response
    {
        return Response::json(self::countsData());
    }

    /** Nur der Postfachstand – für die kurze Abfrage alle paar Sekunden. */
    public function stamp(Request $req): Response
    {
        Session::release();
        return Response::json(['stamp' => self::mailboxStamp()]);
    }

    /**
     * Fingerabdruck des Postfachs: neueste Nachricht, Anzahl und Ungelesene je Ordner, Entwürfe.
     * Ändert er sich, lädt die Oberfläche Liste und Zähler neu – egal ob die Änderung aus diesem
     * Fenster, vom Abruf im Hintergrund oder von einem anderen Gerät kommt.
     */
    public static function mailboxStamp(): string
    {
        $db = Database::get();
        $parts = [(string) $db->value('SELECT COALESCE(MAX(id), 0) FROM #__messages')];
        foreach ($db->all('SELECT id, total, unread FROM #__folders ORDER BY id') as $f) {
            $parts[] = $f['id'] . ':' . $f['total'] . ':' . $f['unread'];
        }
        foreach ($db->all('SELECT status, COUNT(*) AS n FROM #__drafts GROUP BY status ORDER BY status') as $d) {
            $parts[] = $d['status'] . '=' . $d['n'];
        }
        $parts[] = 'b=' . \App\Calendar\Booking::openCount();
        return substr(hash('sha256', implode('|', $parts)), 0, 16);
    }

    public static function countsData(): array
    {
        $db = Database::get();
        $accounts = [];
        foreach (Accounts::all() as $a) {
            $pub = Accounts::toPublic($a, false);
            $pub['folders'] = array_map([Folders::class, 'toPublic'], Folders::forAccount((int) $a['id']));
            $accounts[] = $pub;
        }
        $unifiedUnread = (int) $db->value("SELECT COALESCE(SUM(f.unread), 0) FROM #__folders f JOIN #__accounts a ON a.id = f.account_id WHERE f.role = 'inbox' AND a.enabled = 1");
        $flagged = (int) $db->value("SELECT COUNT(*) FROM #__messages m JOIN #__folders f ON f.id = m.folder_id JOIN #__accounts a ON a.id = m.account_id WHERE m.flagged = 1 AND a.enabled = 1 AND (f.role IS NULL OR f.role <> 'trash')");
        $pending = (int) $db->value("SELECT COUNT(*) FROM #__drafts WHERE status = 'pending_approval'");
        $drafts = (int) $db->value("SELECT COUNT(*) FROM #__drafts WHERE status = 'draft'");
        $scheduled = (int) $db->value("SELECT COUNT(*) FROM #__drafts WHERE status = 'scheduled'");
        // Offene Einladungen, auf die noch nicht geantwortet wurde
        $hiddenAcc = Calendar::hiddenAccounts();
        $invites = (int) $db->value(
            "SELECT COUNT(*) FROM #__events e JOIN #__accounts a ON a.id = e.account_id WHERE a.enabled = 1 AND e.source = 'invite' AND e.hidden = 0
             AND e.status <> 'CANCELLED' AND e.my_partstat = 'NEEDS-ACTION' AND e.organizer_email <> '' AND (e.end_at > :now OR e.rrule <> '')"
            . ($hiddenAcc ? ' AND e.account_id NOT IN (' . implode(',', array_map('intval', $hiddenAcc)) . ')' : ''),
            ['now' => gmdate('Y-m-d H:i:s')]
        );
        try {
            $svc = new MailService();
            $waiting = $svc->countView('waiting');
            $awaiting = $svc->countView('awaiting');
        } catch (\Throwable) {
            $waiting = $awaiting = 0;
        }
        return [
            'accounts' => $accounts,
            'stamp' => self::mailboxStamp(),
            'searches' => SavedSearches::all(true),
            'tags' => Tags::all(),
            'unified' => [
                'inbox_unread' => $unifiedUnread, 'flagged' => $flagged, 'pending' => $pending, 'drafts' => $drafts,
                'scheduled' => $scheduled, 'snoozed' => Snooze::count(), 'invites' => $invites, 'waiting' => $waiting, 'awaiting' => $awaiting,
                'bookings' => \App\Calendar\Booking::openCount(),
            ],
        ];
    }

    public static function publicSettings(): array
    {
        $s = Settings::all();
        return [
            'images_default' => $s['images_default'],
            'mark_read_on_open' => (bool) $s['mark_read_on_open'],
            'sync_interval' => (int) $s['sync_interval'],
            'theme' => $s['theme'],
            'language' => ($s['language'] ?? 'de') === 'en' ? 'en' : 'de',
            'density' => $s['density'] === 'compact' ? 'compact' : 'comfortable',
            'ui_style' => ($s['ui_style'] ?? 'modern') === 'classic' ? 'classic' : 'modern',
            'sender_icons' => (bool) ($s['sender_icons'] ?? true),
            'undo_send_seconds' => (int) ($s['undo_send_seconds'] ?? 10),
            'link_threshold_mb' => (int) ($s['link_threshold_mb'] ?? 10),
            'upload_max_bytes' => self::uploadMaxBytes(),
            'link_days' => (int) ($s['link_days'] ?? 14),
            'page_size' => (int) $s['page_size'],
            'ai_unsubscribe_mailto' => (bool) $s['ai_unsubscribe_mailto'],
            'privacy_url' => (string) $s['privacy_url'],
            'timezone' => (string) $s['timezone'],
            'mail_cache_mb' => (int) $s['mail_cache_mb'],
            'search_fulltext' => (bool) ($s['search_fulltext'] ?? true),
            'spam_learning' => (bool) ($s['spam_learning'] ?? true),
            'cron_last_run' => $s['cron_last_run'],
            'ai_rewrite_configured' => Providers::configured(),
            'ai_provider' => Providers::current(),
            'ai_label' => Providers::label(),
            'ai_host' => Providers::host(),
            'ai_providers' => Providers::publicList(),
            'ai_model' => (string) ($s['ai_model'] ?? '') ?: Claude::DEFAULT_MODEL,
            'sidebar_collapsed' => array_values(array_map('strval', is_array($s['sidebar_collapsed'] ?? null) ? $s['sidebar_collapsed'] : [])),
        ];
    }

    /**
     * Eigene Adresse merken (nur über https): Push braucht sie als Absender gegenüber Apple, die Morgen-Mail für Links –
     * auch bei Installationen, deren config.php noch keine „base_url“ hat.
     */
    /** Größte Datei, die PHP beim Hochladen annimmt (upload_max_filesize / post_max_size). */
    public static function uploadMaxBytes(): int
    {
        $parse = static function (string $v): int {
            $v = trim($v);
            $n = (int) $v;
            return match (strtolower(substr($v, -1))) {
                'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n,
            };
        };
        $vals = array_filter([$parse((string) ini_get('upload_max_filesize')), $parse((string) ini_get('post_max_size'))], static fn ($x) => $x > 0);
        return $vals ? max(0, min($vals) - 64 * 1024) : 0;
    }

    public static function rememberSiteUrl(Request $req): void
    {
        try {
            $url = $req->baseUrl();
            $key = $req->isHttps() ? 'site_url' : 'site_url_http';
            if (Settings::get($key, '') !== $url) {
                Settings::set($key, $url);
            }
        } catch (\Throwable) {
            // nicht wichtig genug, um die Seite scheitern zu lassen
        }
    }

    /** Webcron: GET /cron/<schlüssel> (oder /cron?key=<schlüssel>) */
    public function webcron(Request $req): Response
    {
        $key = (string) Config::get('cron_key', '');
        $given = trim((string) ($req->params['key'] ?? $req->input('key', '')));
        if ($key === '') {
            return Response::error('Webcron ist nicht eingerichtet: In config/config.php fehlt „cron_key“.', 403);
        }
        if ($given === '' || !hash_equals($key, $given)) {
            return Response::error('Webcron-Schlüssel fehlt oder stimmt nicht – bitte die Adresse aus Einstellungen → Benachrichtigungen kopieren.', 403);
        }
        self::rememberSiteUrl($req);
        @set_time_limit(120);
        ignore_user_abort(true);
        return Response::json(['ok' => true, 'result' => self::cronRun(40)]);
    }

    /**
     * Regelmäßige Kleinarbeit – vom Browser etwa jede Minute und vom Cron aufgerufen:
     * geplante Nachrichten senden, Zurückgestelltes aufwecken, Verlauf und Adressbuch nachtragen.
     */
    public static function tick(float $deadline): array
    {
        $out = ['sent' => [], 'woken' => 0];
        $steps = [
            'Geplante Nachrichten senden' => static function () use (&$out, $deadline) {
                $out['sent'] = Drafts::processDue($deadline);
            },
            'Serienmails' => static function () use ($deadline) {
                \App\Mail\Mailings::process($deadline);
            },
            'Gespeicherte Inhalte verschlüsseln' => static function () use ($deadline) {
                // Höchstens 20 s je Lauf – bei großen Postfächern bleibt so Zeit für den Rest
                \App\Support\VaultMigration::run(min($deadline, microtime(true) + 20));
            },
            'Automatische Antworten' => static function () use ($deadline) {
                AutoReply::run($deadline);
            },
            'Terminerinnerungen' => static function () use ($deadline) {
                Reminders::run($deadline);
            },
            'Push bei neuen Mails' => static function () {
                Push::notifyNewMail();
            },
            'Kalender-Abos' => static function () use ($deadline) {
                if (microtime(true) < $deadline - 5) {
                    Subscriptions::refreshDue($deadline - 2);
                }
            },
            'Postfach-Umzug' => static function () use ($deadline) {
                if (microtime(true) < $deadline - 5) {
                    MailboxMove::run($deadline - 2);
                }
            },
            'Weiterleitungen' => static function () use ($deadline) {
                if (microtime(true) < $deadline - 5) {
                    Rules::processForwards($deadline - 2);
                }
            },
            'Suchindex' => static function () use ($deadline) {
                if (microtime(true) < $deadline - 5) {
                    // Mit Verschlüsselung: Kopfzeilen nachtragen, alte Klartext-Einträge umwandeln
                    SearchIndex::convert(min($deadline - 2, microtime(true) + 15));
                }
                if (microtime(true) < $deadline - 5 && SearchIndex::enabled() && SearchIndex::available()) {
                    SearchIndex::backfill($deadline - 2);
                }
            },
            'Erinnerungen ohne Antwort' => static function () {
                Drafts::applyFollowups();
            },
            'Zurückgestellte Nachrichten' => static function () use (&$out) {
                $out['woken'] = Snooze::wake();
            },
            'Verlauf nachtragen' => static function () use ($deadline) {
                if (microtime(true) < $deadline) {
                    Threads::backfill(1000);
                }
            },
            'Einladungen einlesen' => static function () use ($deadline) {
                if (microtime(true) < $deadline) {
                    Calendar::scan($deadline);
                }
            },
            'Anhänge nachtragen' => static function () use ($deadline) {
                if (microtime(true) < $deadline - 3) {
                    Attachments::backfill($deadline - 2);
                }
            },
            'Systemzustand melden' => static function () use ($deadline) {
                if (microtime(true) < $deadline - 3) {
                    \App\Support\HealthAlerts::run();
                }
            },
            'Adressbuch füllen' => static function () use ($deadline) {
                if (microtime(true) < $deadline) {
                    Contacts::backfill();
                }
            },
        ];
        foreach ($steps as $label => $fn) {
            try {
                $fn();
            } catch (\Throwable $e) {
                Log::exception($e, $label);
            }
        }
        return $out;
    }

    public function tickApi(Request $req): Response
    {
        $res = self::tick(microtime(true) + 20);
        return Response::json([
            'sent' => array_map(static fn ($r) => ['id' => $r['id'], 'ok' => $r['ok'], 'error' => $r['error'] ?? null], $res['sent']),
            'woken' => $res['woken'],
            'reminders' => Reminders::takePending(),
            'counts' => self::countsData(),
        ]);
    }

    public static function cronRun(int $budgetSeconds): array
    {
        $deadline = microtime(true) + $budgetSeconds;
        self::tick(microtime(true) + max(5, intdiv($budgetSeconds, 3)));
        $sync = new Sync();
        $out = [];
        foreach (Accounts::all(true) as $a) {
            if (microtime(true) > $deadline) {
                break;
            }
            $out[] = $sync->syncAccount($a, $deadline);
        }
        // Gerade abgerufene Post gleich beantworten, nicht erst beim nächsten Lauf
        try {
            AutoReply::run(max($deadline, microtime(true) + 10));
        } catch (\Throwable $e) {
            Log::exception($e, 'Automatische Antworten');
        }
        try {
            Push::notifyNewMail();
        } catch (\Throwable $e) {
            Log::exception($e, 'Push bei neuen Mails');
        }
        // Morgen-Mail nach dem Abruf, damit die frische Post mit drin ist
        try {
            MorningMail::run();
        } catch (\Throwable $e) {
            Log::exception($e, 'Morgen-Mail');
        }
        try {
            Drafts::cleanup();
            SharedFiles::cleanup();
            if (random_int(1, 10) === 1) {
                SearchIndex::cleanup();
            }
            Settings::set('cron_last_run', gmdate('c'));
            if (random_int(1, 20) === 1) {
                Database::get()->delete('audit_log', 'created_at < :d', ['d' => gmdate('Y-m-d H:i:s', time() - 365 * 86400)]);
            }
        } catch (\Throwable $e) {
            Log::exception($e, 'Cron-Aufräumen');
        }
        return $out;
    }
}
