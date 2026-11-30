<?php

namespace Condoedge\Communications\Tests\Feature;

use Condoedge\Communications\EventsHandling\Contracts\CommunicableEvent;
use Condoedge\Communications\EventsHandling\TriggerContext;
use Condoedge\Communications\Models\CommunicationCategory;
use Condoedge\Communications\Models\CommunicationSending;
use Condoedge\Communications\Models\CommunicationTemplate;
use Condoedge\Communications\Models\CommunicationTemplateGroup;
use Condoedge\Communications\Models\CommunicationType;
use Condoedge\Communications\Services\CommunicationHandlers\Contracts\EmailCommunicable;
use Condoedge\Communications\Services\CommunicationHandlers\Contracts\SmsCommunicable;
use Condoedge\Communications\Services\Preview\CommunicationPreviewService;
use Condoedge\Communications\Services\Preview\CommunicationPreviewServiceContract;
use Condoedge\Communications\Services\Suppression\EmailSuppressionServiceContract;
use Condoedge\Communications\Services\Suppression\Rules\SuppressionRule;
use Condoedge\Communications\Services\Suppression\SuppressionContext;
use Condoedge\Communications\Services\Suppression\UnsubscribeLinkGenerator;
use Condoedge\Communications\Tests\TestCase;
use Condoedge\Communications\Triggers\ManualTrigger;
use Condoedge\Communications\Triggers\ComposedMessageTrigger;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/**
 * A preview is the message a recipient would get, built by the channel's handler with the params the
 * listener sends with, and neither sent nor recorded.
 */
class CommunicationPreviewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Notification::fake();
    }

    protected function template(CommunicationType $type, ?string $trigger = ManualTrigger::class): CommunicationTemplate
    {
        $group = new CommunicationTemplateGroup;
        $group->trigger = $trigger;

        $template = new CommunicationTemplate;
        $template->type = $type;
        $template->subject = ['en' => 'Preview probe', 'fr' => 'Sonde'];
        $template->content = ['en' => '<p>Text <b>body</b></p>', 'fr' => '<p>Texte <b>corps</b></p>'];
        $template->setRelation('group', $group);

        return $template;
    }

    protected function savedGroup(string $trigger, ?int $teamId = null, array $types = [CommunicationType::EMAIL]): CommunicationTemplateGroup
    {
        $group = new CommunicationTemplateGroup;
        $group->trigger = $trigger;
        $group->team_id = $teamId;
        $group->title = 'Preview probe';
        $group->save();

        foreach ($types as $type) {
            $template = new CommunicationTemplate;
            $template->type = $type;
            $template->template_group_id = $group->id;
            $template->subject = ['en' => 'Group ' . $group->id];
            $template->content = ['en' => '<p>Group body</p>'];
            $template->save();
        }

        return $group;
    }

    protected function previews(): CommunicationPreviewServiceContract
    {
        return app(CommunicationPreviewServiceContract::class);
    }

    /** Whose unsubscribe link the message carries: the token is encrypted anew each time, so it is decoded, not compared. */
    protected function unsubscribeLinkOwner(string $html): ?string
    {
        preg_match('#href="([^"]*/communications/unsubscribe\?[^"]+)"#', $html, $matches);
        parse_str((string) parse_url(html_entity_decode($matches[1] ?? ''), PHP_URL_QUERY), $query);

        return app(UnsubscribeLinkGenerator::class)->emailFromToken($query['token'] ?? null);
    }

    public function test_an_email_preview_is_the_rendered_message_with_the_recipients_own_unsubscribe_link(): void
    {
        $preview = CommunicationType::EMAIL->handler($this->template(CommunicationType::EMAIL))
            ->preview(new PreviewProbeRecipient('donor@example.test'), []);

        $this->assertSame('Preview probe', $preview->subject);
        $this->assertStringContainsString('body</b>', $preview->html);
        $this->assertSame('donor@example.test', $this->unsubscribeLinkOwner($preview->html));
        $this->assertStringContainsString('Text body', $preview->text);
        Mail::assertNothingSent();
    }

    public function test_an_email_preview_is_written_in_the_recipients_language(): void
    {
        $preview = CommunicationType::EMAIL->handler($this->template(CommunicationType::EMAIL))
            ->preview(new LocalisedPreviewProbeRecipient('donor@example.test', 'fr'), []);

        $this->assertSame('Sonde', $preview->subject);
        $this->assertStringContainsString('Texte corps', $preview->text);
        $this->assertSame('en', app()->getLocale());
    }

    public function test_an_email_preview_of_someone_the_channel_would_not_reach_is_null(): void
    {
        app(EmailSuppressionServiceContract::class)->suppress('gone@example.test');

        $handler = CommunicationType::EMAIL->handler($this->template(CommunicationType::EMAIL));

        $this->assertNull($handler->preview(new PreviewProbeRecipient(''), []));
        $this->assertNull($handler->preview(new PreviewProbeRecipient('gone@example.test'), []));
    }

    public function test_an_sms_preview_is_its_plain_text(): void
    {
        $preview = CommunicationType::SMS->handler($this->template(CommunicationType::SMS))
            ->preview(new PreviewProbeRecipient('donor@example.test', '+15145550001'), []);

        $this->assertNull($preview->subject);
        $this->assertNull($preview->html);
        $this->assertSame('Text body', $preview->text);
        Notification::assertNothingSent();
    }

    public function test_an_sms_preview_of_someone_without_a_phone_is_null(): void
    {
        $preview = CommunicationType::SMS->handler($this->template(CommunicationType::SMS))
            ->preview(new PreviewProbeRecipient('donor@example.test'), []);

        $this->assertNull($preview);
    }

    public function test_an_sms_preview_of_someone_the_send_would_skip_is_null(): void
    {
        config(['kompo-communications.suppression.rules' => [RefusesPhoneRule::class]]);

        $handler = CommunicationType::SMS->handler($this->template(CommunicationType::SMS));

        $this->assertNull($handler->preview(new PreviewProbeRecipient('donor@example.test', RefusesPhoneRule::PHONE), []));
        $this->assertNotNull($handler->preview(new PreviewProbeRecipient('donor@example.test', '+15145550001'), []));
    }

    public function test_a_channel_without_a_preview_returns_null(): void
    {
        $preview = CommunicationType::DATABASE->handler($this->template(CommunicationType::DATABASE))
            ->preview(new PreviewProbeRecipient('donor@example.test'), []);

        $this->assertNull($preview);
    }

    public function test_the_default_service_is_bound_to_the_contract(): void
    {
        $this->assertInstanceOf(CommunicationPreviewService::class, $this->previews());
    }

    public function test_an_event_naming_its_group_previews_that_group_for_its_first_recipient_without_sending(): void
    {
        $this->savedGroup(NamedGroupPreviewEvent::class);
        $named = $this->savedGroup(NamedGroupPreviewEvent::class);

        $preview = $this->previews()->previewOf(new NamedGroupPreviewEvent([$named->id], [
            new PreviewProbeRecipient('first@example.test'),
            new PreviewProbeRecipient('second@example.test'),
        ]));

        $this->assertSame('Group ' . $named->id, $preview->subject);
        $this->assertSame('first@example.test', $this->unsubscribeLinkOwner($preview->html));
        $this->assertSame(0, CommunicationSending::count());
        Mail::assertNothingSent();
    }

    public function test_a_given_recipient_is_previewed_instead_of_the_first(): void
    {
        $group = $this->savedGroup(NamedGroupPreviewEvent::class);
        $event = new NamedGroupPreviewEvent([$group->id], [new PreviewProbeRecipient('first@example.test')]);

        $preview = $this->previews()->previewOf($event, CommunicationType::EMAIL, new PreviewProbeRecipient('chosen@example.test'));

        $this->assertSame('chosen@example.test', $this->unsubscribeLinkOwner($preview->html));
    }

    public function test_an_event_without_named_groups_previews_the_group_resolved_for_its_team(): void
    {
        $baseline = $this->savedGroup(ResolvedGroupPreviewEvent::class);

        $preview = $this->previews()->previewOf(new ResolvedGroupPreviewEvent([new PreviewProbeRecipient('first@example.test')]));

        $this->assertSame('Group ' . $baseline->id, $preview->subject);
    }

    public function test_no_template_for_the_channel_or_no_recipient_is_no_preview(): void
    {
        $group = $this->savedGroup(NamedGroupPreviewEvent::class);

        $this->assertNull($this->previews()->previewOf(
            new NamedGroupPreviewEvent([$group->id], [new PreviewProbeRecipient('first@example.test', '+15145550001')]),
            CommunicationType::SMS,
        ));
        $this->assertNull($this->previews()->previewOf(new NamedGroupPreviewEvent([$group->id], [])));
        $this->assertNull($this->previews()->previewOf(new ResolvedGroupPreviewEvent([new PreviewProbeRecipient('first@example.test')])));
    }

    public function test_the_trigger_context_is_the_events_params_then_where_it_was_raised(): void
    {
        $group = new CommunicationTemplateGroup;
        $group->team_id = 7;

        $event = new NamedGroupPreviewEvent([], [], ['campaign' => 'spring', 'team_id' => 1]);

        $params = TriggerContext::for($event, $group, ['idempotency_key' => 'k']);

        $this->assertSame('spring', $params['campaign']);
        $this->assertSame(NamedGroupPreviewEvent::class, $params['trigger']);
        $this->assertSame($event, $params['trigger_instance']);
        $this->assertSame(7, $params['team_id']);
        $this->assertSame([7], $params['communication_teams']);
        $this->assertSame([7], $params['teams_ids']);
        $this->assertSame('k', $params['idempotency_key']);
    }
}

class NamedGroupPreviewEvent implements CommunicableEvent, ComposedMessageTrigger
{
    public function __construct(private array $groupIds, private array $recipients, private array $params = [])
    {
    }

    public function getSpecificCommunicationsIds(): array
    {
        return $this->groupIds;
    }

    public function getParams(): array
    {
        return $this->params;
    }

    public function getCommunicables(): Collection|array
    {
        return $this->recipients;
    }

    public static function getName(): string
    {
        return 'Named group preview';
    }

    /** Marketing, so each message carries its recipient's own unsubscribe link. */
    public static function communicationCategory(): CommunicationCategory
    {
        return CommunicationCategory::MARKETING;
    }

    public static function validVariablesIds($specificField = null, $context = []): ?array
    {
        return null;
    }
}

class ResolvedGroupPreviewEvent implements CommunicableEvent
{
    public function __construct(private array $recipients)
    {
    }

    public function getParams(): array
    {
        return [];
    }

    public function getCommunicables(): Collection|array
    {
        return $this->recipients;
    }

    public static function getName(): string
    {
        return 'Resolved group preview';
    }

    public static function validVariablesIds($specificField = null, $context = []): ?array
    {
        return null;
    }
}

class RefusesPhoneRule implements SuppressionRule
{
    public const PHONE = '+15145550002';

    public function prime(SuppressionContext $context, array $communicables): void
    {
    }

    public function reasonFor(SuppressionContext $context, $communicable, ?string $address = null): ?string
    {
        return $communicable->getPhone() === self::PHONE ? 'turned-off-by-recipient' : null;
    }
}

class PreviewProbeRecipient implements EmailCommunicable, SmsCommunicable
{
    public function __construct(private string $email, private ?string $phone = null)
    {
    }

    public function getEmail()
    {
        return $this->email;
    }

    public function getPhone()
    {
        return $this->phone;
    }

    public function getContextKey()
    {
        return 'preview_probe';
    }

    public function label()
    {
        return 'Preview probe';
    }

    public function scopeValidForCommunication($query)
    {
        throw new \LogicException('not queryable');
    }

    public function scopeSearch($query, $search)
    {
        throw new \LogicException('not queryable');
    }
}

class LocalisedPreviewProbeRecipient extends PreviewProbeRecipient implements HasLocalePreference
{
    public function __construct(string $email, private string $locale)
    {
        parent::__construct($email);
    }

    public function preferredLocale()
    {
        return $this->locale;
    }
}
