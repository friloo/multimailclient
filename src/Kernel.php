<?php
declare(strict_types=1);

namespace App;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Log;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\Session;
use App\Core\View;
use App\Http\AppController;
use App\Http\CalendarController;
use App\Http\AuthController;
use App\Http\BookingController;
use App\Http\ComposeController;
use App\Http\InstallController;
use App\Http\AiController;
use App\Http\MailController;
use App\Http\MailingController;
use App\Http\McpController;
use App\Http\SettingsController;
use App\Http\UpdateController;
use App\Update\AutoMigrator;
use App\Update\Maintenance;

final class Kernel
{
    public function handle(Request $req): Response
    {
        try {
            // 1) Wartungsmodus (selbstheilend) – vor jedem Datenbankzugriff
            $maintenance = new Maintenance();
            if ($maintenance->isActive() && !self::maintenanceExempt($req->path)) {
                return self::maintenanceResponse($req, $maintenance);
            }

            // 2) Noch nicht installiert → Installer
            if (!Config::isInstalled()) {
                if ($req->path === '/health') {
                    return Response::json(['status' => 'ok', 'installed' => false]);
                }
                return (new InstallController())->handle($req);
            }

            // 3) Nach einem Update: ausstehende Migrationen beim ersten Aufruf – nicht während der Wartung,
            //    dann migriert der Updater selbst (sonst laufen zwei Migrationen gleichzeitig)
            if (!$maintenance->isActive()) {
                AutoMigrator::run();
            }

            // 4) Routing
            [$route, $pathExists] = $this->router()->match($req);
            if ($route === null) {
                if ($pathExists) {
                    return Response::error('Methode nicht erlaubt.', 405);
                }
                return $req->wantsJson() ? Response::error('Nicht gefunden.', 404) : Response::html(View::render('error', ['title' => 'Nicht gefunden', 'message' => 'Diese Seite gibt es nicht.', 'base' => $req->basePath]), 404);
            }
            $opt = $route['options'];
            if (empty($opt['stateless'])) {
                Session::start($req);
            }
            if (!empty($opt['session_admin'])) {
                // Fortschrittsabfrage: nur Sitzungsdaten, kein DB-Zugriff (DB könnte gerade migriert werden)
                if (!Session::get('user_id') || !Session::get('is_admin')) {
                    return Response::error('Bitte anmelden.', 401);
                }
            } elseif ($opt['auth'] && Auth::user() === null) {
                if ($req->wantsJson()) {
                    return Response::error('Sitzung abgelaufen – bitte erneut anmelden.', 401, ['login' => true]);
                }
                if ($req->method === 'GET' && ($req->path === '/' || $req->path === '')) {
                    // Startseite: Anmeldung direkt zeigen statt umzuleiten. Web-Apps vom Home-Bildschirm (iOS) zeigen
                    // sonst eine leere Seite, wenn ein Service Worker die Umleitung beim Seitenaufruf durchreicht.
                    return (new AuthController())->form($req)->header('X-MMC-Login', '1')->header('Cache-Control', 'no-store');
                }
                return Response::redirect($req->url('/login'));
            }
            if ($opt['admin'] && !Auth::isAdmin()) {
                return Response::error('Nur für Administratoren.', 403);
            }
            $needsCsrf = $opt['csrf'] ?? !in_array($req->method, ['GET', 'HEAD', 'OPTIONS'], true);
            if ($needsCsrf && !Session::verifyCsrf($req->header('x-csrf-token') ?? (string) $req->input('_csrf', ''))) {
                return $req->wantsJson() ? Response::error('Sicherheitstoken ungültig – bitte Seite neu laden.', 419) : Response::redirect($req->url('/login'));
            }
            return ($route['handler'])($req);
        } catch (\InvalidArgumentException $e) {
            return $req->wantsJson() ? Response::error($e->getMessage(), 422) : Response::html(View::render('error', ['title' => 'Fehler', 'message' => $e->getMessage(), 'base' => $req->basePath]), 422);
        } catch (\Throwable $e) {
            Log::exception($e, 'Unbehandelter Fehler bei ' . $req->method . ' ' . $req->path);
            $msg = $e instanceof \PDOException ? 'Datenbankfehler – Details im Protokoll (storage/logs).' : $e->getMessage();
            if ($req->wantsJson()) {
                return Response::error($msg, 500);
            }
            try {
                return Response::html(View::render('error', ['title' => 'Fehler', 'message' => $msg, 'base' => $req->basePath]), 500);
            } catch (\Throwable) {
                return Response::text('Interner Fehler: ' . $msg, 500);
            }
        }
    }

    /** Update-Endpunkte, Anmeldeseite und Health-Check bleiben im Wartungsmodus erreichbar. */
    public static function maintenanceExempt(string $path): bool
    {
        return str_starts_with($path, '/admin/update/') || $path === '/login' || $path === '/health' || str_starts_with($path, '/assets/');
    }

    private static function maintenanceResponse(Request $req, Maintenance $m): Response
    {
        $retry = $m->retryAfter();
        if ($req->wantsJson()) {
            $r = Response::error('Die Anwendung wird gerade aktualisiert. Bitte in Kürze erneut versuchen.', 503, ['maintenance' => true]);
        } else {
            $r = Response::html(View::render('maintenance', ['base' => $req->basePath, 'retry' => $retry], null), 503);
        }
        return $r->header('Retry-After', (string) $retry);
    }

    private function router(): Router
    {
        $r = new Router();
        $app = new AppController();
        $auth = new AuthController();
        $mail = new MailController();
        $compose = new ComposeController();
        $settings = new SettingsController();
        $update = new UpdateController();
        $mcp = new McpController();
        $cal = new CalendarController();

        $public = ['auth' => false];
        $stateless = ['auth' => false, 'csrf' => false, 'stateless' => true];

        $r->get('/health', static fn () => Response::json(['status' => 'ok', 'installed' => true]), $stateless);
        $r->get('/login', [$auth, 'form'], $public);
        $r->post('/login', [$auth, 'login'], $public);
        $r->post('/login/totp', [$auth, 'totp'], $public);
        $r->post('/login/passkey/options', [$auth, 'passkeyOptions'], $public);
        $r->post('/login/passkey', [$auth, 'passkeyLogin'], $public);
        $r->post('/logout', [$auth, 'logout']);

        $r->get('/', [$app, 'shell']);
        $r->get('/manifest.webmanifest', [$app, 'manifest'], $stateless);
        $r->get('/sw.js', [$app, 'serviceWorker'], $stateless);
        $r->get('/api/bootstrap', [$app, 'bootstrap']);
        $r->get('/api/counts', [$app, 'counts']);
        $r->get('/api/palette', [$app, 'palette']);
        $mailing = new MailingController();
        $r->get('/api/mailings', [$mailing, 'index']);
        $r->post('/api/mailings/preview', [$mailing, 'preview']);
        $r->post('/api/mailings', [$mailing, 'start']);
        $r->get('/api/mailings/{id:\d+}', [$mailing, 'show']);
        $r->post('/api/mailings/{id:\d+}/tick', [$mailing, 'tick']);
        $r->post('/api/mailings/{id:\d+}/{action:pause|resume|cancel}', [$mailing, 'status']);
        $r->get('/api/stamp', [$app, 'stamp']);
        $r->post('/api/sync', [$mail, 'sync']);

        $r->get('/api/messages', [$mail, 'list']);
        $r->get('/api/messages/newest', [$mail, 'newest']);
        $r->get('/api/messages/{id:\d+}', [$mail, 'show']);
        $r->post('/api/messages/action', [$mail, 'action']);
        $r->post('/api/messages/undo', [$mail, 'undo']);
        $r->post('/api/messages/{id:\d+}/unsubscribe', [$mail, 'unsubscribe']);
        $r->post('/api/senders/allow-images', [$mail, 'allowImages']);
        $r->post('/api/senders/block', [$mail, 'blockSender']);
        $r->get('/api/attachments', [$mail, 'attachments']);
        $r->get('/api/cleanup', [$mail, 'cleanup']);
        $r->get('/api/cleanup/old', [$mail, 'cleanupOld']);
        $r->get('/api/tags', [$mail, 'tags']);
        $r->post('/api/tags', [$mail, 'saveTag']);
        $r->post('/api/tags/{id:\d+}', [$mail, 'saveTag']);
        $r->post('/api/tags/{id:\d+}/delete', [$mail, 'deleteTag']);
        $r->get('/api/searches', [$mail, 'searches']);
        $r->post('/api/searches', [$mail, 'saveSearch']);
        $r->post('/api/searches/{id:\d+}', [$mail, 'saveSearch']);
        $r->post('/api/searches/{id:\d+}/delete', [$mail, 'deleteSearch']);
        $r->get('/api/addresses', [$mail, 'addresses']);
        $r->post('/api/folders', [$mail, 'createFolder']);
        $r->post('/api/folders/{id:\d+}/delete', [$mail, 'deleteFolder']);
        $r->post('/api/folders/{id:\d+}/settings', [$mail, 'folderSettings']);
        $r->get('/api/unsubscribes', [$mail, 'unsubscribes']);
        $r->get('/message/{id:\d+}/html', [$mail, 'html']);
        $r->get('/favicon/{domain:[A-Za-z0-9.-]+}', [$mail, 'favicon']);
        $r->get('/message/{id:\d+}/part/{part:[0-9.]+}', [$mail, 'part']);
        $r->get('/message/{id:\d+}/source', [$mail, 'source']);
        $r->get('/message/{id:\d+}/print', [$mail, 'printView']);

        $r->get('/api/drafts', [$compose, 'list']);
        $r->post('/api/drafts', [$compose, 'create']);
        $r->get('/api/drafts/{id:\d+}', [$compose, 'show']);
        $r->post('/api/drafts/{id:\d+}', [$compose, 'update']);
        $r->post('/api/drafts/{id:\d+}/delete', [$compose, 'delete']);
        $r->post('/api/drafts/{id:\d+}/attachments', [$compose, 'upload']);
        $r->post('/api/drafts/{id:\d+}/attachments/{att:\d+}/delete', [$compose, 'removeAttachment']);
        $r->post('/api/drafts/{id:\d+}/attachments/{att:\d+}/link', [$compose, 'attachmentLink']);
        $shared = new \App\Http\SharedFilesController();
        $r->get('/api/shared-files', [$shared, 'index']);
        $r->post('/api/shared-files/{id:\d+}/delete', [$shared, 'revoke']);
        $r->get('/api/drafts/{id:\d+}/attachments/{att:\d+}', [$compose, 'downloadAttachment']);
        $r->get('/api/drafts/{id:\d+}/quote', [$compose, 'quote']);
        $r->get('/draft/{id:\d+}/quote', [$compose, 'quoteDocument']);
        $r->post('/api/drafts/{id:\d+}/send', [$compose, 'send']);
        $r->post('/api/drafts/{id:\d+}/reject', [$compose, 'reject']);
        $r->post('/api/drafts/{id:\d+}/schedule', [$compose, 'schedule']);
        $r->post('/api/drafts/{id:\d+}/unschedule', [$compose, 'unschedule']);
        $r->post('/api/tick', [$app, 'tickApi']);

        $r->get('/api/calendar', [$cal, 'range']);
        $r->post('/api/calendar/accounts', [$cal, 'accounts']);
        $r->post('/api/calendar/events', [$cal, 'save']);
        $r->get('/api/calendar/events/{id:\d+}', [$cal, 'show']);
        $r->post('/api/calendar/events/{id:\d+}', [$cal, 'save']);
        $r->post('/api/calendar/events/{id:\d+}/rsvp', [$cal, 'rsvp']);
        $r->post('/api/calendar/events/{id:\d+}/hide', [$cal, 'hide']);
        $r->post('/api/calendar/events/{id:\d+}/delete', [$cal, 'delete']);
        $r->get('/calendar/events/{id:\d+}/ics', [$cal, 'ics']);
        $r->post('/api/calendar/events/{id:\d+}/move', [$cal, 'move']);
        $r->post('/api/calendar/events/{id:\d+}/reminder', [$cal, 'reminder']);
        $r->get('/api/calendar/free', [$cal, 'free']);
        $booking = new BookingController();
        $r->get('/book/m/{guest}/termin.ics', [$booking, 'guestIcs'], $stateless);
        $r->get('/book/m/{guest}', [$booking, 'manage'], $stateless);
        $r->post('/book/m/{guest}', [$booking, 'manageSubmit'], $stateless);
        $r->get('/book/{token}', [$booking, 'show'], $stateless);
        $r->post('/book/{token}', [$booking, 'submit'], $stateless);
        $r->get('/api/booking', [$booking, 'index']);
        $r->post('/api/booking/pages', [$booking, 'savePage']);
        $r->post('/api/booking/pages/{id:\d+}', [$booking, 'savePage']);
        $r->post('/api/booking/pages/{id:\d+}/renew', [$booking, 'renew']);
        $r->post('/api/booking/pages/{id:\d+}/delete', [$booking, 'deletePage']);
        $r->post('/api/booking/{id:\d+}/confirm', [$booking, 'confirm']);
        $r->post('/api/booking/{id:\d+}/decline', [$booking, 'decline']);
        $pgp = new \App\Http\PgpController();
        $r->get('/api/pgp', [$pgp, 'index']);
        $r->post('/api/pgp/check', [$pgp, 'check']);
        $r->post('/api/pgp/import', [$pgp, 'import']);
        $r->post('/api/pgp/lookup', [$pgp, 'lookup']);
        $r->post('/api/pgp/{id:\d+}/delete', [$pgp, 'forget']);
        $smime = new \App\Http\SmimeController();
        $r->get('/api/smime', [$smime, 'index']);
        $r->post('/api/smime/check', [$smime, 'check']);
        $r->post('/api/smime/certs/import', [$smime, 'importCert']);
        $r->post('/api/smime/certs/{id:\d+}/delete', [$smime, 'forgetCert']);
        $r->post('/api/smime/candidates/{id:\d+}/confirm', [$smime, 'confirmCandidate']);
        $r->post('/api/smime/candidates/{id:\d+}/delete', [$smime, 'discardCandidate']);
        $r->post('/api/smime/{id:\d+}/import', [$smime, 'import']);
        $r->post('/api/smime/{id:\d+}/delete', [$smime, 'remove']);
        $r->post('/api/smime/{id:\d+}/default', [$smime, 'signDefault']);
        $r->get('/api/calendar/settings', [$cal, 'settings']);
        $r->post('/api/calendar/settings', [$cal, 'settings']);
        $r->post('/api/calendar/subscriptions', [$cal, 'saveSubscription']);
        $r->post('/api/calendar/subscriptions/{id:\d+}', [$cal, 'saveSubscription']);
        $r->post('/api/calendar/subscriptions/{id:\d+}/refresh', [$cal, 'refreshSubscription']);
        $r->post('/api/calendar/subscriptions/{id:\d+}/delete', [$cal, 'deleteSubscription']);
        $push = new \App\Http\PushController();
        $r->get('/api/push', [$push, 'show']);
        $r->post('/api/push/subscribe', [$push, 'subscribe']);
        $r->post('/api/push/unsubscribe', [$push, 'unsubscribe']);
        $r->post('/api/push/devices/{id:\d+}/delete', [$push, 'removeDevice']);
        $r->post('/api/push/settings', [$push, 'settings']);
        $r->post('/api/push/test', [$push, 'test']);

        $r->get('/api/accounts', [$settings, 'accounts']);
        $r->post('/api/accounts', [$settings, 'createAccount']);
        $r->post('/api/accounts/test', [$settings, 'testAccount']);
        $r->post('/api/accounts/discover', [$settings, 'discoverAccount']);
        $r->post('/api/accounts/{id:\d+}', [$settings, 'updateAccount']);
        $r->post('/api/accounts/{id:\d+}/delete', [$settings, 'deleteAccount']);
        $r->post('/api/accounts/order', [$settings, 'orderAccounts']);
        $r->get('/api/accounts/{id:\d+}/signatures', [$settings, 'signatures']);
        $r->get('/api/accounts/{id:\d+}/auto-reply', [$settings, 'autoReply']);
        $r->post('/api/accounts/{id:\d+}/auto-reply', [$settings, 'saveAutoReply']);
        $r->get('/api/accounts/{id:\d+}/vacation', [$settings, 'vacation']);
        $r->post('/api/accounts/{id:\d+}/vacation', [$settings, 'saveVacation']);
        $cards = new \App\Http\ContactsController();
        $r->get('/api/cards', [$cards, 'index']);
        $r->post('/api/cards', [$cards, 'save']);
        $r->post('/api/cards/import', [$cards, 'import']);
        $r->post('/api/cards/from-address', [$cards, 'fromAddress']);
        $r->get('/api/cards/{id:\d+}', [$cards, 'show']);
        $r->post('/api/cards/{id:\d+}', [$cards, 'save']);
        $r->post('/api/cards/{id:\d+}/delete', [$cards, 'delete']);
        $r->get('/api/cards/{id:\d+}/photo', [$cards, 'photo']);
        $r->get('/contacts/cards.vcf', [$cards, 'export']);
        $r->get('/api/contacts', [$settings, 'contacts']);
        $r->post('/api/contacts', [$settings, 'saveContact']);
        $r->post('/api/contacts/{id:\d+}', [$settings, 'saveContact']);
        $r->post('/api/contacts/{id:\d+}/hide', [$settings, 'hideContact']);
        $r->post('/api/contacts/import', [$settings, 'importContacts']);
        $r->get('/contacts/export.vcf', [$settings, 'exportContacts']);
        $r->get('/api/search-index', [$settings, 'searchIndex']);
        $r->post('/api/search-index/rebuild', [$settings, 'rebuildSearchIndex']);
        $r->get('/api/mailbox-moves', [$settings, 'moves']);
        $r->post('/api/mailbox-moves', [$settings, 'startMove']);
        $r->post('/api/mailbox-moves/{id:\d+}/{action:cancel|resume|remove}', [$settings, 'moveAction']);
        $r->get('/api/snippets', [$settings, 'snippets']);
        $r->post('/api/snippets', [$settings, 'saveSnippet']);
        $r->post('/api/snippets/{id:\d+}', [$settings, 'saveSnippet']);
        $r->post('/api/snippets/{id:\d+}/delete', [$settings, 'deleteSnippet']);
        $r->get('/api/backup', [$settings, 'backup']);
        $r->post('/api/backup', [$settings, 'restoreBackup']);
        $r->post('/api/backup/export', [$settings, 'backupWithKeys']);
        $r->get('/api/keys', [$settings, 'keys']);
        $r->post('/api/keys/export', [$settings, 'keysExport']);
        $r->post('/api/keys/import', [$settings, 'keysImport']);
        $r->get('/api/settings', [$settings, 'settings']);
        $r->post('/api/settings', [$settings, 'saveSettings']);
        $r->get('/api/tokens', [$settings, 'tokens']);
        $r->post('/api/tokens', [$settings, 'createToken']);
        $r->post('/api/tokens/{id:\d+}/revoke', [$settings, 'revokeToken']);
        $r->get('/api/rules', [$settings, 'rules']);
        $r->post('/api/rules', [$settings, 'saveRule']);
        $r->post('/api/rules/order', [$settings, 'orderRules']);
        $r->post('/api/rules/apply', [$settings, 'applyRules']);
        $r->post('/api/rules/preview', [$settings, 'previewRule']);
        $r->post('/api/rules/{id:\d+}', [$settings, 'saveRule']);
        $r->post('/api/rules/{id:\d+}/delete', [$settings, 'deleteRule']);
        $r->post('/api/rules/{id:\d+}/approve-forward', [$settings, 'approveForward']);
        $ai = new AiController();
        $r->get('/api/ai/presets', [$ai, 'presets']);
        $r->post('/api/ai/rewrite', [$ai, 'rewrite']);
        $r->post('/api/ai/summarize', [$ai, 'summarize']);
        $r->post('/api/ai/suggest', [$ai, 'suggest']);
        $r->post('/api/ai/followup', [$ai, 'followup']);
        $r->post('/api/ai/translate', [$ai, 'translate']);
        $r->post('/api/ai/event', [$ai, 'event']);
        $r->post('/api/ai/folder', [$ai, 'folder']);
        $r->post('/api/ai/briefing', [$ai, 'briefing']);
        $r->post('/api/ai/test', [$ai, 'test']);
        $r->post('/api/ai/models', [$ai, 'models']);
        $r->post('/api/security/password', [$settings, 'changePassword']);
        $r->post('/api/security/totp/setup', [$settings, 'totpSetup']);
        $r->post('/api/security/totp/enable', [$settings, 'totpEnable']);
        $r->post('/api/security/totp/disable', [$settings, 'totpDisable']);
        $r->get('/api/security/passkeys', [$settings, 'passkeys']);
        $r->get('/api/security/sessions', [$settings, 'sessions']);
        $r->post('/api/security/sessions/others/revoke', [$settings, 'sessionRevokeOthers']);
        $r->post('/api/security/sessions/{id:\d+}/revoke', [$settings, 'sessionRevoke']);
        $r->get('/api/spam', [$settings, 'spamStats']);
        $r->get('/api/morning-mail', [$settings, 'morningMail']);
        $r->post('/api/morning-mail', [$settings, 'saveMorningMail']);
        $r->post('/api/morning-mail/test', [$settings, 'testMorningMail']);
        $r->post('/api/spam/reset', [$settings, 'spamReset']);
        $r->post('/api/security/passkeys/options', [$settings, 'passkeyOptions']);
        $r->post('/api/security/passkeys', [$settings, 'passkeyAdd']);
        $r->post('/api/security/passkeys/{id}/rename', [$settings, 'passkeyRename']);
        $r->post('/api/security/passkeys/{id}/delete', [$settings, 'passkeyDelete']);
        $r->get('/api/audit', [$settings, 'audit'], ['admin' => true]);
        $r->get('/api/health', [$settings, 'health'], ['admin' => true]);

        // Self-Updater (nur Administratoren, CSRF-geschützt)
        $admin = ['admin' => true];
        $r->get('/admin/update/info', [$update, 'info'], $admin);
        $r->post('/admin/update/check', [$update, 'check'], $admin);
        $r->post('/admin/update/install', [$update, 'install'], $admin);
        $r->get('/admin/update/progress', [$update, 'progress'], ['admin' => false, 'session_admin' => true]);
        $r->post('/admin/update/channel', [$update, 'channel'], $admin);
        $r->post('/admin/update/migrations', [$update, 'migrations'], $admin);

        // MCP-Schnittstelle (Token statt Sitzung)
        $r->add(['POST', 'GET', 'DELETE'], '/mcp', [$mcp, 'handle'], $stateless);
        $r->add(['POST', 'GET', 'DELETE'], '/mcp/t/{token}', [$mcp, 'handle'], $stateless);

        // Abgleich mit Telefonen (CalDAV/CardDAV) – eigene Anmeldung mit Gerätepasswort
        $dav = new \App\Http\DavController();
        $davMethods = ['OPTIONS', 'PROPFIND', 'PROPPATCH', 'REPORT', 'GET', 'PUT', 'DELETE', 'MOVE', 'MKCOL', 'MKCALENDAR', 'COPY', 'LOCK', 'UNLOCK'];
        $r->add($davMethods, '/dav', [$dav, 'handle'], $stateless);
        $r->add($davMethods, '/dav/{rest:.+}', [$dav, 'handle'], $stateless);
        $r->add(['PROPFIND', 'OPTIONS'], '/', [$dav, 'handle'], $stateless);
        $r->add(['GET', 'PROPFIND', 'OPTIONS'], '/.well-known/{kind:caldav|carddav}', [$dav, 'wellKnown'], $stateless);
        $r->get('/api/dav/devices', [$dav, 'devices']);
        $r->post('/api/dav/devices', [$dav, 'createDevice']);
        $r->post('/api/dav/devices/{id:\d+}/revoke', [$dav, 'revokeDevice']);
        $r->get('/settings/dav.mobileconfig', [$dav, 'mobileconfig']);

        // Webcron
        $r->get('/d/{token}', [new \App\Http\SharedFilesController(), 'download'], $stateless);
        $r->post('/push/action', [new \App\Http\PushController(), 'action'], $stateless);
        $r->get('/cron', [$app, 'webcron'], $stateless);
        $r->get('/cron/{key}', [$app, 'webcron'], $stateless);
        return $r;
    }

    /** Cron: alle Konten abgleichen (CLI). */
    public function runCron($out): int
    {
        if (!Config::isInstalled()) {
            fwrite($out, "Nicht installiert.\n");
            return 1;
        }
        if ((new Maintenance())->isActive()) {
            fwrite($out, "Wartungsmodus aktiv – übersprungen.\n");
            return 0;
        }
        AutoMigrator::run();
        $result = AppController::cronRun(50);
        foreach ($result as $r) {
            fwrite($out, sprintf("Konto %d: %d neu, %s%s\n", $r['account'], $r['new'], $r['complete'] ? 'vollständig' : 'teilweise', $r['error'] ? ' – Fehler: ' . $r['error'] : ''));
        }
        return 0;
    }
}
