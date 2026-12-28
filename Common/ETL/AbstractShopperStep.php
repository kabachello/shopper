<?php
namespace kabachello\Shopper\Common\ETL;

use axenox\ETL\Common\AbstractETLPrototype;
use axenox\ETL\Common\StepNote;
use axenox\ETL\Common\UxonEtlStepResult;
use axenox\ETL\Interfaces\ETLStepDataInterface;
use axenox\ETL\Interfaces\ETLStepResultInterface;
use exface\Core\DataTypes\MessageTypeDataType;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\Exceptions\ExceptionInterface;
use exface\Core\Interfaces\Log\LoggerInterface;

/**
 * Base class for the ETL steps of the Shopper offer flow with helpers for step notes and error handling
 * 
 * Shopper steps process data row by row. An error in one row must not stop the entire step:
 * it is logged and saved as a separate step note, while the step continues with the next row.
 * 
 * @author Andrej Kabachnik
 */
abstract class AbstractShopperStep extends AbstractETLPrototype
{
    /**
     * Saves an informational/success note for the current step run
     * 
     * Counters must be passed here, because the note is persisted immediately. Supported keys:
     * `reads`, `writes`, `creates`, `updates`, `deletes`, `errors`, `warnings`.
     * 
     * @param ETLStepDataInterface $stepData
     * @param string $message
     * @param string $type
     * @param int[] $counts
     * @return StepNote
     */
    protected function takeNote(ETLStepDataInterface $stepData, string $message, string $type = MessageTypeDataType::SUCCESS, array $counts = []) : StepNote
    {
        $note = new StepNote($stepData, $message, $type);
        foreach ($counts as $key => $count) {
            $setter = 'setCount' . ucfirst($key);
            if (! method_exists($note, $setter)) {
                throw new RuntimeException('Invalid step note counter "' . $key . '"');
            }
            $note->$setter($count);
        }
        $note->takeNote();
        return $note;
    }
    
    /**
     * Logs the exception and saves it as a separate error note for the current step run
     * 
     * @param ETLStepDataInterface $stepData
     * @param \Throwable $exception
     * @param string $preamble describes, what was being processed - e.g. `Shop offer 123`
     * @return StepNote
     */
    protected function takeErrorNote(ETLStepDataInterface $stepData, \Throwable $exception, string $preamble) : StepNote
    {
        $this->getWorkbench()->getLogger()->logException($exception, LoggerInterface::ERROR);
        $note = StepNote::fromException($stepData, $exception, $preamble);
        // Exceptions without a message code would only show a generic "Internal error" title
        if (! $exception instanceof ExceptionInterface || $exception->getAlias() === null) {
            $note->setMessage(rtrim($preamble, '. ') . ': ' . $exception->getMessage());
        }
        $note->takeNote();
        return $note;
    }
    
    /**
     * Creates the result of a step run
     * 
     * @param ETLStepDataInterface $stepData
     * @param int $processedRows
     * @return ETLStepResultInterface
     */
    protected function createResult(ETLStepDataInterface $stepData, int $processedRows) : ETLStepResultInterface
    {
        return (new UxonEtlStepResult($stepData->getStepRunUid()))->setProcessedRowsCounter($processedRows);
    }
    
    /**
     * {@inheritDoc}
     * @see \axenox\ETL\Interfaces\DataFlowStepInterface::parseResult()
     */
    public static function parseResult(string $stepRunUid, string $resultData = null) : ETLStepResultInterface
    {
        return new UxonEtlStepResult($stepRunUid, $resultData);
    }
    
    /**
     * {@inheritDoc}
     * @see \axenox\ETL\Interfaces\DataFlowStepInterface::isIncremental()
     */
    public function isIncremental() : bool
    {
        return false;
    }
    
    /**
     * Encodes data as pretty-printed JSON keeping umlauts readable
     * 
     * @param mixed $data
     * @return string
     */
    protected static function encodeJson($data) : string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }
}
