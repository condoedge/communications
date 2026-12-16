<?php

namespace Condoedge\Communications\Services\TemplateResolution;

/**
 * The state of a (trigger, team) resolution after walking the hierarchy.
 *
 * - OWN:       the team itself configured an enabled group for the trigger.
 * - INHERITED: the nearest configured ancestor (or the system baseline) provides an enabled group.
 * - DISABLED:  the nearest configured team on the path, or the system baseline, marked the trigger disabled (suppresses subtree).
 * - NONE:      nothing on the path and no system baseline — trigger is not configured anywhere.
 */
enum EffectiveTemplateSource: string
{
    case OWN = 'own';
    case INHERITED = 'inherited';
    case DISABLED = 'disabled';
    case NONE = 'none';

    public const SKIP_NO_TEMPLATE = 'no-template';
    public const SKIP_PAUSED = 'paused';

    /** Why a send resolved here goes to nobody, as its skipped recipient rows record it; null when it sends. */
    public function skipReason(): ?string
    {
        return match ($this) {
            self::NONE => self::SKIP_NO_TEMPLATE,
            self::DISABLED => self::SKIP_PAUSED,
            self::OWN, self::INHERITED => null,
        };
    }
}
