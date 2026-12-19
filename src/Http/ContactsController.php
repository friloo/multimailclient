<?php
declare(strict_types=1);

namespace App\Http;

use App\Contacts\AddressBook;
use App\Core\Request;
use App\Core\Response;

/** Kontakte (Adressbuch mit allen Feldern). */
final class ContactsController
{
    public function index(Request $req): Response
    {
        $limit = max(1, min(1000, (int) ($req->query['limit'] ?? 500)));
        return Response::json(AddressBook::list((string) ($req->query['q'] ?? ''), $limit, max(0, (int) ($req->query['offset'] ?? 0))));
    }

    public function show(Request $req): Response
    {
        return Response::json(['card' => AddressBook::toPublic(AddressBook::findOrFail((int) $req->param('id')))]);
    }

    public function save(Request $req): Response
    {
        $in = $req->all();
        $photo = self::photoInput($in);
        $id = $req->param('id');
        $row = $id === null
            ? AddressBook::create($in, $photo)
            : AddressBook::update((int) $id, $in, $photo, isset($in['etag']) ? (string) $in['etag'] : null);
        return Response::json(['card' => AddressBook::toPublic($row)]);
    }

    public function delete(Request $req): Response
    {
        AddressBook::delete((int) $req->param('id'));
        return Response::json(['ok' => true]);
    }

    public function photo(Request $req): Response
    {
        $p = AddressBook::photo((int) $req->param('id'));
        if ($p === null || !in_array($p[0], ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
            return Response::error('Kein Foto.', 404);
        }
        return (new Response($p[1], 200, ['Content-Type' => $p[0], 'Cache-Control' => 'private, max-age=86400']))
            ->header('Content-Security-Policy', "default-src 'none'");
    }

    public function fromAddress(Request $req): Response
    {
        $row = AddressBook::fromAddress((string) $req->input('email', ''), (string) $req->input('name', ''));
        return Response::json(['card' => AddressBook::toPublic($row)]);
    }

    public function import(Request $req): Response
    {
        return Response::json(AddressBook::import((string) $req->input('vcf', '')));
    }

    public function export(Request $req): Response
    {
        return new Response(AddressBook::export(), 200, [
            'Content-Type' => 'text/vcard; charset=utf-8',
            'Content-Disposition' => Response::disposition('attachment', 'kontakte-' . date('Y-m-d') . '.vcf'),
            'Cache-Control' => 'no-store',
        ]);
    }

    /** Foto aus der Eingabe: fehlt → unverändert, "" → entfernen, data:-URL → neues Bild. */
    private static function photoInput(array $in): ?array
    {
        if (!array_key_exists('photo', $in) || $in['photo'] === null) {
            return null;
        }
        $v = (string) $in['photo'];
        if ($v === '') {
            return [];
        }
        if (!preg_match('#^data:(image/(?:jpeg|png|webp));base64,([A-Za-z0-9+/=]+)$#', $v, $m)) {
            throw new \InvalidArgumentException('Das Foto muss ein JPEG-, PNG- oder WebP-Bild sein.');
        }
        $bytes = base64_decode($m[2], true);
        if ($bytes === false || strlen($bytes) > AddressBook::MAX_PHOTO_BYTES) {
            throw new \InvalidArgumentException('Das Foto ist zu groß (höchstens 1 MB).');
        }
        return [$m[1], $bytes];
    }
}
