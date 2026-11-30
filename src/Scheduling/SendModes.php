<?php

namespace Condoedge\Communications\Scheduling;

use Illuminate\Support\Collection;

/** The host's send modes, registered in kompo-communications.send_modes and keyed by the value stored for them. */
final class SendModes
{
    /** @var array<class-string<SendMode>, SendMode> */
    private static array $instances = [];

    public static function for(int|string|null $key): SendMode
    {
        $class = $key === null ? null : (config('kompo-communications.send_modes', [])[$key] ?? null);

        if (!$class) {
            throw new \OutOfBoundsException("No send mode is registered for '{$key}'.");
        }

        return self::$instances[$class] ??= new $class();
    }

    /** @return Collection<int|string, SendMode> in the registered order */
    public static function all(): Collection
    {
        return collect(config('kompo-communications.send_modes', []))->map(fn ($class, $key) => self::for($key));
    }

    /** @return list<int|string> the stored values of the modes that pass $test, for whereIn() */
    public static function keysWhere(callable $test): array
    {
        return self::all()->filter($test)->keys()->all();
    }
}
