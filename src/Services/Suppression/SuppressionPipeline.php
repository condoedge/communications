<?php

namespace Condoedge\Communications\Services\Suppression;

use Condoedge\Communications\Recipients\EmailGroup;
use Condoedge\Communications\Services\CommunicationHandlers\Contracts\EmailCommunicable;
use Condoedge\Communications\Services\Suppression\Rules\EmailSuppressionListRule;
use Condoedge\Communications\Services\Suppression\Rules\RecipientPreferenceRule;
use Condoedge\Communications\Services\Suppression\Rules\SuppressionRule;
use Illuminate\Support\Collection;

/** Runs the configured rules in order; the first one that objects decides. One instance per send. */
class SuppressionPipeline
{
    public const DEFAULT_RULES = [
        EmailSuppressionListRule::class,
        RecipientPreferenceRule::class,
    ];

    /** @var SuppressionRule[]|null */
    protected ?array $rules = null;

    /** @param array $communicables */
    public function prime(SuppressionContext $context, array $communicables): void
    {
        foreach ($this->rules() as $rule) {
            $rule->prime($context, $communicables);
        }
    }

    public function reasonFor(SuppressionContext $context, $communicable, ?string $address = null): ?string
    {
        foreach ($this->rules() as $rule) {
            if ($reason = $rule->reasonFor($context, $communicable, $address)) {
                return $reason;
            }
        }

        return null;
    }

    /** Those of $communicables a send would reach, as the handler decides: by email, at least one address no rule stops. Keys are kept. */
    public function reachable(SuppressionContext $context, Collection $communicables): Collection
    {
        $this->prime($context, $communicables->all());

        return $communicables->filter(fn ($communicable) => collect($this->addressesOf($context, $communicable))
            ->contains(fn (?string $address) => !$this->reasonFor($context, $communicable, $address)));
    }

    /** @return array<int, string|null> */
    protected function addressesOf(SuppressionContext $context, $communicable): array
    {
        return $context->channel === EmailCommunicable::class
            ? (secureCallCb(fn () => EmailGroup::addressesToReach($communicable)) ?? [])
            : [null];
    }

    /** @return SuppressionRule[] */
    protected function rules(): array
    {
        return $this->rules ??= array_map(
            fn (string $rule) => app($rule),
            config('kompo-communications.suppression.rules', self::DEFAULT_RULES),
        );
    }
}
