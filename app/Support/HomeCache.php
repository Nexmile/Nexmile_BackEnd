<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * The home screen's merchandising cache.
 *
 * One key for banners, cuisines and collection tiles together, so a single
 * edit cannot leave half the screen stale and half fresh.
 */
class HomeCache
{
    public const KEY = 'home.merchandising';

    /**
     * Bumped on every merchandising edit, and part of every promotions cache
     * key.
     *
     * Placements are cached one key per slot per cuisine, which is a list
     * nobody can enumerate to delete. A version in the key retires all of
     * them at once: the old entries are simply never asked for again and
     * expire on their own.
     */
    public const VERSION_KEY = 'home.merchandising.version';

    public static function forget(): void
    {
        Cache::forget(self::KEY);

        /*
         * `increment` on a missing key does nothing on some stores, so the
         * key is seeded first. A version that silently stayed at zero would
         * mean an admin's edit never reaching the screen it was made for.
         */
        Cache::add(self::VERSION_KEY, 0);
        Cache::increment(self::VERSION_KEY);
    }

    /** The current merchandising version, for building a cache key. */
    public static function version(): int
    {
        return (int) Cache::get(self::VERSION_KEY, 0);
    }

    public static function ttlSeconds(): int
    {
        return (int) config('discovery.home_cache_seconds');
    }
}
