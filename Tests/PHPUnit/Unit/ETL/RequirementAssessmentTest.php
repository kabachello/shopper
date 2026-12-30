<?php
namespace kabachello\Shopper\Tests\PHPUnit\Unit\ETL;

use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\UnexpectedValueException;
use kabachello\Shopper\Common\ETL\AbstractAiStep;
use kabachello\Shopper\Common\RequirementAssessment;
use PHPUnit\Framework\TestCase;

/**
 * Regression coverage for partial fulfilment, unknowns and authoritative overrides.
 */
class RequirementAssessmentTest extends TestCase
{
    /**
     * Stored decimal points are not German thousands separators on re-enrichment.
     */
    public function testRestoresCanonicalValuesWithoutLocalizedReparsing() : void
    {
        new Workbench();
        foreach ([1.234, 0.001, -1.234] as $value) {
            $assessment = RequirementAssessment::mergeAgentResult([], $value, 50, null);
            $this->assertSame($value, RequirementAssessment::restoreValue('Number', $assessment['value']));
        }
        $this->assertFalse(RequirementAssessment::restoreValue('Boolean', '0'));
        $this->assertSame('null', RequirementAssessment::restoreValue('Text', 'null'));
        $this->assertNull(RequirementAssessment::restoreValue('Number', null));
    }

    /**
     * Canonical input remains stable when users save an existing numeric value.
     */
    public function testCanonicalDecimalInputDoesNotBecomeThousands() : void
    {
        foreach (['1.234' => 1.234, '0.001' => 0.001, '-1.234' => -1.234] as $input => $expected) {
            $this->assertSame($expected, AbstractAiStep::castRequirementValue('Number', $input));
        }
    }

    /**
     * Partial fulfilment must retain the actual value and its important side note.
     */
    public function testStoresPartialFulfilmentAndFalseValues() : void
    {
        $result = RequirementAssessment::mergeAgentResult([], false, 50, ' Rear sensors only ');
        $this->assertSame('0', $result['value']);
        $this->assertSame(50.0, $result['score']);
        $this->assertSame('Rear sensors only', $result['comment']);
        $this->assertSame('0', RequirementAssessment::stringifyValue(0));
        $this->assertSame('1', RequirementAssessment::stringifyValue(true));
    }

    /**
     * Unknown is not a fabricated percentage and cannot erase previously known facts.
     */
    public function testUnknownDoesNotEraseKnownAssessments() : void
    {
        $known = ['value' => '0', 'score' => 0, 'comment' => 'Explicitly absent'];
        $this->assertSame($known, RequirementAssessment::mergeAgentResult($known, null, null, null));
        $unknown = RequirementAssessment::mergeAgentResult([], null, null, 'Ask the dealer');
        $this->assertNull($unknown['score']);
        $this->assertArrayNotHasKey('value', $unknown);
    }

    /**
     * Enrichment cannot overwrite values or scores confirmed by a user.
     */
    public function testPreservesManualOverrideIncludingFeedback() : void
    {
        $manual = ['value' => '1', 'score' => 100, 'feedback' => 'Confirmed by dealer', 'comment' => 'Old AI note'];
        $this->assertSame($manual, RequirementAssessment::mergeAgentResult($manual, false, 0, 'Not in ad'));
    }

    /**
     * A changed value cannot retain an obsolete fulfilment percentage or comment.
     */
    public function testChangedValueResetsUnassessedFulfilment() : void
    {
        $result = RequirementAssessment::mergeAgentResult(['value' => '100', 'score' => 100, 'comment' => 'Old'], 120, null, null);
        $this->assertSame('120', $result['value']);
        $this->assertNull($result['score']);
        $this->assertNull($result['comment']);
    }

    /**
     * Out-of-range and malformed AI scores must fail rather than be clamped.
     */
    public function testRejectsInvalidPercentage() : void
    {
        $this->expectException(UnexpectedValueException::class);
        RequirementAssessment::parseScore(100.01);
    }

    /**
     * Text that is not a percentage must not become a zero score.
     */
    public function testRejectsMalformedPercentage() : void
    {
        $this->expectException(UnexpectedValueException::class);
        RequirementAssessment::parseScore('unknown');
    }

    /**
     * Whitespace is not sufficient justification for a manual override.
     */
    public function testRequiresMeaningfulFeedback() : void
    {
        $this->expectException(UnexpectedValueException::class);
        RequirementAssessment::requireFeedback(" \n ");
    }
}
