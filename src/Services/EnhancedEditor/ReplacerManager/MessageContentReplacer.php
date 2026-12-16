<?php

namespace Condoedge\Communications\Services\EnhancedEditor\ReplacerManager;

use Condoedge\Communications\Facades\Variables;
use Condoedge\Communications\Models\CommunicationType;
use Condoedge\Communications\Services\EnhancedEditor\ReplacerManager\Contracts\MentionParserInterface;
use Illuminate\Support\Facades\Log;
use ReflectionFunction;

/**
 * Class MessageContentReplacer
 *
 * This class is responsible for replacing content in texts.
 */
class MessageContentReplacer
{
	protected $context = [];	
	protected $handlers = [];
    protected $postProcessors = [];
    protected $parsers = [];
    protected $previousParsers = [];
    protected $currentUsageCount = 0;
    protected $maxUsages = 0;

	protected string $text;

    // SETTERS

    /**
     * Set the value of the text to be parsed
     * @param string $text
     * @return static
     */
	public function setText(?string $text)
	{
		$this->text = $text ?? '';

		return $this;
	}

    /**
     * An asociative array with the context to be injected in the text
     *
     * This REPLACES the context rather than merging into it. The replacer is a singleton shared by
     * every recipient of a sending, so accumulating would carry one recipient's values into the
     * next and render their data into someone else's message. Every caller passes the full context
     * it wants applied.
     *
     * @param array<string,mixed> $context
     * @return static
     */
    public function injectContext($context)
	{
		$this->context = $context;

		return $this;
	}

    /**
     * Set the handlers to be used to replace the vars inserted in the text
     * 
     * The concept is to have a handler for each var that will be replaced in the text. The handler will be called with the context and the type of the communication
     * The arguments of the handler will be resolved using reflection to get the parameters names. So you should use the name of the context keys to get the values, or use the type to get the communication type
	 * The handler is not needed if you're using the automatic handling in the variables (fourth parameter of the variable)
     * 
	 * @param array<string, callable> $handlers An associative array with the handlers to be used. The key should be the id of the variable and the value the handler
	 * @return static
     * 
     * @example
     * $handlers = [
     *      This'll be resolved passing the $event parameter with the value of the context key 'event' and the $type parameter with the communication type
     *      'evt_name' => function ($event, $type) {
     *          return $event->name;
     *      },
     *      'team' => function ($team, $context)
     * ]
	 */
	public function setHandlers(array $handlers)
	{
		$this->handlers = $handlers;

        return $this;
	}

    /**
     * Register handlers beside those already set, a later one replacing an earlier one of the same variable id.
     * @param array<string, callable> $handlers
     * @return static
     */
    public function addHandlers(array $handlers)
    {
        $this->handlers = array_replace($this->handlers, $handlers);

        return $this;
    }

    /** The handlers actually registered, keyed by variable id. */
    public function getHandlers(): array
    {
        return $this->handlers;
    }

    /**
     * A generic enhancer to be used to post process the result of the handlers. It will be applied in the order they were set
     * The specific case because i created this was to parse mail elements in the handlers
     * @param array $postProcessors
     * @return static
     */
    public function setPostProcessors(array $postProcessors)
    {
        $this->postProcessors = array_merge($this->postProcessors, $postProcessors);

        return $this;
    }

    /**
     * Set parsers, replacing existing ones
     * @param array<MentionParserInterface> $parsers
     * @param int $uses Number of uses before reverting to previous parsers (0 = permanent)
     * @return static
     */
    public function setParsers(array $parsers, int $uses = 0)
    {
        if ($uses > 0) {
            $this->previousParsers = $this->parsers;
            $this->maxUsages = $uses;
            $this->currentUsageCount = 0;
        }
        
        $this->parsers = $parsers;
        return $this;
    }

    /**
     * Add parsers to existing ones
     * @param array<MentionParserInterface> $parsers
     * @param int $uses Number of uses before reverting (0 = permanent)
     * @return static
     */
    public function addParsers(array $parsers, int $uses = 0)
    {
        if ($uses > 0) {
            $this->previousParsers = $this->parsers;
            $this->maxUsages = $uses;
            $this->currentUsageCount = 0;
        }

        $this->parsers = array_merge($this->parsers, $parsers);
        return $this;
    }

	/**
	 * Convert the text to the parsed version. Replacing the mentions with the values extracted from the context using the handlers
	 * @param CommunicationType $type
	 * @return mixed
	 */
	public function replace(?CommunicationType $type = null)
    {
        return executeInBypassContext(fn () => $this->replaceInBypassContext($type));
    }

    protected function replaceInBypassContext(?CommunicationType $type = null)
    {
        $parsedText = $this->text;

        try {
            collect(Variables::getFlatRawVariables())->each(function ($vars) use ($type, &$parsedText) {
                $this->processVariable($vars, $type, parsedText: $parsedText);
            });
        } catch (\Exception $e) {
            Log::error("Error processing variables in MessageContentReplacer: " . $e->getMessage());

            throw new \RuntimeException("Failed to process variables in the text.");
        }

        $this->checkUsageLimit();

        return $parsedText;
    }

    /**
     * Replacing a variable in the text if exists with the value extracted from the context using the handler
     * @param array<{string, string, string, bool}> $var An array with the id, name, classes and automaticHandling of the variable
     * @param CommunicationType $type The type of the communication to be used in the handler
     * @param mixed $parsedText The reference to the text to be parsed
     * @return void
     */
    protected function processVariable($var, $type, &$parsedText)
    {
        [$id, $name, $classes, $automaticHandling] = $var;

        foreach ($this->parsers as $parser) {
            $exists = $parser->matchesMention($parsedText, $id);

            if ($exists !== false) {
                $handler = $this->handlers[$id] ?? null;
                if ($handler) {
                    $args = $this->getHandlerArguments($handler, $type);
                    $parsedText = $parser->replaceMention($parsedText, $id, $this->handlerCalling($handler, $args, $id));
                } else if ($automaticHandling) {
                    $parsedText = $this->handleAutomaticReplacement($id, $parsedText, $parser);
                }
            }
        }
    }

    /** A handler that throws renders as an empty block, so the rest of the message still goes out. */
    protected function handlerCalling($handler, $args, ?string $varId = null)
    {
        try {
            $result = $handler(...$args);
        } catch (\Throwable $e) {
            Log::error("Variable handler failed in MessageContentReplacer; rendered empty: {$e->getMessage()}", [
                'variable' => $varId,
                'trigger' => $this->context['trigger'] ?? null,
                'context_keys' => array_keys($this->context),
                'exception' => $e,
            ]);

            return '';
        }

        foreach ($this->postProcessors as $processor) {
            $result = $processor($result);
        }

        return $result;
    }

    /**
     * Get the arguments to be passed to the handler using reflection to get the parameters names
     * @param callable $handler
     * @param ?CommunicationType $type
     * @return array
     */
    protected function getHandlerArguments($handler, $type)
    {
        $context = $this->context;
        // A handler may read the whole text it is replaced in, as written: a block placed elsewhere in it, for instance.
        $text = $this->text;

        $reflection = new ReflectionFunction($handler);
        $parameters = $reflection->getParameters();
        $args = [];

        foreach ($parameters as $parameter) {
            $parameterName = $parameter->getName();

            $arg = null;

            if ($parameterName == 'type' || $parameterName == 'context' || $parameterName == 'text') {
                $arg = $$parameterName;
            } else if (array_key_exists($parameterName, $this->context)) {
                $arg = $this->context[$parameterName];
            }

            $args[] = $arg;
        }

        return $args;
    }

    /**
     * Handle the automatic replacement of a variable in the text. Using {modelName}.{attribute} to get the value from the context
     * @param mixed $id
     * @param mixed $parsedText
     * @return mixed
     */
    protected function handleAutomaticReplacement($id, $parsedText, $parser)
    {
        $parts = explode('.', $id);
        $modelName = $parts[0];
        $attributes = array_slice($parts, 1);
        $replaceWith = '';

        if (!isset($this->context[$modelName])) {
            Log::warning("Model $modelName not found in context for automatic replacement of variable $id.");

            return $parsedText; // If the model is not in the context, skip replacement
        }

        $replaceValue = $this->context[$modelName];

        while (!empty($attributes) && !is_null($replaceValue)) {
            $attribute = array_shift($attributes);

            if (method_exists($replaceValue, $attribute)) {
                $replaceValue = $replaceValue->$attribute();
            } elseif (property_exists($replaceValue ?? new \stdClass, $attribute) || method_exists($replaceValue ?? new \stdClass, 'getAttribute')) {
                $replaceValue = $replaceValue?->$attribute;
            }

            // If the part was a relationship it will catch the method so we must ensure we retrieve what a getAttribute would do
            if ($replaceValue instanceof \Illuminate\Database\Eloquent\Relations\Relation) {
                $isNextPartAPosition = is_numeric($attribute[0] ?? null);

                // If it's a position we just remove it since we handle it here
                if ($isNextPartAPosition) {
                    array_shift($attributes);
                }

                $replaceValue = $isNextPartAPosition ? $replaceValue->get($attribute[0]) : $replaceValue->first();
            } 
        }

        $replaceWith = $replaceValue;

        if ($replaceWith instanceof \Closure) {
            $args = $this->getHandlerArguments($replaceWith, null);

            $replaceWith = $replaceWith(...$args);
        }

        // We still replace it but by a placeholder to not leave an empty var
        if (!$this->isRenderable($replaceWith)) {
            Log::warning("Variable $id resolved to a non-renderable value;", [
                'type' => get_debug_type($replaceWith),
            ]);

            $replaceWith = __('translate.unknown-value');
        }

        return $parser->replaceMention($parsedText, $id, (string) $replaceWith);
    }

    /** Can this value be cast to string without throwing? */
    protected function isRenderable($value): bool
    {
        return $value === null
            || is_scalar($value)
            || $value instanceof \Stringable
            || (is_object($value) && method_exists($value, '__toString'));
    }

    /**
     * Check usage limit and revert to previous parsers if needed
     */
    protected function checkUsageLimit()
    {
        if ($this->maxUsages > 0) {
            $this->currentUsageCount++;
            
            if ($this->currentUsageCount >= $this->maxUsages) {
                $this->parsers = $this->previousParsers;
                $this->previousParsers = [];
                $this->maxUsages = 0;
                $this->currentUsageCount = 0;
            }
        }
    }

    /**
     * Wrap every variable mention in $html with a subtle preview tint. Each registered parser
     * decorates its own mention format, so the visual layer never needs to know how a mention is
     * represented — it just asks for the highlighted HTML.
     */
    public function highlightMentions(string $html): string
    {
        foreach ($this->parsers as $parser) {
            $html = $parser->highlightMentions($html);
        }

        return $html;
    }

    public function getVarBuilt($varId, ?string $parserName = null)
    {
        if ($parserName) {
            $parser = collect($this->parsers)->first(function ($p) use ($parserName) {
                return $p->getName() === $parserName;
            });
            
            if ($parser) {
                return $parser->buildVar($varId);
            }
        }

        foreach ($this->parsers as $parser) {
            $result = $parser->buildVar($varId);
            if (!empty($result)) {
                return $result;
            }
        }

        return '';
    }
}
