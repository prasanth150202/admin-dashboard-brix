<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Caches a slow read of an outside service, keeping the last successful
 * result indefinitely so an outage shows older real figures instead of
 * none. After a failure it waits 10 minutes before asking again.
 *
 * Returns null only when there has never been a successful read. Callers
 * must show that as "unavailable", never as zero.
 */
final class LastGoodCache
{
    /** @param  callable(): array  $fetch  throws when anything is missing, so a partial read is never cached */
    public static function get(string $key, int $freshMinutes, callable $fetch): ?array
    {
        if ($fresh = Cache::get("{$key}:fresh")) {
            return $fresh;
        }

        if (! Cache::has("{$key}:retry-block")) {
            try {
                $data = $fetch();
                Cache::put("{$key}:fresh", $data, now()->addMinutes($freshMinutes));
                Cache::forever("{$key}:last-good", $data);

                return $data;
            } catch (\Throwable $e) {
                report($e);
                Cache::put("{$key}:retry-block", true, now()->addMinutes(10));
            }
        }

        return Cache::get("{$key}:last-good");
    }
}
