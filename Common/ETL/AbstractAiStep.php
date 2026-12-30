<?php
namespace kabachello\Shopper\Common\ETL;

use axenox\GenAI\Common\AiPrompt;
use axenox\GenAI\Factories\AiFactory;
use axenox\GenAI\Interfaces\AiResponseInterface;
use exface\Core\DataTypes\BooleanDataType;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use GuzzleHttp\Psr7\ServerRequest;

/**
 * Base class for Shopper ETL steps, that ask an AI agent to analyse offers and save its structured answer
 * 
 * Every step calls the agent configured in `agent_alias` with a prompt built from the data of the
 * project and the offer. The agent must answer with a JSON (see `response_json_schema` of the agent).
 * All conversations are linked to the analysed offers, so the user can review them or continue
 * asking the AI about the offer later.
 * 
 * @author Andrej Kabachnik
 */
abstract class AbstractAiStep extends AbstractShopperStep
{
    private ?string $agentAlias = null;
    private int $maxRowsPerRun = 20;
    private array $projectCache = [];
    private array $requirementsCache = [];
    
    /**
     * Alias of the default agent of this step if `agent_alias` is not set explicitly
     * 
     * @return string
     */
    abstract protected function getAgentAliasDefault() : string;
    
    /**
     * Sends the prompt to the agent and returns its response
     * 
     * @param string $text
     * @param DataSheetInterface|null $inputData Context for the agent's input placeholders and concepts
     * @throws RuntimeException if the agent does not answer with a JSON
     * @return AiResponseInterface
     */
    protected function callAgent(string $text, ?DataSheetInterface $inputData = null) : AiResponseInterface
    {
        $workbench = $this->getWorkbench();
        $agent = AiFactory::createAgentFromString($workbench, $this->getAgentAlias());
        // An empty request prevents the prompt from importing parameters of the current HTTP request
        $prompt = new AiPrompt($workbench, null, new ServerRequest('POST', '/'));
        $prompt->setPrompt($text);
        if ($inputData !== null) {
            $prompt->setInputData($inputData);
        }
        $response = $agent->handle($prompt);
        $json = $response->getJson();
        if (empty($json) || (count($json) === 1 && array_key_exists('message', $json))) {
            throw new RuntimeException('AI agent "' . $this->getAgentAlias() . '" did not answer with a JSON: ' . $response->getMessage());
        }
        return $response;
    }
    
    /**
     * Links an AI conversation to an offer unless it is linked already
     * 
     * @param mixed $offerId
     * @param string $conversationUid
     * @return void
     */
    protected function linkConversation($offerId, string $conversationUid) : void
    {
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.offer_conversation');
        $ds->getColumns()->addMultiple(['id']);
        $ds->getFilters()->addConditionFromString('offer', $offerId, '==');
        $ds->getFilters()->addConditionFromString('ai_conversation', $conversationUid, '==');
        $ds->dataRead();
        if ($ds->countRows() > 0) {
            return;
        }
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.offer_conversation');
        $ds->addRow(['offer' => $offerId, 'ai_conversation' => $conversationUid]);
        $ds->dataCreate();
    }
    
    /**
     * Returns the data of a project (cached)
     * 
     * @param mixed $projectId
     * @return array
     */
    protected function getProject($projectId) : array
    {
        if (! array_key_exists($projectId, $this->projectCache)) {
            $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.project');
            $ds->getColumns()->addMultiple(['id', 'name', 'description', 'language', 'product_category', 'product_category__name']);
            $ds->getFilters()->addConditionFromString('id', $projectId, '==');
            $ds->dataRead();
            if ($ds->countRows() !== 1) {
                throw new RuntimeException('Project ' . $projectId . ' not found');
            }
            $this->projectCache[$projectId] = $ds->getRow(0);
        }
        return $this->projectCache[$projectId];
    }
    
    /**
     * Returns the requirements of a project in their order (cached)
     * 
     * @param mixed $projectId
     * @return array[] each with `alias`, `name`, `description`, `data_type`, `condition`, `weight`, `model_property_flag`
     */
    protected function getRequirements($projectId) : array
    {
        if (! array_key_exists($projectId, $this->requirementsCache)) {
            $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.project_requirement');
            $ds->getColumns()->addMultiple(['id', 'alias', 'name', 'description', 'data_type', 'condition', 'weight', 'group', 'model_property_flag']);
            $ds->getFilters()->addConditionFromString('project', $projectId, '==');
            $ds->getSorters()->addFromString('sorter', 'ASC');
            $ds->dataRead();
            $this->requirementsCache[$projectId] = $ds->getRows();
        }
        return $this->requirementsCache[$projectId];
    }

    /**
     * Reads requirement assessments keyed by requirement alias, including manual feedback.
     *
     * @param mixed $offerId
     * @return array<string, array>
     */
    protected function readRequirementAssessments($offerId) : array
    {
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.offer_requirement_score');
        $ds->getColumns()->addFromSystemAttributes();
        $ds->getColumns()->addMultiple(['project_requirement', 'project_requirement__alias', 'value', 'score', 'comment', 'feedback']);
        $ds->getFilters()->addConditionFromString('offer', $offerId, '==');
        $ds->dataRead();
        return array_column($ds->getRows(), null, 'project_requirement__alias');
    }
    
    /**
     * Builds a markdown description of the project for the prompt
     * 
     * @param array $project
     * @return string
     */
    protected function buildMarkdownProject(array $project) : string
    {
        $language = ($project['language'] ?? '') !== '' ? $project['language'] : 'de';
        return "# Project: {$project['name']}\n\n"
            . 'Product category: ' . ($project['product_category__name'] ?? '-') . "\n\n"
            . "Language for all texts you write: `{$language}`\n\n"
            . "## What the user is looking for\n\n" . trim($project['description'] ?? '') . "\n";
    }
    
    /**
     * Casts a value returned by the AI to the type of a requirement - returns NULL for empty/unknown values
     *
     * Numeric strings use a decimal point; localized free text may include units
     * or German separators, such as `78.000 km` or `1.234,5`.
     * 
     * @param string|null $dataType type model key of the requirement: `Text`, `Number`, `Integer`, `Boolean`, etc.
     * @param mixed $value
     * @return mixed
     */
    public static function castRequirementValue(?string $dataType, $value)
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '' || in_array(mb_strtolower($value), ['null', 'unknown', 'unbekannt', 'n/a', '-'], true)) {
                return null;
            }
        }
        switch ($dataType) {
            case 'Boolean':
                if (is_string($value)) {
                    $lower = mb_strtolower($value);
                    if (in_array($lower, ['ja', 'yes', 'vorhanden'], true)) {
                        return true;
                    }
                    if (in_array($lower, ['nein', 'no', 'nicht vorhanden'], true)) {
                        return false;
                    }
                    // Unrecognized texts like "teilweise" must remain unknown instead of becoming `false`
                    return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                }
                return BooleanDataType::cast($value);
            case 'Integer':
            case 'Number':
                if (is_string($value) && ! is_numeric($value)) {
                    $value = static::findNumberInText($value);
                }
                if (! is_numeric($value)) {
                    return null;
                }
                return $dataType === 'Integer' ? (int) round((float) $value) : (float) $value;
            default:
                return is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE);
        }
    }
    
    /**
     * Returns the first number in a text as numeric string or NULL - supports German notation like `1.234,5`
     * 
     * Units following the number are ignored even if they contain digits: e.g. `5,4 l/100km` yields `5.4`.
     * 
     * @param string $text
     * @return string|null
     */
    protected static function findNumberInText(string $text) : ?string
    {
        // German thousands separators (`78.000`, `1.234,5`)
        if (preg_match('/-?\d{1,3}(?:\.\d{3})+(?:,\d+)?/', $text, $matches)) {
            return str_replace(['.', ','], ['', '.'], $matches[0]);
        }
        if (preg_match('/-?\d+(?:[.,]\d+)?/', $text, $matches)) {
            return str_replace(',', '.', $matches[0]);
        }
        return null;
    }
    
    /**
     * @return string
     */
    protected function getAgentAlias() : string
    {
        return $this->agentAlias ?? $this->getAgentAliasDefault();
    }
    
    /**
     * Alias of the AI agent to use (with namespace) - optionally with a version: e.g. `my.App.agent:1.0`
     * 
     * @uxon-property agent_alias
     * @uxon-type metamodel:axenox.GenAI.AI_AGENT:ALIAS_WITH_NS
     * 
     * @param string $alias
     * @return AbstractAiStep
     */
    protected function setAgentAlias(string $alias) : AbstractAiStep
    {
        $this->agentAlias = $alias;
        return $this;
    }
    
    /**
     * @return int
     */
    protected function getMaxRowsPerRun() : int
    {
        return $this->maxRowsPerRun;
    }
    
    /**
     * Maximum number of AI requests per run - remaining items are processed in the next run
     * 
     * Every request costs money and time, so keep this number reasonable. Set to `0` for no limit.
     * 
     * @uxon-property max_rows_per_run
     * @uxon-type integer
     * @uxon-default 20
     * 
     * @param int $number
     * @return AbstractAiStep
     */
    protected function setMaxRowsPerRun(int $number) : AbstractAiStep
    {
        $this->maxRowsPerRun = max(0, $number);
        return $this;
    }
}
