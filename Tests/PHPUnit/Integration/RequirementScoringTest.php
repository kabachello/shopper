<?php
namespace kabachello\Shopper\Tests\PHPUnit\Integration;

use exface\Core\CommonLogic\Workbench;
use exface\Core\Factories\ActionFactory;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\TaskFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\DataSources\DataTransactionInterface;
use exface\Core\Interfaces\WorkbenchInterface;
use PHPUnit\Framework\TestCase;

/**
 * Exercises installed scoring, automatic assessment creation and user overrides.
 *
 * Requires a local Shopper installation. Fixtures use their own projects and are
 * explicitly removed, including on installations with nontransactional tables.
 * No AI requests or changes to existing projects are made.
 * Run explicitly with --testsuite integration; the default suite stays unit-only.
 */
class RequirementScoringTest extends TestCase
{
    private WorkbenchInterface $workbench;
    private DataTransactionInterface $transaction;
    private array $projectIds = [];

    /**
     * Starts a real Workbench and a fixture transaction.
     */
    protected function setUp() : void
    {
        $this->workbench = Workbench::startNewInstance(['DEBUG.PRETTIFY_ERRORS' => false]);
        $this->transaction = $this->workbench->data()->startTransaction();
    }

    /**
     * Removes all fixture records even when an assertion fails.
     */
    protected function tearDown() : void
    {
        try {
            if (isset($this->transaction) && $this->transaction->isOpen()) {
                $this->transaction->rollback();
            }
            if ($this->projectIds !== []) {
                foreach ([
                    'offer_requirement_score' => 'offer__project',
                    'offer_score' => 'offer__project',
                    'offer' => 'project',
                    'project_requirement' => 'project',
                    'project_criteria' => 'project',
                    'project' => 'id'
                ] as $object => $projectAttribute) {
                    $sheet = DataSheetFactory::createFromObjectIdOrAlias($this->workbench, 'kabachello.Shopper.' . $object);
                    $sheet->getFilters()->addConditionFromValueArray($projectAttribute, $this->projectIds);
                    $sheet->dataDelete();
                }
            }
        } finally {
            if (isset($this->workbench)) {
                $this->workbench->stop();
            }
        }
    }

    /**
     * Numeric lookups retain numeric comparisons without changing text lookups.
     */
    public function testNumericLookupSortingAndRangesPreserveTextValues() : void
    {
        $projectId = $this->create('project', ['name' => 'Numeric lookup test'])->getUidColumn()->getValue(0);
        $requirements = DataSheetFactory::createFromObjectIdOrAlias($this->workbench, 'kabachello.Shopper.project_requirement');
        foreach (['lookup_number' => 'Number', 'lookup_text' => 'Text'] as $alias => $type) {
            $requirements->addRow([
                'project' => $projectId, 'name' => $alias, 'alias' => $alias,
                'weight' => 0, 'data_type' => $type
            ]);
        }
        // Both definitions must exist before creation events load the offer model.
        $requirements->dataCreate(false, $this->transaction);
        $definitions = DataSheetFactory::createFromObjectIdOrAlias($this->workbench, 'kabachello.Shopper.project_requirement');
        $definitions->getColumns()->addMultiple(['alias', 'attribute_alias']);
        $definitions->getFilters()->addConditionFromString('project', $projectId, '==');
        $definitions->dataRead();
        $aliases = array_column($definitions->getRows(), 'attribute_alias', 'alias');
        $offerIds = [];
        foreach ([1.234, 20, 100] as $idx => $number) {
            $offerId = $this->create('offer', [
                'name' => 'Numeric lookup fixture', 'project' => $projectId
            ])->getUidColumn()->getValue(0);
            $offerIds[] = (string) $offerId;
            $scores = $this->readScores($offerId);
            foreach ($scores->getRows() as $rowIdx => $row) {
                $value = $row['project_requirement__alias'] === 'lookup_number' ? $number : ['3', '100', '20'][$idx];
                $scores->setCellValue('value', $rowIdx, (string) $value);
            }
            $scores->dataUpdate(false, $this->transaction);
        }
        $offers = DataSheetFactory::createFromObjectIdOrAlias($this->workbench, 'kabachello.Shopper.offer');
        $offers->getColumns()->addMultiple(['id', $aliases['lookup_number'], $aliases['lookup_text']]);
        $offers->getFilters()->addConditionFromString('project', $projectId, '==');
        $offers->getSorters()->addFromString($aliases['lookup_number'], 'ASC');
        $offers->dataRead();
        $this->assertSame([1.234, 20.0, 100.0], array_map('floatval', $offers->getColumnValues($aliases['lookup_number'])));
        $this->assertSame(['3', '100', '20'], $offers->getColumnValues($aliases['lookup_text']));

        $offers->getSorters()->removeAll();
        $offers->getSorters()->addFromString($aliases['lookup_text'], 'ASC');
        $offers->dataRead();
        $this->assertSame(['100', '20', '3'], $offers->getColumnValues($aliases['lookup_text']));
        $offers->getFilters()->addConditionFromString($aliases['lookup_number'], 20, '>');
        $offers->dataRead();
        $this->assertSame([$offerIds[2]], $offers->getColumnValues('id'));
    }

    /**
     * The reserved SQL column name must work for both creating and editing groups.
     */
    public function testRequirementGroupsCanBeCreatedAndUpdated() : void
    {
        $projectId = $this->create('project', ['name' => 'Requirement group test'])->getUidColumn()->getValue(0);
        $requirement = $this->create('project_requirement', [
            'project' => $projectId, 'name' => 'Group fixture', 'alias' => 'group_fixture',
            'data_type' => 'Text', 'weight' => 0, 'sorter' => 1, 'group' => 'Equipment'
        ]);
        $read = DataSheetFactory::createFromObject($requirement->getMetaObject());
        $read->getColumns()->addMultiple(['group', 'project', 'sorter']);
        $read->getFilters()->addConditionFromString('id', $requirement->getUidColumn()->getValue(0), '==');
        $read->dataRead();
        $read->setCellValue('group', 0, 'Comfort');
        $read->dataUpdate(false, $this->transaction);
        $read->dataRead();
        $this->assertSame('Comfort', $read->getCellValue('group', 0));
    }

    /**
     * Informational requirements have neither displayed scores nor override scores.
     */
    public function testUnrankedRequirementsHaveNoScores() : void
    {
        $projectId = $this->create('project', ['name' => 'Unranked scoring test'])->getUidColumn()->getValue(0);
        foreach (['informational' => 0, 'ranked' => 1] as $alias => $weight) {
            $this->create('project_requirement', [
                'project' => $projectId, 'name' => $alias, 'alias' => $alias,
                'weight' => $weight, 'data_type' => 'Text'
            ]);
        }
        $offerId = $this->create('offer', [
            'name' => 'Unranked scoring fixture', 'project' => $projectId
        ])->getUidColumn()->getValue(0);
        $scores = DataSheetFactory::createFromObjectIdOrAlias($this->workbench, 'kabachello.Shopper.offer_requirement_score');
        $scores->getColumns()->addMultiple(['score', 'score_effective', 'fulfilled_flag', 'value']);
        $scores->getFilters()->addConditionFromString('offer', $offerId, '==');
        $scores->getFilters()->addConditionFromString('project_requirement__alias', 'informational', '==');
        $scores->dataRead();
        $this->assertNull($scores->getCellValue('score_effective', 0));
        $input = $scores->extractSystemColumns();
        $input->getColumns()->addMultiple(['value', 'score', 'feedback']);
        $input->setCellValue('value', 0, '3003');
        $input->setCellValue('score', 0, 100);
        $input->setCellValue('feedback', 0, 'Confirmed manufacturer code');
        $action = ActionFactory::createFromString($this->workbench, 'kabachello.Shopper.OverrideRequirementScore');
        $action->setAutocommit(false);
        $action->handle(TaskFactory::createFromDataSheet($input), $this->transaction);
        $scores->dataRead();
        $this->assertSame('3003', $scores->getCellValue('value', 0));
        $this->assertNull($scores->getCellValue('score', 0));
        $this->assertNull($scores->getCellValue('score_effective', 0));
        $this->assertNull($scores->getCellValue('fulfilled_flag', 0));
        $this->assertSame(25.0, $this->readOfferScores($offerId)['score_requirements']);
    }

    /**
     * Checks the actual SQL aggregates, including missing and unranked requirements.
     */
    public function testWeightedScoresUnknownsAndCriticalFailure() : void
    {
        $project = $this->create('project', ['name' => 'Requirement scoring test']);
        $projectId = $project->getUidColumn()->getValue(0);
        $offer = $this->create('offer', ['name' => 'Requirement scoring fixture', 'project' => $projectId]);
        $offerId = $offer->getUidColumn()->getValue(0);
        $requirements = [];
        foreach (['low' => 1, 'medium' => 2, 'high' => 3, 'critical' => 4, 'informational' => 0] as $alias => $weight) {
            $requirements[$alias] = $this->create('project_requirement', [
                'project' => $projectId, 'name' => $alias, 'alias' => $alias,
                'weight' => $weight, 'data_type' => 'Boolean', 'condition' => '== 1'
            ])->getUidColumn()->getValue(0);
        }
        $scores = $this->readScores($offerId);
        $this->assertCount(5, $scores->getRows(), 'New requirements must appear on existing offers');
        $this->assertSame(25.0, $this->readOfferScores($offerId)['score_requirements']);
        foreach ($scores->getRows() as $idx => $row) {
            $scores->setCellValue('score', $idx, [
                'low' => 100, 'medium' => 50, 'high' => null, 'critical' => 100, 'informational' => 0
            ][$row['project_requirement__alias']]);
        }
        $scores->dataUpdate(false, $this->transaction);
        $criteriaId = $this->create('project_criteria', [
            'project' => $projectId, 'name' => 'Test criterion', 'weight' => 2
        ])->getUidColumn()->getValue(0);
        $this->create('offer_score', ['offer' => $offerId, 'criteria' => $criteriaId, 'score' => 80]);
        $actual = $this->readOfferScores($offerId);
        $this->assertSame(67.5, $actual['score_requirements'], '(100 + 2*50 + 3*25 + 4*100) / 10');
        $this->assertSame(80.0, $actual['score_criteria']);
        $this->assertSame(75.83, $actual['score_total']);

        $scores = $this->readScores($offerId);
        foreach ($scores->getRows() as $idx => $row) {
            if ($row['project_requirement__alias'] === 'critical') {
                $scores->setCellValue('score', $idx, 0);
            }
        }
        $scores->dataUpdate(false, $this->transaction);
        $actual = $this->readOfferScores($offerId);
        $this->assertSame(0.0, $actual['score_requirements']);
        $this->assertSame(53.33, $actual['score_total']);

        $secondOffer = $this->create('offer', ['name' => 'New offer fixture', 'project' => $projectId]);
        $this->assertCount(5, $this->readScores($secondOffer->getUidColumn()->getValue(0))->getRows());
    }

    /**
     * Runs the public override action and verifies persistence and the user marker.
     */
    public function testManualOverridePersistsFeedbackAndRecalculatesScore() : void
    {
        $projectId = $this->create('project', ['name' => 'Override test'])->getUidColumn()->getValue(0);
        $this->create('project_requirement', [
            'project' => $projectId, 'name' => 'Sensors', 'alias' => 'sensors',
            'weight' => 3, 'data_type' => 'Boolean', 'condition' => '== 1'
        ]);
        $offerId = $this->create('offer', [
            'name' => 'Override fixture', 'project' => $projectId
        ])->getUidColumn()->getValue(0);
        $scores = $this->readScores($offerId);
        $input = $scores->extractSystemColumns();
        $input->getColumns()->addMultiple(['value', 'score', 'feedback']);
        $input->setCellValue('value', 0, 'yes');
        $input->setCellValue('score', 0, 100);
        $input->setCellValue('feedback', 0, 'Confirmed with the dealer');
        $action = ActionFactory::createFromString($this->workbench, 'kabachello.Shopper.OverrideRequirementScore');
        $action->setAutocommit(false);
        $action->handle(TaskFactory::createFromDataSheet($input), $this->transaction);
        $saved = $this->readScores($offerId)->getRow(0);
        $this->assertSame('1', $saved['value']);
        $this->assertSame('Confirmed with the dealer', $saved['feedback']);
        $this->assertEquals(1, $saved['overridden_flag']);
        $this->assertSame(100.0, $this->readOfferScores($offerId)['score_requirements']);
    }

    /**
     * Requirement values remain readable, sortable and filterable as offer attributes.
     */
    public function testLookupAttributesReadFromAssessmentStorage() : void
    {
        $projectId = $this->create('project', ['name' => 'Lookup test'])->getUidColumn()->getValue(0);
        $requirement = $this->create('project_requirement', [
            'project' => $projectId, 'name' => 'Lookup fixture', 'alias' => 'lookup_fixture',
            'weight' => 0, 'data_type' => 'Text'
        ]);
        $definition = DataSheetFactory::createFromObject($requirement->getMetaObject());
        $definition->getColumns()->addFromExpression('attribute_alias');
        $definition->getFilters()->addConditionFromString('id', $requirement->getUidColumn()->getValue(0), '==');
        $definition->dataRead();
        $alias = $definition->getCellValue('attribute_alias', 0);
        $offerId = $this->create('offer', [
            'name' => 'Lookup fixture', 'project' => $projectId
        ])->getUidColumn()->getValue(0);
        $score = $this->readScores($offerId)->extractSystemColumns();
        $score->getColumns()->addFromExpression('value')->setValueOnAllRows('From assessment table');
        $score->dataUpdate(false, $this->transaction);
        $offers = DataSheetFactory::createFromObjectIdOrAlias($this->workbench, 'kabachello.Shopper.offer');
        $offers->getColumns()->addMultiple(['id', $alias]);
        $offers->getFilters()->addConditionFromString('id', $offerId, '==');
        $offers->getFilters()->addConditionFromString($alias, 'From assessment table', '==');
        $offers->getSorters()->addFromString($alias, 'ASC');
        $offers->dataRead();
        $this->assertSame('From assessment table', $offers->getCellValue($alias, 0));
    }

    /**
     * Creates an application-data fixture through the normal DataSheet lifecycle.
     *
     * @param string $object
     * @param array $row
     * @return DataSheetInterface
     */
    private function create(string $object, array $row) : DataSheetInterface
    {
        $sheet = DataSheetFactory::createFromObjectIdOrAlias($this->workbench, 'kabachello.Shopper.' . $object);
        $sheet->addRow($row);
        $sheet->dataCreate(false, $this->transaction);
        if ($object === 'project') {
            $this->projectIds[] = $sheet->getUidColumn()->getValue(0);
        }
        return $sheet;
    }

    /**
     * Reads persisted assessments with their original concurrency timestamps.
     *
     * @param mixed $offerId
     * @return DataSheetInterface
     */
    private function readScores($offerId) : DataSheetInterface
    {
        $sheet = DataSheetFactory::createFromObjectIdOrAlias($this->workbench, 'kabachello.Shopper.offer_requirement_score');
        $sheet->getColumns()->addFromSystemAttributes();
        $sheet->getColumns()->addMultiple(['project_requirement__alias', 'value', 'score', 'feedback', 'overridden_flag']);
        $sheet->getFilters()->addConditionFromString('offer', $offerId, '==');
        $sheet->dataRead();
        return $sheet;
    }

    /**
     * Reads the real calculated attributes rather than duplicating their formula.
     *
     * @param mixed $offerId
     * @return array<string, float|null>
     */
    private function readOfferScores($offerId) : array
    {
        $sheet = DataSheetFactory::createFromObjectIdOrAlias($this->workbench, 'kabachello.Shopper.offer');
        $sheet->getColumns()->addMultiple(['score_requirements', 'score_criteria', 'score_total']);
        $sheet->getFilters()->addConditionFromString('id', $offerId, '==');
        $sheet->dataRead();
        return array_map(static fn($value) => $value === null ? null : (float) $value, $sheet->getRow(0));
    }
}
