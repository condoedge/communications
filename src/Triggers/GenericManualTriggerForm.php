<?php

namespace Condoedge\Communications\Triggers;

use Condoedge\Communications\Audiences\Audience;
use Condoedge\Communications\Audiences\AudienceContext;
use Condoedge\Communications\Audiences\Audiences;
use Condoedge\Communications\Audiences\ModelAudience;
use Condoedge\Communications\Models\CommunicationTemplateGroup;
use Condoedge\Communications\Models\ComposedMessage;
use Condoedge\Communications\Services\CommunicationHandlers\Contracts\Communicable;
use Illuminate\Support\Collection;
use Kompo\Auth\Facades\TeamModel;
use Kompo\Modal;

class GenericManualTriggerForm extends Modal
{
    protected $_Title = 'communications.send-manual-communication';

    protected $communicationId;
    protected $teamId;

    public $nestedFields = true;

    public function created()
    {
        $this->communicationId = $this->prop('communication_id');
        $this->teamId = $this->prop('team_id') ?: currentTeamId();
    }

    public function handle()
    {
        // The select's options are a display filter, not a control: both ids arrive raw on submit.
        $group = $this->authorizedGroup(request('communication_id'));

        $communicablesIds = request('communicables_ids');

        if (collect($communicablesIds)->some(function ($id) {
            return $id == 'all';
        })) {
            $communicablesIds = 'all';
        }

        event(new ManualTrigger([$group->id], $this->audience()->key(), $communicablesIds));
    }

    public function body()
    {
        return _Rows(
            _Select('communications.select-communication')->name('communication_id')
                ->searchOptions(0, 'searchManualCommunications', 'retrieveCommunication')
                ->default($this->communicationId),

            _Select('communications.select-communicable-type')->name('audience_key')
                ->selfGet('selectCommunicables')->inPanel('communicables-select')
                ->options($this->audiences()->map->label()),

            _Panel()->id('communicables-select'),

            _SubmitButton('communications.send')->alert('communications.sent')->closeModal(),
        );
    }

    public function footer()
    {
        return null;
    }

    public function selectCommunicables()
    {
        return _MultiSelect('communications.select-communicables')->name(name: 'communicables_ids')
            ->searchOptions(3, 'searchCommunicables')
            ->ajaxPayload(['audience_key' => request('audience_key')]);
    }

    public function searchCommunicables($search)
    {
        $communicables = $this->audience()->recipientModel()::search($search)->get();

        return ['all' => __('communications.everyone')] + $communicables->mapWithKeys(fn($c) => [
            $c->id => $c->label()
        ])->toArray();
    }

    public function retrieveCommunication($id)
    {
        $communication = ComposedMessage::manualForTeam($this->teamId)->find($id);

        if (!$communication) {
            return [];
        }

        return [
            $communication->id => $communication->title
        ];
    }

    public function searchManualCommunications($search)
    {
        $communications = ComposedMessage::manualForTeam($this->teamId)
            ->where('title', 'like', "%$search%")->get();

        return $communications->pluck('title', 'id');
    }

    /** The group must be one the current team owns — the model carries no team global scope. */
    protected function authorizedGroup($id): CommunicationTemplateGroup
    {
        return ComposedMessage::manualForTeam($this->teamId)->findOrFail($id);
    }

    /** A raw value from the request is not an audience; only the offered ones are. */
    protected function audience(): Audience
    {
        $audience = $this->audiences()->get(request('audience_key'));

        abort_unless($audience, 403);

        return $audience;
    }

    /** @return Collection<int|string, ModelAudience> only these read filters['ids'] as the people picked; another audience could send to everyone */
    protected function audiences(): Collection
    {
        $offered = Audiences::offeredFor(new AudienceContext(subject: TeamModel::asSystemOperation()->findOrFail($this->teamId)))
            ->whereInstanceOf(ModelAudience::class);

        return $offered->isNotEmpty() ? $offered : $this->previousReleaseAudiences();
    }

    /** Until a host registers its manual audiences: the models of communicable-types, else every Communicable in app/Models. */
    protected function previousReleaseAudiences(): Collection
    {
        $labelKeys = config('kompo-communications.communicable-types')
            ? collect(config('kompo-communications.communicable-types'))->flip()
            : $this->communicablesFromAllProject();

        return $labelKeys->mapWithKeys(fn ($labelKey, $class) => [$class => new ModelAudience($class, $class, $labelKey)]);
    }

    protected function communicablesFromAllProject(): Collection
    {
        $directory = app_path('Models');
        self::loadDirectoryFiles($directory);

        return collect(get_declared_classes())
            ->filter(function ($class) use ($directory) {
                $reflectionClass = new \ReflectionClass($class);

                // Other Communicables already loaded, such as the package's own, are not models to pick from.
                return !$reflectionClass->isAbstract() && in_array(Communicable::class, class_implements($class))
                    && str_starts_with((string) $reflectionClass->getFileName(), realpath($directory));
            })
            ->unique(fn($class) => (new $class)->getTable())
            ->mapWithKeys(fn($class) => [$class => 'communicable.' . (new $class)->getTable()]);
    }

    protected function loadDirectoryFiles($directory)
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory));
        $phpFiles = new \RegexIterator($files, '/\.php$/');

        foreach ($phpFiles as $file) {
            try {
                require_once $file->getRealPath();
            } catch (\Throwable $e) {
                continue;
            }
        }
    }

    public function rules()
    {
        return [
            'communication_id' => 'required',
            'audience_key' => 'required',
            'communicables_ids' => 'required',
        ];
    }
}
