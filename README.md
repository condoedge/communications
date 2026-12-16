# Communications

## Concept of Working

This package provides a way to handle communications within your application. It allows you to set up triggers, manage variables, and enhance context for events.
The main idea is to have a way to send communications to users based on events that happen in the application. For example, you could send an email to a user when they register, or when they buy a product.

It provides a route */communication-templates* where you can edit/create the templates for the communications with variables and types of communications.

## Concepts

| Concept | What it is | Lives in |
|---|---|---|
| **Communicable** | One person reachable on a channel: it gives an email address, a phone number. | `EmailCommunicable`, `SMSCommunicable`… on host models; `Recipients\RecipientOverride` changes one person's address, language or channels for one send. |
| **Audience** | A rule a person picks from a list, which returns the Communicables a send goes to. | `Audiences\Audience`, registered in `kompo-communications.audiences`; `Audiences\ModelAudience` for "everyone of one model, or the ones picked". |
| **Trigger** | Why a message is sent: a `CommunicableEvent`. Its `getCommunicables()` is the only place a send learns its recipients. | Host events, listed in `kompo-communications.triggers`. |
| **Template group** | What is said, per channel (email, SMS…), in every language. | `Models\CommunicationTemplateGroup`, in one of the two kinds below. |
| **Send moment** | When, as a number of days before or after a date, at a time of day. | `Scheduling\SendMoment`. |
| **Send category** | Transactional, notification or marketing: whether an unsubscribe silences the send. Undeclared means transactional. | `Models\CommunicationCategory`, declared per trigger class, or per send by a trigger that implements `DeclaresItsCategory`. |

When code knows the recipients, the trigger computes them; when a person picks, the trigger asks the audience.

The two kinds of template group:

- **`TemplateMessage`**: one per trigger, the platform's baseline, which a team may copy and edit. It is found by the trigger and the team (`EffectiveTemplateResolver`) and seeded from the trigger's stubs.
- **`ComposedMessage`**: written for one occasion; a team has many. Its trigger names it by id: a composed trigger implements `ComposedMessageTrigger`, as `ManualTrigger` does.

A host that lets the writer of a composed message choose when it goes out registers its `Scheduling\SendMode` classes in `kompo-communications.send_modes`.

## Steps to Use It

### Installation

To install the package, run the following command:

```bash
composer require condoedge/communications
```

### Publishing configuration

To publish the configuration file, use the following command:

```bash
php artisan vendor:publish --tag="condoedge-communications-config"
```

### Publishing javascript (Needed for the CKeditor)

To publish the JavaScript files required for CKEditor, use the following command:

```bash
php artisan vendor:publish --tag="condoedge-communications-js"
```

### Setting communicables

Each kind of communications has their own interface to be implemented by the communicable model. For example, the EmailCommunicable model implements the EmailCommunicable interface. So if the communication is an email, the communicable model should implement the EmailCommunicable interface or it'll be ignored.

Our actual interfaces are:

- `EmailCommunicable`
- `SMSCommunicable`
- `DatabaseCommunicable` (Notifications)
- `TaskCommunicable`
- `PushCommunicable` (mobile push notifications — see [Push](#push))

### Setting Up Triggers

![Listener flow](docs/listener-flow.png)

To set up a trigger, you need to create an event that will trigger the communication. Below is an example of how to create a trigger event:

```php
<?php

class RandomTriggerer implements CommunicableEvent
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    protected $event;
    protected $teamsIds;

    public function __construct($event)
    {
        $this->event = $event;
    }

    function getParams(): array
    {
        return [
            'event' => $this->event,
        ];
    }

    // If you don't set communicables, the communication won't be sent
    function getCommunicables(): array|Collection
    {
        return CommunicableRandom::where('event_id', $this->event->id)->get();
    }

    static function getName(): string
    {
        return __('communications.a-random-triggerer');
    }
}
```

A trigger whose message goes out on some channels only implements `AcceptsChannels` (`static acceptsChannel(CommunicationType $channel): bool`): the editor offers, and the dispatch sends, only those channels. A trigger without the interface accepts every channel; a look-alike `acceptsChannel()` method outside it is not read.

When a fired trigger reaches nobody (no message for it, a paused one, or one with no sendable channel, drafts only for instance), the dispatch still writes a `communication_sendings` row with no template and no channel, status SKIPPED, and one SKIPPED recipient row per recipient whose `error_message` says why: `no-template`, `paused` or `no-sendable-channel`. Having no channel, such a row does not count as sent for `IsSendingSource::notSentFor()`, so the source is sent once the message is turned back on.

Next, set the communication triggers in the kompo-communications config file:

```php
<?php

return [
    'triggers' => [
        OpenedReinscriptions::class,
    ],
];
```

## Introducing CKEditor

![Enhanced editor](docs/enhanced-editor.png)

To implement CKEditor, use the _EnhancedEditor helper in your kompo component. In communications, it is used in the *EmailCommunicationHandler* to allow the user to write the email content with variables.

### Using Variables in CKEditor

To see variables in the editor, set the variables as follows:

```php
// AppServiceProvider.php
Variables::setVariables([
    'events' => [
        // ID, name, classes, automatic handling (access to the object and attribute)
        ['event.name_ev', 'Event name', 'bg-level1', true]
    ],
    'teams' => [
        ['team_name', 'Team name', 'bg-level1', false]
    ]
]);
```

### Replacing Content with Variables

The content will replace the variables in the text with the provided values. You can also use the automatic handling of the variables (`{model.attribute}`) for simple cases.

```php
// AppServiceProvider.php
ContentReplacer::addHandlers([
    'team_name' => function ($team) {
        return $team->name;
    }
]);
```

`addHandlers()` registers beside the handlers already set, a later one replacing an earlier one with the same variable id; `setHandlers()` replaces them all. Each handler parameter is filled by its name: `$type` (the channel), `$context` (the whole context) and `$text` (the text being replaced) are reserved, any other name reads the context key of that name, which includes what `ContextEnhancer` adds (the recipient under its `getContextKey()`). A parameter that matches no key gets null; outside production it is logged once per variable and parameter.

### Enhancing Context for Events

You can enhance the context that you'll provide in the events. You can also implement the `enhanceContext` method in the model to do this, which is often a better approach.

```php
ContextEnhancer::setEnhancers([
    'event' => function ($event) {
        return [
            'team' => $event->team,
            'teams_ids' => [$event->team_id],
        ];
    }
]);
```

or

```php
// RandomModel.php
public function enhanceContext()
{
    return [
        'team' => $this->team,
        'teams_ids' => [$this->team_id],
    ];
}
```

## Setting default communications for triggers

To set the default communications for each trigger, you can use the provided button on the list page. You need to configure the default communications for each trigger in the `resources\views\stubs\communication-templates` directory. The file structure should follow this format:

default-`{slugged-name-of-the-trigger}`-`{number-of-type-of-communications}`-`{locale-key}`.blade.php

For example: default-opened-reinscriptions-1-en.blade.php

The name of the trigger is given by $trigger::class.

Here's a breakdown of the numbering system for each type of communication:

- Email: 1
- SMS: 2
- Notification: 3
- Task: 4
- Push: 5

Make sure to update the appropriate file for each trigger and communication type.

The subject of a seeded template is, in order: a `default-{trigger}-{type}-subject-{locale}.blade.php` stub when one exists (a push title, for instance), the trigger's `getSubject()` when it declares one, then the trigger's `getName()`.

`php artisan communications:seed-templates` creates the groups for triggers that have none. To add a channel to groups that were seeded before that channel had stubs, pass it by name:

```bash
php artisan communications:seed-templates --add-channel=push
```

Only groups lacking that channel are touched, and a template an admin deleted is not brought back.

## Sending communications ways

### Email

We use the Laravel Mail facade to send emails.
You should change the file `communication-layout.blade.php` to your email layout.

### SMS

We use the vonage API to send SMS.

### Database

We use the Laravel Notification system to send notifications with some enhancements to manage them. Giving the possibility to provide some custom notifications handlers.

### Push

The package renders the notification and decides who gets it; your app delivers it. Nothing is sent, and the channel is not offered in the template editor, until you bind a sender:

```php
use Condoedge\Communications\Services\Push\PushMessage;
use Condoedge\Communications\Services\Push\PushSenderContract;

class ExpoPushSender implements PushSenderContract
{
    public function send(PushMessage $message): void
    {
        // $message->tokens, ->title, ->body, ->data, ->androidChannel
        // One message is one recipient on all of their devices. Throw to mark them FAILED.
    }
}

// In a service provider
$this->app->bind(PushSenderContract::class, ExpoPushSender::class);
```

Recipients implement `PushCommunicable::getPushTokens()`; one with no token is skipped as `no-push-device`.

The template's subject is the title and its content, flattened to plain text, the body. Where a tap leads comes from the `push_route` param, else from a `pushRoute(array $params): ?string` method on the trigger, which receives the per-recipient context. `push_channel` sets the Android notification channel. To change how a push is built, extend `DefaultLayoutPushCommunicable` and pass your class as the `layout` param, as for email and SMS.

While you roll the channel out, the editor shows it to super admins only (`kompo-communications.channels.restricted-editor`). Open it to every admin with the global config `communications_channels.push.public`. This restricts the editor only: a push template that exists is sent to everyone it targets.

### Extending sending ways

We don't have an easy way to do this. We'll need a refactor for do CommunicationType enum setteable from a config file. Now it's static.

We have an specific handler for each type of communications. Implementing a different way to send communications, and save them.
You should create a new handler and extends the `AbstractCommunicationHandler` class.

```php
class EmailCommunicationHandler extends AbstractCommunicationHandler
{
    public function communicableInterface()
    {
        return EmailCommunicable::class;
    }

    // NOTIFICATION

    /**
     * @param EmailCommunicable[] $communicables
     * @param mixed $params
     * @return void
     */
    public function notifyCommunicables(array $communicables, $params = [])
    {
        $layout = $params['layout'] ?? DefaultLayoutEmailCommunicable::class;
        
        $communicables = collect($communicables)->map(function($communicable) use ($layout, $params) {
            $params = ContextEnhancer::setCommunicable($communicable)->getEnhancedContext($params);

            Mail::to($communicable->getEmail())->send(new $layout($this->communication, $params));
        });
    }   
}
```
