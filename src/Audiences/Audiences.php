<?php

namespace Condoedge\Communications\Audiences;

use Illuminate\Support\Collection;

/**
 * The host's audiences, registered in kompo-communications.audiences and keyed by the value stored for them.
 * An entry is a class name, or [class, ...arguments] built with its key first: [ModelAudience::class, $model, $labelKey].
 */
final class Audiences
{
    public static function for(int|string|null $key): Audience
    {
        $entry = $key === null ? null : (config('kompo-communications.audiences', [])[$key] ?? null);

        if (!$entry) {
            throw new \OutOfBoundsException("No audience is registered for '{$key}'.");
        }

        if (is_array($entry)) {
            $class = array_shift($entry);

            return new $class($key, ...$entry);
        }

        // Resolved through the container so a host can bind an audience that has dependencies.
        return app($entry);
    }

    /** @return Collection<int|string, Audience> in the registered order */
    public static function all(): Collection
    {
        return collect(config('kompo-communications.audiences', []))->map(fn ($entry, $key) => self::for($key));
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
