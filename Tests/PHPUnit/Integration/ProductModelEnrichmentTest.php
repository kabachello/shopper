<?php
namespace kabachello\Shopper\Tests\PHPUnit\Integration;

use axenox\GenAI\AI\Agents\GenericAssistant;
use axenox\GenAI\Common\AiPrompt;
use axenox\GenAI\Common\Selectors\AiAgentSelector;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\DataSources\DataTransactionInterface;
use exface\Core\Interfaces\WorkbenchInterface;
use GuzzleHttp\Psr7\ServerRequest;
use kabachello\Shopper\ETLPrototypes\OfferAiEnrichment;
use PHPUnit\Framework\TestCase;

/**
 * Category context and revision persistence in a local Shopper installation.
 *
 * Uses isolated fixtures with explicit cleanup for nontransactional tables too.
 * Renders instructions without calling an AI provider or altering agent metadata.
 */
class ProductModelEnrichmentTest extends TestCase
{
    private WorkbenchInterface $workbench;
    private DataTransactionInterface $transaction;
    private array $fixtures = [];

    /**
     * {@inheritDoc}
     * @see TestCase::setUp()
     */
    protected function setUp() : void
    {
        $this->workbench = Workbench::startNewInstance(['DEBUG.PRETTIFY_ERRORS' => false]);
        $this->transaction = $this->workbench->data()->startTransaction();
    }

    /**
     * {@inheritDoc}
     * @see TestCase::tearDown()
     */
    protected function tearDown() : void
    {
        try {
            if (isset($this->transaction) && $this->transaction->isOpen()) {
                $this->transaction->rollback();
            }
            if (isset($this->fixtures['project'])) {
                $models = DataSheetFactory::createFromObjectIdOrAlias($this->workbench, 'kabachello.Shopper.product_model');
                $models->getFilters()->addConditionFromValueArray('project', $this->fixtures['project']);
                $models->dataDelete();
            }
            foreach (['project', 'product_category'] as $object) {
                if (! empty($this->fixtures[$object])) {
                    $sheet = DataSheetFactory::createFromObjectIdOrAlias($this->workbench, 'kabachello.Shopper.' . $object);
                    $sheet->getFilters()->addConditionFromValueArray('id', $this->fixtures[$object]);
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
     * Contextual filters isolate categories; a missing category cannot read arbitrary instructions.
     */
    public function testCategoryConceptIsScopedToProjectContext() : void
    {
        $firstId = $this->create('product_category', [
            'name' => 'First fixture', 'offer_enrichment_instructions' => 'First category revision rules.'
        ])->getUidColumn()->getValue(0);
        $secondId = $this->create('product_category', [
            'name' => 'Second fixture', 'offer_enrichment_instructions' => 'Second category revision rules.'
        ])->getUidColumn()->getValue(0);
        foreach ([$firstId, $secondId, 0] as $categoryId) {
            $input = DataSheetFactory::createFromObjectIdOrAlias($this->workbench, 'kabachello.Shopper.project');
            $input->addRow(['product_category' => $categoryId]);
            $prompt = new AiPrompt($this->workbench, null, new ServerRequest('POST', '/'));
            $prompt->setInputData($input);
            $agent = new GenericAssistant(new AiAgentSelector($this->workbench, GenericAssistant::class));
            $agent->importUxonObject(new UxonObject([
                'instructions' => 'Category: [#category_offer_enrichment#]',
                'concepts' => [
                    'category_offer_enrichment' => [
                        'alias' => 'axenox.GenAI.DataPrintoutConcept',
                        'data_sheet' => [
                            'object_alias' => 'kabachello.Shopper.product_category',
                            'columns' => [['attribute_alias' => 'offer_enrichment_instructions']],
                            'filters' => [
                                'operator' => 'AND',
                                'conditions' => [[
                                    'expression' => 'id', 'comparator' => '==',
                                    'value' => '[#~input:product_category#]'
                                ]]
                            ],
                            'rows_limit' => 1
                        ],
                        'template' => '[#~data:offer_enrichment_instructions#]'
                    ]
                ]
            ]));
            $actual = $agent->renderSystemPrompt($prompt);
            $expected = $categoryId === $firstId ? 'First category revision rules.'
                : ($categoryId === $secondId ? 'Second category revision rules.' : '');
            $this->assertSame('Category: ' . $expected, $actual);
        }
    }

    /**
     * Creation and subsequent matching retain distinct revisions with the same model number.
     */
    public function testEnrichmentPersistsAndReusesRevisions() : void
    {
        $projectId = $this->create('project', ['name' => 'Revision enrichment fixture'])->getUidColumn()->getValue(0);
        $project = ['id' => $projectId, 'product_category' => null];
        $step = new OfferAiEnrichment('Revision fixture', MetaObjectFactory::createFromString(
            $this->workbench, 'kabachello.Shopper.offer'
        ));
        $save = new \ReflectionMethod(OfferAiEnrichment::class, 'findOrCreateProductModel');
        $read = new \ReflectionMethod(OfferAiEnrichment::class, 'readProductModels');
        $ids = [];
        foreach (['pre-facelift', 'facelift 2021', null] as $revision) {
            $data = [
                'model_name' => 'Revision fixture', 'model_number' => 'shared-code',
                'model_suffix' => 'Technical variant', 'model_revision' => $revision,
                'existing_model_id' => $ids[0] ?? null
            ];
            $models = $read->invoke($step, $projectId);
            $id = (string) $save->invoke($step, $project, $models, $data, $this->transaction);
            $ids[] = $id;
            $models = $read->invoke($step, $projectId);
            $created = array_values(array_filter($models, static fn(array $model) : bool => $model['id'] === $id))[0];
            $this->assertSame($revision, $created['model_revision']);
            if ($revision !== null) {
                $this->assertStringContainsString($revision, $created['label']);
            }
            $this->assertSame($id, $save->invoke($step, $project, $models, $data, $this->transaction));
        }
        $this->assertCount(3, array_unique($ids));
        $this->assertCount(3, $read->invoke($step, $projectId));
    }

    /**
     * Persists and tracks only this test's fixture records.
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
        $this->fixtures[$object][] = $sheet->getUidColumn()->getValue(0);
        return $sheet;
    }
}
