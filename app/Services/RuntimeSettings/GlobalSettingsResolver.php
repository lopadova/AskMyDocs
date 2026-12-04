<?php

declare(strict_types=1);

namespace App\Services\RuntimeSettings;

use App\Support\AppSettings\GlobalSettingRegistry;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class GlobalSettingsResolver
{
    public const TABLE = 'global_runtime_settings';

    private ?Collection $snapshot = null;

    private float $expiresAt = 0;

    public function value(string $key, mixed $default = null): mixed
    {
        $setting = GlobalSettingRegistry::all()[$key] ?? null;
        $row = $setting === null ? null : $this->rows()->get($key);

        if ($row === null) {
            return config($key, $default);
        }

        return $setting['type'] === 'secret'
            ? Crypt::decryptString($row->stored_value)
            : json_decode($row->stored_value, true, flags: JSON_THROW_ON_ERROR);
    }

    public function providerConfig(string $name, array $config): array
    {
        $prefix = "ai.providers.{$name}";
        foreach (['key', 'models.text.default', 'x_title'] as $path) {
            if ($this->revision("{$prefix}.{$path}") !== null) {
                data_set($config, $path, $this->value("{$prefix}.{$path}"));
            }
        }

        return $config;
    }

    public function providerRevision(string $name): string
    {
        $prefix = "ai.providers.{$name}";

        return implode(':', [
            $this->revision("{$prefix}.key"),
            $this->revision("{$prefix}.models.text.default"),
            $this->revision("{$prefix}.x_title"),
        ]);
    }

    public function revision(string $key): ?string
    {
        return isset(GlobalSettingRegistry::all()[$key]) ? $this->rows()->get($key)?->revision : null;
    }

    public function forget(): void
    {
        $this->snapshot = null;
    }

    /** @return Collection<string, object> */
    private function rows(): Collection
    {
        $now = hrtime(true) / 1e9;
        if ($this->snapshot !== null && $now < $this->expiresAt) {
            return $this->snapshot;
        }

        // Scoped per Laravel request/job. The short expiry also covers long
        // CLI commands and in-process workers without a Laravel scope reset.
        $this->snapshot = app()->bound('db') && Schema::hasTable(self::TABLE)
            ? DB::table(self::TABLE)->whereIn('setting_key', array_keys(GlobalSettingRegistry::all()))->get()->keyBy('setting_key')
            : collect();
        $this->expiresAt = $now + 2;

        return $this->snapshot;
    }
}
