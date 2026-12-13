<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Settings;
use App\Database\Migrator;
use App\Support\Changelog;
use App\Support\Markdown;
use App\Update\AutoMigrator;
use App\Update\Progress;
use App\Update\UpdateException;
use App\Update\UpdaterFactory;
use App\Update\Version;

/** Admin-Oberfläche „Aktualisierung“ – Backend-Endpunkte. */
final class UpdateController
{
    /** Version, Kanal, Migrationen und Changelog-Historie. */
    public function info(Request $req): Response
    {
        $v = new Version();
        $migrations = [];
        try {
            $migrations = Migrator::default()->status();
        } catch (\Throwable $e) {
            $migrations = [['name' => 'Datenbank nicht erreichbar: ' . $e->getMessage(), 'applied' => false, 'applied_at' => null]];
        }
        $channel = UpdaterFactory::activeChannel();
        return Response::json([
            'release' => Version::release(),
            'sha' => $v->current(),
            'short' => $v->short(),
            'full' => $v->full(),
            'channel' => $channel,
            'channels' => array_keys(UpdaterFactory::channels()),
            'changelog_url' => UpdaterFactory::channels()[$channel] . '/changelog',
            'migrations' => $migrations,
            'changelog' => Changelog::fromFile(MMC_ROOT . '/CHANGELOG.md'),
            'progress' => (new Progress())->get(),
            'running' => (new Progress())->isRunning(),
            'privacy_url' => (string) Settings::get('privacy_url', ''),
        ]);
    }

    /** POST /admin/update/check → /check des Proxys */
    public function check(Request $req): Response
    {
        Session::release();
        try {
            $updater = UpdaterFactory::make();
            $data = $updater->check();
        } catch (UpdateException $e) {
            return Response::error($e->getMessage(), 502, ['retry_after' => $e->retryAfter()]);
        }
        $out = [
            'ok' => true,
            'channel' => $updater->channel(),
            'has_update' => (bool) ($data['has_update'] ?? false),
            'latest_sha' => $data['latest_sha'] ?? null,
            'latest_short' => isset($data['latest_sha']) ? substr((string) $data['latest_sha'], 0, 7) : null,
            'version' => $data['version'] ?? null,
            'released_at' => $data['released_at'] ?? null,
            'versions_behind' => isset($data['versions_behind']) ? (int) $data['versions_behind'] : null,
            'channel_switch' => $data['channel_switch'] ?? null,
            'remembered_sha' => (bool) ($data['remembered_sha'] ?? false),
            'changelog_url' => $updater->changelogUrl(),
        ];
        // Was ist neu? Nur wenn der Proxy Abschnitte liefert – sonst nichts erfinden.
        if (isset($data['changelog_preview']['entries']) && is_array($data['changelog_preview']['entries'])) {
            $out['changelog_preview'] = [
                'entries' => array_map(static fn ($e) => [
                    'version' => isset($e['version']) ? (string) $e['version'] : null,
                    'heading' => (string) ($e['heading'] ?? ''),
                    'html' => Markdown::toHtml((string) ($e['text'] ?? '')),
                ], array_filter($data['changelog_preview']['entries'], 'is_array')),
                'complete' => (bool) ($data['changelog_preview']['complete'] ?? true),
            ];
        }
        $out['current'] = (new Version())->full();
        return Response::json($out);
    }

    /** POST /admin/update/install – läuft serverseitig weiter, das Frontend pollt nur. */
    public function install(Request $req): Response
    {
        $progress = new Progress();
        if ($progress->isRunning()) {
            return Response::error('Es läuft bereits eine Aktualisierung.', 409);
        }
        $user = Auth::user();
        $username = (string) ($user['username'] ?? 'admin');
        Session::release();
        @set_time_limit(0);
        ignore_user_abort(true);
        $progress->set(0, 'starting', 'Aktualisierung wird gestartet …');

        try {
            $updater = UpdaterFactory::make();
        } catch (\Throwable $e) {
            $progress->fail($e->getMessage());
            return Response::error($e->getMessage(), 500);
        }

        // Wenn möglich, Antwort sofort senden und im Hintergrund weiterarbeiten
        if (function_exists('fastcgi_finish_request')) {
            Response::json(['ok' => true, 'started' => true])->send();
            fastcgi_finish_request();
            try {
                $updater->installUpdate($username);
            } catch (\Throwable) {
                // Fehler stehen in Fortschritt und Audit-Log
            }
            exit;
        }
        try {
            $res = $updater->installUpdate($username);
            return Response::json(['ok' => true, 'result' => $res]);
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 500);
        }
    }

    /** GET /admin/update/progress */
    public function progress(Request $req): Response
    {
        Session::release();
        $p = (new Progress())->get();
        $p['running'] = (new Progress())->isRunning();
        $p['version'] = (new Version())->full();
        return Response::json($p);
    }

    /** POST /admin/update/channel { channel } */
    public function channel(Request $req): Response
    {
        $channel = (string) $req->input('channel', '');
        try {
            UpdaterFactory::setChannel($channel);
        } catch (\InvalidArgumentException $e) {
            return Response::error($e->getMessage(), 422);
        }
        \App\Core\Audit::log('update.channel', ['channel' => $channel]);
        return Response::json(['ok' => true, 'channel' => $channel]);
    }

    /** POST /admin/update/migrations – manuell ausführen */
    public function migrations(Request $req): Response
    {
        $m = Migrator::default();
        $count = $m->run();
        AutoMigrator::rememberFingerprint();
        \App\Core\Audit::log('update.migrations', ['count' => $count]);
        return Response::json(['ok' => true, 'count' => $count, 'migrations' => $m->status()]);
    }
}
