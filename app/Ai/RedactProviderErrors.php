<?php

declare(strict_types=1);

namespace App\Ai;

use Closure;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class RedactProviderErrors
{
    public function middleware(): Closure
    {
        return static fn (callable $handler) => static function (RequestInterface $request, array $options) use ($handler) {
            $promise = $handler($request, $options);
            $host = $request->getUri()->getHost();
            $knownHost = collect(config('ai.providers', []))->contains(
                static fn ($provider) => parse_url($provider['url'] ?? '', PHP_URL_HOST) === $host,
            );
            if (! $knownHost) {
                return $promise;
            }

            return $promise->then(static function (ResponseInterface $response) use ($request): ResponseInterface {
                if ($response->getStatusCode() < 400) {
                    return $response;
                }

                $token = preg_replace('/^Bearer /i', '', $request->getHeaderLine('Authorization'));
                $keys = array_filter([$token, $request->getHeaderLine('x-api-key'), $request->getHeaderLine('x-goog-api-key')], 'strlen');
                if ($keys === []) {
                    return $response;
                }

                // Authentication failures sometimes contain a partial key.
                // Keep the HTTP status, retry metadata and sanitized diagnostics.
                $body = in_array($response->getStatusCode(), [401, 403], true)
                    ? '{"error":{"message":"Provider authentication failed."}}'
                    : (string) $response->getBody();

                foreach ($keys as $key) {
                    $body = str_replace([$key, rawurlencode($key)], '[redacted]', $body);
                }

                return $response->withoutHeader('Content-Length')
                    ->withoutHeader('Authorization')
                    ->withoutHeader('x-api-key')
                    ->withoutHeader('x-goog-api-key')
                    ->withBody(Utils::streamFor($body));
            });
        };
    }
}
