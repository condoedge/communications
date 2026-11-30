<?php

namespace Condoedge\Communications\Tests\Unit\Scheduling;

use Condoedge\Communications\Models\CommunicationCategory;
use Condoedge\Communications\Scheduling\EventSendMode;
use Condoedge\Communications\Scheduling\SendMode;
use Condoedge\Communications\Scheduling\SendModes;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\TestCase;

class SendModesTest extends TestCase
{
    protected ?Container $previous;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previous = Container::getInstance();

        $container = new Container();
        $container->instance('config', new Repository(['kompo-communications' => ['send_modes' => [
            3 => SendModesTestByHand::class,
            1 => SendModesTestOnAnEvent::class,
        ]]]));
        Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);

        parent::tearDown();
    }

    public function test_a_stored_value_finds_its_mode_as_an_int_or_a_string(): void
    {
        $this->assertInstanceOf(SendModesTestByHand::class, SendModes::for(3));
        $this->assertSame(SendModes::for(3), SendModes::for('3'));
    }

    public function test_all_keeps_the_registered_order_and_keys(): void
    {
        $this->assertSame([3, 1], SendModes::all()->keys()->all());
    }

    public function test_keys_where_gives_the_stored_values_of_the_modes_that_pass(): void
    {
        $this->assertSame([3], SendModes::keysWhere(fn (SendMode $mode) => $mode->canBeSentByHand()));
    }

    public function test_an_unknown_or_empty_value_is_an_error(): void
    {
        foreach ([999, null] as $key) {
            try {
                SendModes::for($key);
                $this->fail("No error for '{$key}'.");
            } catch (\OutOfBoundsException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}

class SendModesTestOnAnEvent extends EventSendMode
{
    public function key(): int { return 1; }
    public function label(?Model $subject = null): string { return 'on an event'; }
    public function category(): CommunicationCategory { return CommunicationCategory::NOTIFICATION; }
}

class SendModesTestByHand extends SendModesTestOnAnEvent
{
    public function key(): int { return 3; }
    public function canBeSentByHand(): bool { return true; }
}
