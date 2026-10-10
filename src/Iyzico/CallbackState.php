<?php

namespace CashierIyzico\Iyzico;

use Illuminate\Support\Facades\Cache;

/**
 * Remembers the context of a hosted flow (3DS, checkout form, card update)
 * between initializing it and iyzico posting back to the callback route.
 */
class CallbackState
{
    protected const PREFIX = 'cashier-iyzico:';

    public static function put(string $flow, string $key, array $state, int $ttlSeconds = 3600): void
    {
        Cache::put(static::PREFIX.$flow.':'.$key, $state, $ttlSeconds);
    }

    public static function get(string $flow, string $key): ?array
    {
        return Cache::get(static::PREFIX.$flow.':'.$key);
    }

    public static function pull(string $flow, string $key): ?array
    {
        return Cache::pull(static::PREFIX.$flow.':'.$key);
    }

    /**
     * Serialize a billable model reference so it can be restored in the callback.
     */
    public static function owner($owner): ?array
    {
        return $owner ? ['type' => $owner::class, 'id' => $owner->getKey()] : null;
    }

    public static function resolveOwner(?array $reference)
    {
        if (! $reference || ! class_exists($reference['type'])) {
            return null;
        }

        return $reference['type']::find($reference['id']);
    }
}
