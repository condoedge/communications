<?php

namespace Condoedge\Communications\Tests\Unit\Audiences;

use Condoedge\Communications\Audiences\Audience;
use Condoedge\Communications\Audiences\AudienceContext;
use Condoedge\Communications\Audiences\Audiences;
use Condoedge\Communications\Audiences\ModelAudience;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

class AudiencesTest extends TestCase
{
    protected ?Container $previous;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previous = Container::getInstance();

        $container = new Container();
        $container->instance('config', new Repository(['kompo-communications' => ['audiences' => [
            7 => AudiencesTestOffered::class,
            2 => AudiencesTestNotOffered::class,
            'manual.donors' => [ModelAudience::class, AudiencesTestDonor::class, 'manual.donors-label'],
        ]]]));
        Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);

        parent::tearDown();
    }

    public function test_an_audience_is_found_by_the_value_stored_for_it(): void
    {
        $this->assertInstanceOf(AudiencesTestOffered::class, Audiences::for(7));
        $this->assertInstanceOf(AudiencesTestOffered::class, Audiences::for('7'));
    }

    public function test_an_unknown_or_missing_value_has_no_audience(): void
    {
        foreach ([8, null] as $key) {
            try {
                Audiences::for($key);
                $this->fail("An audience was found for '{$key}'.");
            } catch (\OutOfBoundsException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_all_keeps_the_registered_order_and_keys(): void
    {
        $this->assertSame([7, 2, 'manual.donors'], Audiences::all()->keys()->all());
    }

    public function test_an_array_entry_is_built_with_its_key_then_its_arguments(): void
    {
        $audience = Audiences::for('manual.donors');

        $this->assertInstanceOf(ModelAudience::class, $audience);
        $this->assertSame('manual.donors', $audience->key());
        $this->assertSame(AudiencesTestDonor::class, $audience->recipientModel());
    }

    public function test_only_the_audiences_offered_for_the_context_are_offered(): void
    {
        $this->assertSame([7], Audiences::offeredFor(new AudienceContext())->keys()->all());
    }

    public function test_keys_where_returns_the_stored_values_that_pass(): void
    {
        $this->assertSame([2], Audiences::keysWhere(fn (Audience $audience) => $audience instanceof AudiencesTestNotOffered));
    }
}

class AudiencesTestDonor
{
}

abstract class AudiencesTestAudience implements Audience
{
    public function label(): string
    {
        return static::class;
    }

    public function recipientModel(): string
    {
        return \stdClass::class;
    }

    public function recipients(AudienceContext $context): Collection
    {
        return collect();
    }
}

class AudiencesTestOffered extends AudiencesTestAudience
{
    public function key(): int|string
    {
        return 7;
    }

    public function offeredFor(AudienceContext $context): bool
    {
        return true;
    }
}

class AudiencesTestNotOffered extends AudiencesTestAudience
{
    public function key(): int|string
    {
        return 2;
    }

    public function offeredFor(AudienceContext $context): bool
    {
        return false;
    }
}
