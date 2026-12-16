<?php

namespace Condoedge\Communications\Services\CommunicationHandlers;

use Condoedge\Communications\EventsHandling\Contracts\DatabaseCommunicableEvent;
use Condoedge\Communications\Facades\ContentReplacer;
use Condoedge\Communications\Models\CommunicationSendingRecipientStatus;
use Condoedge\Communications\Models\CommunicationType;
use Condoedge\Communications\Models\NotificationTemplate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Condoedge\Communications\Services\CommunicationHandlers\AbstractCommunicationHandler;
use Condoedge\Communications\Services\CommunicationHandlers\Contracts\DatabaseCommunicable;
use Condoedge\Communications\Services\Preview\CommunicationPreview;
use Kompo\Auth\Models\Monitoring\DefaultNotificationButtonHandler;

class DatabaseCommunicationHandler extends AbstractCommunicationHandler
{
    public function communicableInterface()
    {
        return DatabaseCommunicable::class;
    }

    public function communicableEventInterface()
    {
        return DatabaseCommunicableEvent::class;
    }

    // NOTIFICATION
    /**
     * @param DatabaseCommunicable[] $communicables
     * @param mixed $params
     * @return void
     */
    public function notifyCommunicables(array $communicables, $params = [])
    {
        $notificationTemplate = NotificationTemplate::forCommunication($this->communication->id)->first();

        if (!$notificationTemplate) {
            $this->reportAll($communicables, CommunicationSendingRecipientStatus::SKIPPED, 'no-notification-template');

            return;
        }

        try {
            // One bulk insert, but only recipients matching a targeted team get a row — so the
            // template reports back which ones it actually wrote rather than the batch assuming
            // success and stamping everyone SENT over an empty insert.
            $delivered = $notificationTemplate->sendNotification($communicables, $params);
        } catch (\Throwable $e) {
            Log::error('Communication delivery failed for a batch', [
                'communication_id' => $this->communication->id,
                'channel' => $this->type?->value,
                'error' => $e->getMessage(),
            ]);

            $this->reportAll($communicables, CommunicationSendingRecipientStatus::FAILED, $e->getMessage());

            return;
        }

        foreach (array_keys($communicables) as $position) {
            in_array($position, $delivered, true)
                ? $this->report->sent($position)
                : $this->report->skipped($position, 'no-matching-team');
        }
    }

    /** The notice's text as this recipient would read it, in their language; the host draws the card around it. */
    public function preview($communicable, array $params): ?CommunicationPreview
    {
        return self::withRecipientLocale($communicable, function () use ($communicable, $params) {
            ContentReplacer::injectContext($this->paramsFor($communicable, $params));

            $html = (string) ContentReplacer::setText($this->communication->content)->replace(CommunicationType::DATABASE);

            return new CommunicationPreview(null, $html, trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)));
        });
    }

    // SAVING
    public function formInputs($trigger = null, $context = [])
    {
        $notificationTemplate = NotificationTemplate::forCommunication($this->communication->id)->first();

        $attrs = collect($this->communication->getAttributes())->merge($notificationTemplate?->getAttributes())->toArray();

        $handlerOptions = $this->getValidHandlerOptions($trigger, $context);
        $currentHandler = $attrs['custom_button_handler'] ?? null;
        $usesDefaultHandler = $this->isDefaultHandler($currentHandler);

        return [
            _Rows(
                _EnhancedEditor('Content')->name('content', false)->default(json_decode($attrs['content'] ?? '{}'))
                    ->filterVarsToThisIds($trigger::validVariablesIds(context: $context)),
            ),

            _Rows(
                count($handlerOptions) <= 1 ? null :
                    _Select('communications.button-handler')->name('custom_button_handler', false)
                        ->options($handlerOptions)
                        ->class('!mb-0')
                        ->default($currentHandler ?? '')
                        ->toggleId('default-button-fields', !$usesDefaultHandler),

                _Rows(
                    _EnhancedEditor('communications.button-label')->name('custom_button_text', false)->default(json_decode($attrs['custom_button_text'] ?? '{}'))
                        ->filterVarsToThisIds($trigger::validVariablesIds('custom_button_text', context: $context))->toolbar([])->baseInputHeight(),

                    _Select('communications.button-route')->options($this->getAllValidRoutes($trigger))
                        ->class('!mb-0 mt-2')
                        ->name('custom_button_href', false)->default($this->getAllValidRoutes($trigger)->search($attrs['custom_button_href'] ?? null)),
                )->id('default-button-fields')->class('mt-4 gap-2'),
            )->class('mt-6 mb-4'),

            _Checkbox('communications.has-reminder-button')->name('has_reminder_button', false)->default($notificationTemplate?->has_reminder_button),

            $this->variantInput($notificationTemplate),
            _Toggle('communications.user-can-close')->name('is_dismissible', false)->default($notificationTemplate?->is_dismissible ?? 1),
        ];
    }

    public function save($groupId = null, $attributes = [])
    {
        $variant = ($attributes['variant'] ?? null) ?: null;

        // Before anything is written, so a refused variant leaves the template as it was.
        if ($variant !== null && (!is_string($variant) || !array_key_exists($variant, static::variants()))) {
            throw ValidationException::withMessages(['variant' => __('communications.unknown-notice-variant')]);
        }

        parent::save($groupId, $attributes);

        $handlerClass = $attributes['custom_button_handler'] ?? null;
        $usesDefaultHandler = $this->isDefaultHandler($handlerClass);

        $trigger = $attributes['trigger'] ?? $this->communication?->trigger ?? null;

        $notificationTemplate = NotificationTemplate::forCommunication($this->communication->id)->first() ?: new NotificationTemplate();
        $notificationTemplate->custom_button_text = $usesDefaultHandler ? ($attributes['custom_button_text'] ?? null) : null;
        $notificationTemplate->custom_button_href = $usesDefaultHandler ? ($attributes['custom_button_href'] ?? null) : null;

        // Checking if href is part of valid routes for this trigger
        $isValidRoute = false;
        if ($handlerClass === null && $trigger) {
            $validRoutes = $this->getAllValidRoutes($trigger);
            $isValidRoute = in_array($attributes['custom_button_href'] ?? null, array_keys(collect($validRoutes)->all()), true);
        }

        if (!$isValidRoute) {
            $notificationTemplate->custom_button_href = null;
        }

        $notificationTemplate->has_reminder_button = $attributes['has_reminder_button'] ?? null;
        $notificationTemplate->custom_button_handler = $handlerClass ?: null;
        $notificationTemplate->variant = $variant;
        // Absent from a form that does not offer it: such a notice can be closed, as before the column existed.
        $notificationTemplate->is_dismissible = filter_var($attributes['is_dismissible'] ?? 1, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;

        $notificationTemplate->communication_id = $this->communication->id;
        $notificationTemplate->save();
    }

    /** @return array<string, string> the host's variant keys and their label keys; empty offers no choice */
    public static function variants(): array
    {
        return config('kompo-communications.notices.variants', []) ?: [];
    }

    protected function variantInput(?NotificationTemplate $notificationTemplate)
    {
        if (!static::variants()) {
            return null;
        }

        return _ButtonGroup('communications.notice-variant')->name('variant', false)
            ->options(collect(static::variants())->map(fn ($label) => __($label))->all())
            ->optionClass('p-2 text-center cursor-pointer')
            ->default($notificationTemplate?->variant);
    }

    /**
     * Resolve the handler dropdown options for this trigger.
     *
     * Reads the global registry from `kompo-communications.notification_button_handlers`
     * and intersects with the trigger's `validNotificationButtonHandlers()` if defined.
     * 
     * By default we don't show this option unless the trigger explicitly allows it, to avoid confusion with handlers that may not be designed for this trigger.
     */
    public function getValidHandlerOptions($trigger, array $context = []): array
    {
        $allHandlers = config('kompo-communications.notification_button_handlers', []);

        if (empty($allHandlers)) {
            return [];
        }

        $allowed = null;
        if ($trigger && method_exists($trigger, 'validNotificationButtonHandlers')) {
            $allowed = $trigger::validNotificationButtonHandlers($context);
        }

        if ($allowed === null) {
            if (!array_key_exists(DefaultNotificationButtonHandler::class, $allHandlers)) {
                return $allHandlers;
            }
            return [DefaultNotificationButtonHandler::class => $allHandlers[DefaultNotificationButtonHandler::class]];
        }

        return collect($allHandlers)->only($allowed)
            ->mapWithKeys(fn ($label, $class) => [$class => __($label)])
            ->all();
    }

    protected function isDefaultHandler(?string $handlerClass): bool
    {
        if (!$handlerClass) {
            return true;
        }

        $default = config(
            'kompo-auth.notifications.default_notification_button_handler',
            \Kompo\Auth\Models\Monitoring\DefaultNotificationButtonHandler::class
        );

        return $handlerClass === $default;
    }

    protected function getAllValidRoutes($trigger)
    {
        if (!$trigger) {
            return [];
        }

        return collect($trigger::getValidRoutes())->mapWithKeys(fn ($v, $k) => [urldecode($k) => $v]);
    }

    // VALIDATION

    public function requiredAttributes()
    {
        return ['content'];
    }
}
