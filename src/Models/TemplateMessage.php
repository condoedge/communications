<?php

namespace Condoedge\Communications\Models;

/** The message of an event: one default row (no team) and at most one live row per team, which may copy and edit it. */
class TemplateMessage extends CommunicationTemplateGroup
{
    protected $table = 'communication_template_groups';

    protected static function booted(): void
    {
        static::addGlobalScope('template', fn ($query) => $query->whereNotIn('trigger', ComposedMessage::triggers()));
        static::saving(function (self $message) {
            $message->refuseAComposedTrigger();
            $message->refuseASecondOneForItsTeam();
        });
    }

    /** The team's own row for the trigger; a null team is the default row. */
    public static function ownedBy(?int $teamId, string $trigger): ?self
    {
        return static::forTrigger($trigger)
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
            ->orderBy('id')
            ->first();
    }

    public static function createForTrigger(string $trigger, ?int $teamId = null)
    {
        $message = new static;
        $message->trigger = $trigger;
        $message->title = $trigger::getName();
        $message->team_id = $teamId;
        $message->save();

        // foreach, not each(): seedChannelFromStub() answers false for a channel with no stub, which each() takes as "stop".
        foreach (CommunicationType::cases() as $type) {
            $message->seedChannelFromStub($type);
        }

        return $message;
    }

    /**
     * Creates this message's channel from stubs/communication-templates/default-{trigger-slug}-{channel}-{locale}.blade.php.
     * The subject is a `-subject-{locale}` stub, else the trigger's getSubject(), else its name.
     */
    public function seedChannelFromStub(CommunicationType $type): bool
    {
        $trigger = $this->trigger;
        $className = substr(strrchr($trigger, '\\'), 1);
        $sluggedName = \Str::slug(\Str::snake($className));
        $viewName = "stubs/communication-templates/default-{$sluggedName}-{$type->value}";
        $locales = array_keys(config('kompo.locales'));

        $render = function ($view, $locale) {
            return file_exists(resource_path('views/' . $view . '-' . $locale . '.blade.php'))
                ? trim(executeCallbackInLocale($locale, fn () => view($view . '-' . $locale)->render()))
                : '';
        };

        $content = collect($locales)->mapWithKeys(fn ($locale) => [$locale => $render($viewName, $locale)])->filter();

        if (!$content->count()) {
            return false;
        }

        $attributes = [
            'subject' => collect($locales)->mapWithKeys(fn ($locale) => [
                $locale => $render($viewName . '-subject', $locale)
                    ?: executeCallbackInLocale(
                        $locale,
                        fn () => (method_exists($trigger, 'getSubject') ? $trigger::getSubject() : null) ?: $trigger::getName(),
                    ),
            ]),
            'content' => $content->toArray(),
        ];

        // A database notification's call to action is its button, seeded from the trigger's default handler.
        if ($type === CommunicationType::DATABASE
            && method_exists($trigger, 'defaultNotificationButtonHandler')
            && ($handler = $trigger::defaultNotificationButtonHandler())) {
            $attributes['custom_button_handler'] = $handler;
        }

        $type->handler(null)->save($this->id, $attributes);

        return true;
    }

    /** The team's own copy of this message, with its channels; the one it already has when it has one. */
    public function copyForTeam(int $teamId): self
    {
        // All or nothing: a half-copied row would still be picked by the resolver.
        return \DB::transaction(function () use ($teamId) {
            $existing = static::query()->where('team_id', $teamId)
                ->where('trigger', $this->trigger)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return $existing;
            }

            $clone = $this->replicate();
            $clone->team_id = $teamId;
            $clone->source_group_id = $this->id;
            $clone->disabled = false;
            $clone->save();

            $this->copyTemplatesTo($clone);

            return $clone->refresh();
        });
    }

    /** A bare disabled row when the team has none: a disabled row never sends, so it needs no channels. */
    public static function disableFor(string $trigger, int $teamId): void
    {
        $message = static::ownedBy($teamId, $trigger);

        if (!$message) {
            $message = new static;
            $message->trigger = $trigger;
            $message->title = $trigger::getName();
            $message->team_id = $teamId;
        }

        $message->disabled = true;
        $message->save();
    }

    /** A row made only to disable goes away; a real copy turns back on. */
    public static function enableFor(string $trigger, int $teamId): void
    {
        $message = static::ownedBy($teamId, $trigger);

        if (!$message) {
            return;
        }

        if ($message->communicationTemplates()->count() === 0) {
            $message->delete();

            return;
        }

        $message->disabled = false;
        $message->save();
    }

    protected function refuseAComposedTrigger(): void
    {
        if (ComposedMessage::isSentBy($this->trigger)) {
            throw new \LogicException("{$this->trigger} sends composed messages, not a template message.");
        }
    }

    protected function refuseASecondOneForItsTeam(): void
    {
        $another = static::forTrigger($this->trigger)
            ->when($this->team_id !== null, fn ($q) => $q->where('team_id', $this->team_id), fn ($q) => $q->whereNull('team_id'))
            ->when($this->exists, fn ($q) => $q->whereKeyNot($this->getKey()))
            ->exists();

        if ($another) {
            throw new \LogicException("A template message already exists for {$this->trigger} and team " . ($this->team_id ?? 'default') . '.');
        }
    }
}
