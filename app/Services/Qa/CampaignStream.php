<?php

declare(strict_types=1);

namespace App\Services\Qa;

use GuzzleHttp\Psr7\FnStream;
use Psr\Http\Message\StreamInterface;

/** Observe the SDK's SSE reads without buffering the answer or consuming it ahead of the SDK. */
final class CampaignStream
{
    private string $line = '';
    private array $billing = [];
    private bool $finished = false;

    public function __construct(private readonly \Closure $settle) {}

    public function observe(StreamInterface $body): StreamInterface
    {
        return FnStream::decorate($body, [
            'read' => fn (int $length) => $this->inspect($body->read($length)),
            'getContents' => fn () => $this->inspect($body->getContents()),
        ]);
    }

    private function inspect(string $bytes): string
    {
        if ($this->finished || $bytes === '') return $bytes;
        $this->line .= $bytes;
        while (($end = strpos($this->line, "\n")) !== false) {
            $line = trim(substr($this->line, 0, $end));
            $this->line = substr($this->line, $end + 1);
            if (strlen($line) > 262144) return $this->fail($bytes);
            if (! str_starts_with($line, 'data:')) continue;
            $value = trim(substr($line, 5));
            if ($value === '[DONE]') {
                $this->finished = true;
                ($this->settle)($this->billing);
                break;
            }
            $data = json_decode($value, true);
            if (! is_array($data) || isset($data['error'])) return $this->fail($bytes);
            foreach (['id', 'model'] as $key) {
                if (! isset($data[$key])) continue;
                if (! is_string($data[$key]) || strlen($data[$key]) > 160
                    || (isset($this->billing[$key]) && $this->billing[$key] !== $data[$key])) return $this->fail($bytes);
                $this->billing[$key] = $data[$key];
            }
            if (isset($data['usage']['cost'])) {
                $cost = $data['usage']['cost'];
                if (! is_numeric($cost) || isset($this->billing['usage'])) return $this->fail($bytes);
                $this->billing['usage'] = ['cost' => $cost];
            }
        }
        // Interrupted reads stay pending, so interruptScope retains the full reservation.
        return strlen($this->line) > 262144 ? $this->fail($bytes) : $bytes;
    }

    private function fail(string $bytes): string
    {
        $this->finished = true;
        ($this->settle)(['error' => true]);
        return $bytes;
    }
}
