<?php
namespace kabachello\Shopper\Tests\PHPUnit\Unit\ETL;

use exface\Core\CommonLogic\Workbench;
use kabachello\Shopper\Common\ETL\AbstractAiStep;
use kabachello\Shopper\ETLPrototypes\OfferConstruction;
use PHPUnit\Framework\TestCase;

/**
 * Pure helpers of the offer ETL steps: casting of AI answers and naming of offers
 */
class OfferEtlHelpersTest extends TestCase
{
    public function testCastRequirementValueToNumbers() : void
    {
        $this->assertSame(131, AbstractAiStep::castRequirementValue('Integer', '131 PS'));
        $this->assertSame(78000, AbstractAiStep::castRequirementValue('Integer', '78.000 km'));
        $this->assertSame(78000, AbstractAiStep::castRequirementValue('Integer', 78000));
        $this->assertSame(5.4, AbstractAiStep::castRequirementValue('Number', '5,4 l/100km'));
        $this->assertSame(1234.5, AbstractAiStep::castRequirementValue('Number', '1.234,5'));
        $this->assertSame(6.1, AbstractAiStep::castRequirementValue('Number', 6.1));
        $this->assertNull(AbstractAiStep::castRequirementValue('Integer', 'viele'));
    }
    
    public function testCastRequirementValueToBoolean() : void
    {
        // BooleanDataType relies on constants defined by the workbench
        new Workbench();
        $this->assertTrue(AbstractAiStep::castRequirementValue('Boolean', true));
        $this->assertTrue(AbstractAiStep::castRequirementValue('Boolean', 'ja'));
        $this->assertTrue(AbstractAiStep::castRequirementValue('Boolean', 'true'));
        $this->assertFalse(AbstractAiStep::castRequirementValue('Boolean', 'nein'));
        $this->assertFalse(AbstractAiStep::castRequirementValue('Boolean', false));
        $this->assertNull(AbstractAiStep::castRequirementValue('Boolean', 'teilweise'), 'Unrecognized texts must remain unknown');
        $this->assertNull(AbstractAiStep::castRequirementValue('Boolean', 'nur hinten'));
    }
    
    public function testCastRequirementValueTreatsUnknownsAsNull() : void
    {
        foreach ([null, '', '  ', 'null', 'unknown', 'unbekannt', 'n/a', '-'] as $value) {
            $this->assertNull(AbstractAiStep::castRequirementValue('Text', $value), var_export($value, true) . ' must be NULL');
        }
        $this->assertSame('Diesel', AbstractAiStep::castRequirementValue('Text', ' Diesel '));
        $this->assertSame('3003', AbstractAiStep::castRequirementValue('Text', 3003));
    }
    
    public function testBuildOfferNameFallsBackToDescriptionUrlAndId() : void
    {
        $this->assertSame('Peugeot 5008', OfferConstruction::buildOfferName(['title' => ' Peugeot  5008 ', 'description' => 'Text']));
        $this->assertSame(str_repeat('a', 100), OfferConstruction::buildOfferName(['title' => '', 'description' => str_repeat('a', 150)]));
        $this->assertSame('https://suchen.mobile.de/x?id=1', OfferConstruction::buildOfferName(['title' => null, 'description' => '', 'url' => 'https://suchen.mobile.de/x?id=1']));
        $this->assertSame('Shop offer 7', OfferConstruction::buildOfferName(['id' => 7]));
    }
}
