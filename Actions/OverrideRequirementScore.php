<?php
namespace kabachello\Shopper\Actions;

use exface\Core\Actions\UpdateData;
use exface\Core\Exceptions\Actions\ActionInputError;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\ResultFactory;
use exface\Core\Interfaces\DataSources\DataTransactionInterface;
use exface\Core\Interfaces\Tasks\ResultInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use kabachello\Shopper\Common\ETL\AbstractAiStep;
use kabachello\Shopper\Common\RequirementAssessment;

/**
 * Overrides a requirement value and fulfilment with mandatory user feedback.
 *
 * Use this action as the save button of a dialog on `offer_requirement_score`.
 * Include `id`, the original `modified_on`, `value`, `score` and `feedback`.
 * Unranked requirements have no score; only ranked requirements require one.
 * Feedback marks the assessment as a user override, protected from enrichment.
 *
 * ```json
 * {
 *     "alias": "kabachello.Shopper.OverrideRequirementScore"
 * }
 *
 * ```
 */
class OverrideRequirementScore extends UpdateData
{
    /**
     * {@inheritDoc}
     * @see UpdateData::init()
     */
    protected function init()
    {
        parent::init();
        $this->setInputRowsMin(1);
        $this->setInputRowsMax(1);
    }

    /**
     * Validates and saves only the fields belonging to a manual override.
     *
     * {@inheritDoc}
     * @see UpdateData::perform()
     */
    protected function perform(TaskInterface $task, DataTransactionInterface $transaction) : ResultInterface
    {
        $input = $this->getInputDataSheet($task);
        if (! $input->getMetaObject()->is('kabachello.Shopper.offer_requirement_score') || $input->countRows() !== 1) {
            throw new ActionInputError($this, 'Select exactly one requirement assessment to override');
        }
        $row = $input->getRow(0);
        if (empty($row['id']) || empty($row['modified_on'])) {
            throw new ActionInputError($this, 'The assessment ID and original modification timestamp are required');
        }
        $feedback = RequirementAssessment::requireFeedback($row['feedback'] ?? null);
        $existing = DataSheetFactory::createFromObject($input->getMetaObject());
        $existing->getColumns()->addMultiple(['project_requirement__data_type', 'project_requirement__weight']);
        $existing->getFilters()->addConditionFromString('id', $row['id'], '==');
        $existing->dataRead();
        if ($existing->countRows() !== 1) {
            throw new ActionInputError($this, 'The requirement assessment no longer exists');
        }
        $ranked = $existing->getCellValue('project_requirement__weight', 0) > 0;
        $score = $ranked ? RequirementAssessment::parseScore($row['score'] ?? null) : null;
        if ($ranked && $score === null) {
            throw new ActionInputError($this, 'A fulfilment percentage is required for a ranked requirement');
        }
        $value = AbstractAiStep::castRequirementValue($existing->getCellValue('project_requirement__data_type', 0), $row['value'] ?? null);
        if (($row['value'] ?? '') !== '' && $row['value'] !== null && $value === null) {
            throw new ActionInputError($this, 'The value does not match the requirement data type');
        }
        $update = DataSheetFactory::createFromObject($input->getMetaObject());
        $update->addRow([
            'id' => $row['id'],
            'modified_on' => $row['modified_on'],
            'value' => RequirementAssessment::stringifyValue($value),
            'score' => $score,
            'feedback' => $feedback
        ]);
        $update->dataUpdate(false, $transaction);
        return ResultFactory::createDataResult($task, $update, 'Requirement overridden')->setDataModified(true);
    }
}
