<?php

namespace Condoedge\Communications\Tests\Unit;

use Condoedge\Communications\Services\EnhancedEditor\ReplacerManager\VariablesManager\VariablesManager;
use PHPUnit\Framework\TestCase;

class VariablesManagerSearchTest extends TestCase
{
    public function test_a_search_reads_the_variables_registered_since_the_last_one_and_keeps_the_first_of_an_id()
    {
        $manager = (new VariablesManager())->setVariables(['people' => [['name', 'Name', '', false]]]);

        $this->assertNull($manager->searchVarById('city'));

        $manager->setVariables(['places' => [['city', 'City', '', false], ['name', 'Place name', '', false]]], 'places');

        $this->assertSame(['city', 'City', '', false], $manager->searchVarById('city'));
        $this->assertSame(['name', 'Name', '', false], $manager->searchVarById('name'));
    }
}
