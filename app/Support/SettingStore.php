<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Per-request settings cache (BUG-037). Bound scoped so every HTTP request and every
 * test starts empty; Manager rule saves are visible on the next request.
 */
final class SettingStore
{
    /** @var array<string, string|null> */
    private array $values = [];

    public function get(string $key): ?string
    {
        if (! array_key_exists($key, $this->values)) {
            $this->values[$key] = Setting::query()->where('key', $key)->value('value');
        }

        return $this->values[$key];
    }
}
