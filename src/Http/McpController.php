<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Request;
use App\Core\Response;
use App\Mcp\McpServer;
use App\Mcp\Tokens;

/** HTTP-Endpunkt der MCP-Schnittstelle (Streamable HTTP, nur JSON-Antworten). */
final class McpController
{
    public function handle(Request $req): Response
    {
        // Schutz vor DNS-Rebinding: Browser-Origin muss zur eigenen Domain passen
        $origin = $req->header('origin');
        if ($origin !== null && $origin !== '' && parse_url($origin, PHP_URL_HOST) !== parse_url('//' . $req->host(), PHP_URL_HOST)) {
            return Response::error('Origin nicht erlaubt.', 403);
        }

        $tokenStr = $req->param('token');
        if ($tokenStr === null) {
            $auth = (string) $req->header('authorization', '');
            if (preg_match('/^Bearer\s+(\S+)$/i', $auth, $m)) {
                $tokenStr = $m[1];
            }
        }
        $token = $tokenStr !== null ? Tokens::verify($tokenStr) : null;
        if ($token === null) {
            return Response::json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32001, 'message' => 'Ungültiges oder fehlendes Token.']], 401)
                ->header('WWW-Authenticate', 'Bearer realm="multimailclient"');
        }

        if ($req->method === 'GET') {
            // Kein SSE-Stream: Server sendet keine eigenständigen Nachrichten
            return (new Response('', 405))->header('Allow', 'POST');
        }
        if ($req->method === 'DELETE') {
            return new Response('', 204);
        }

        $msg = json_decode($req->rawBody(), true);
        if ($msg === null && json_last_error() !== JSON_ERROR_NONE) {
            return Response::json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']], 400);
        }
        @set_time_limit(120);
        $server = new McpServer($token);
        $res = $server->handle($msg);
        if ($res === null) {
            return new Response('', 202);
        }
        return Response::json($res);
    }
}
