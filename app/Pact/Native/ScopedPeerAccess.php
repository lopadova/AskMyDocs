<?php

declare(strict_types=1);

namespace App\Pact\Native;

use Closure;
use Illuminate\Http\Request;
use PactLaravel\Models\Connection;
use PactLaravel\Models\Task;
use PactLaravel\OAuth\PeerMiddleware;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final readonly class ScopedPeerAccess
{
    public function __construct(private PeerMiddleware $peer) {}

    public function handle(Request $request, Closure $next, string $audience): Response
    {
        return $this->peer->handle($request, static function (Request $request) use ($next, $audience): Response {
            if (config('pact.role') !== 'client') {
                return $next($request);
            }
            $connection = $request->attributes->get('pact.connection');
            abort_unless($connection instanceof Connection && app(SubjectResolver::class)->find((string) $connection->user_id) !== null, 403);

            $response = $next($request);
            $cursor = $request->header('AskMyDocs-Research-After');
            if ($audience !== 'a2a' || ! $response instanceof JsonResponse || $request->json('method') !== 'GetTask'
                || ($cursor !== null && ! preg_match('/\A\d{1,18}\z/', $cursor))) {
                return $response;
            }
            $payload = json_decode((string) $response->getContent());
            $id = $payload->result->id ?? null;
            if (! is_string($id)) {
                return $response;
            }
            $task = Task::query()->where('connection_id', $connection->id)->where('user_id', $connection->user_id)
                ->where('federation_id', $connection->federation_id)->find($id);
            $updates = $task === null ? null : app(ResearchUpdates::class)->read($task, $cursor === null ? null : (int) $cursor);
            if ($updates !== null) {
                $payload->result->metadata->{ResearchUpdates::URI} = $updates;
                $response->setData($payload);
                $response->headers->set('Cache-Control', 'private, no-store');
            }

            return $response;
        }, $audience);
    }
}
