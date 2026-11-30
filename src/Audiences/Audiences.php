<?php

namespace Condoedge\Communications\Audiences;

use Illuminate\Support\Collection;

/** The host's audiences, registered in kompo-communications.audiences and keyed by the value stored for them. */
final class Audiences
{
    public static function for(int|string|null $key): Audience
    {
        $class = $key === null ? null : (config('kompo-communications.audiences', [])[$key] ?? null);

        if (!$class) {
            throw new \OutOfBoundsException("No audience is registered for '{$key}'.");
        }

        // Resolved through the container so a host can bind an audience that has dependencies.
        return app($class);
    }

    /** @return Collection<int|string, Audience> in the registered order */
    public static function all(): Collection
    {
        return collect(config('kompo-communications.audiences', []))->map(fn ($class, $key) => self::for($key));
    }

    /** @return Collection<int|string, Audience> */
    public static function offeredFor(AudienceContext $context): Collection
    {
        return self::all()->filter(fn (Audience $audience) => $audience->offeredFor($context));
    }

    /** @return list<int|string> the stored values of the audiences that pass $test, for whereIn() */
    public static function keysWhere(callable $test): array
    {
        return self::all()->filter($test)->keys()->all();
    }
}
