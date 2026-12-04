<?php

declare(strict_types=1);

namespace App\Services\RuntimeSettings;

use App\Support\AppSettings\GlobalSettingRegistry;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class ManageGlobalSettings
{
    public function __construct(private readonly GlobalSettingsResolver $resolver) {}

    public function all(): array
    {
        $fields = [];
        foreach (GlobalSettingRegistry::all() as $key => $descriptor) {
            [$file, $path] = explode('.', $key, 2);
            $fallback = config($key);
            $secret = $descriptor['type'] === 'secret';
            $source = ($fallback === null || ($secret && $fallback === ''))
                ? 'absent'
                : (config("{$file}.runtime_origins", [])[$path] ?? 'unknown');
            $revision = $this->resolver->revision($key);
            $fields[$key] = [
                ...$descriptor,
                'revision' => $revision,
                'source' => $revision === null ? $source : 'db',
                'fallback_source' => $source,
                'can_import' => $source === 'env' && $this->isValid($fallback, $descriptor),
            ];
            if (! $secret) {
                $fields[$key]['value'] = $this->normalize($this->resolver->value($key), $descriptor);
                $fields[$key]['fallback'] = $this->normalize($fallback, $descriptor);
            }
        }

        return ['available' => Schema::hasTable(GlobalSettingsResolver::TABLE), 'fields' => $fields];
    }

    public function change(string $key, string $action, ?string $revision, int $actor, #[\SensitiveParameter] mixed $value, bool $confirmOverwrite = false): string
    {
        $descriptor = GlobalSettingRegistry::all()[$key] ?? null;
        if ($descriptor === null || ! in_array($action, ['set', 'import', 'clear'], true)) {
            return 'invalid';
        }
        if (! Schema::hasTable(GlobalSettingsResolver::TABLE)) {
            return 'unavailable';
        }
        if ($action === 'import') {
            [$file, $path] = explode('.', $key, 2);
            if ((config("{$file}.runtime_origins", [])[$path] ?? null) !== 'env') {
                return 'no_environment_value';
            }
            $value = config($key);
        }
        if ($action !== 'clear' && ! $this->isValid($value, $descriptor)) {
            return $action === 'import' ? 'no_environment_value' : 'invalid';
        }

        $secret = $descriptor['type'] === 'secret';
        $normalized = $action === 'clear' ? null : $this->normalize($value, $descriptor);
        // Keep plaintext outside query bindings and the transaction callback.
        $stored = $action === 'clear' ? null : ($secret
            ? Crypt::encryptString($normalized)
            : json_encode($normalized, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        $result = DB::transaction(function () use ($key, $revision, $action, $actor, $secret, $stored, $confirmOverwrite): string {
            $row = DB::table(GlobalSettingsResolver::TABLE)->where('setting_key', $key);
            $current = $row->lockForUpdate()->first();

            if ($current === null && $action === 'clear') {
                return 'ok';
            }
            if ($current !== null && $stored !== null && $this->sameValue($current->stored_value, $stored, $secret)) {
                return 'ok';
            }
            if ($current?->revision !== $revision || ($current !== null && $action === 'import' && ! $confirmOverwrite)) {
                return 'conflict';
            }

            $change = ['stored_value' => $stored, 'revision' => (string) Str::uuid()];
            $written = match (true) {
                $action === 'clear' => $row->where('revision', $revision)->delete(),
                $current !== null => $row->where('revision', $revision)->update($change),
                default => DB::table(GlobalSettingsResolver::TABLE)->insertOrIgnore(['setting_key' => $key, ...$change]),
            };
            if ($written !== 1) {
                return 'conflict';
            }

            DB::table('global_runtime_setting_audit')->insert([
                'actor_id' => $actor, 'setting_key' => $key, 'action' => $action, 'created_at' => now(),
            ]);

            return 'ok';
        }, attempts: 3);
        $this->resolver->forget();

        return $result;
    }

    private function sameValue(string $first, string $second, bool $secret): bool
    {
        return $secret
            ? hash_equals(Crypt::decryptString($first), Crypt::decryptString($second))
            : $first === $second;
    }

    private function isValid(#[\SensitiveParameter] mixed $value, array $descriptor): bool
    {
        return match ($descriptor['type']) {
            'enum' => in_array($value, $descriptor['options'], true),
            'bool' => is_bool($value),
            'int' => (is_int($value) || is_string($value))
                && filter_var($value, FILTER_VALIDATE_INT) !== false
                && $value >= $descriptor['min'] && $value <= $descriptor['max'],
            'decimal' => is_numeric($value) && is_finite((float) $value)
                && $value >= $descriptor['min'] && $value <= $descriptor['max'],
            'timezone' => is_string($value) && in_array($value, \DateTimeZone::listIdentifiers(), true),
            'model' => is_string($value) && strlen($value) <= $descriptor['max']
                && preg_match('~^[a-zA-Z0-9._:/@+-]+$~D', $value) === 1,
            'text' => is_string($value) && strlen($value) <= $descriptor['max']
                && preg_match('/[[:cntrl:]]/', $value) === 0,
            'secret' => is_string($value) && strlen($value) <= $descriptor['max']
                && preg_match('/^[!-~]+$/D', $value) === 1,
            default => throw new InvalidArgumentException('Invalid global setting type.'),
        };
    }

    private function normalize(#[\SensitiveParameter] mixed $value, array $descriptor): mixed
    {
        return match (true) {
            $value === null => null,
            $descriptor['type'] === 'int' => (int) $value,
            $descriptor['type'] === 'decimal' => (float) $value,
            default => $value,
        };
    }
}
