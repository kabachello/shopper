<?php
namespace kabachello\Shopper\Common;

use exface\Core\DataTypes\BooleanDataType;
use exface\Core\DataTypes\IntegerDataType;
use exface\Core\DataTypes\NumberDataType;
use exface\Core\Exceptions\UnexpectedValueException;

/**
 * Normalizes requirement assessments while preserving knowledge and manual overrides.
 */
class RequirementAssessment
{
    /**
     * Validates a percentage without turning malformed AI answers into plausible scores.
     *
     * @param mixed $score
     * @return float|null
     */
    public static function parseScore($score) : ?float
    {
        if ($score === null || $score === '') {
            return null;
        }
        if (! is_numeric($score) || ! is_finite((float) $score) || $score < 0 || $score > 100) {
            throw new UnexpectedValueException('Requirement fulfilment must be a percentage between 0 and 100');
        }
        return round((float) $score, 2);
    }

    /**
     * Stores typed values as text, keeping false and zero distinct from unknown.
     *
     * @param mixed $value
     * @return string|null
     */
    public static function stringifyValue($value) : ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_scalar($value)) {
            throw new UnexpectedValueException('Requirement values must be scalar or null');
        }
        return is_bool($value) ? ($value ? '1' : '0') : (string) $value;
    }

    /**
     * Restores canonical stored values without interpreting decimals as localized input.
     *
     * @param string|null $dataType
     * @param string|null $value
     * @return bool|int|float|string|null
     */
    public static function restoreValue(?string $dataType, ?string $value)
    {
        if ($value === null || $value === '') {
            return null;
        }
        switch ($dataType) {
            case 'Boolean':
                return BooleanDataType::cast($value);
            case 'Integer':
                return IntegerDataType::cast($value);
            case 'Number':
                return NumberDataType::cast($value);
            default:
                return $value;
        }
    }

    /**
     * Merges one AI assessment; unknown answers cannot erase knowledge or user feedback.
     *
     * A NULL score remains unknown and is ranked as 25% by the offer's aggregate.
     * A known value can still have unknown fulfilment (e.g. migrated legacy values).
     *
     * @param array $existing
     * @param mixed $value typed requirement value
     * @param mixed $score
     * @param string|null $comment
     * @return array
     */
    public static function mergeAgentResult(array $existing, $value, $score, ?string $comment) : array
    {
        if (trim($existing['feedback'] ?? '') !== '') {
            return $existing;
        }
        $score = self::parseScore($score);
        $value = self::stringifyValue($value);
        if ($value === null && $score === null
            && (($existing['value'] ?? null) !== null || ($existing['score'] ?? null) !== null)
        ) {
            return $existing;
        }
        if ($value !== null) {
            $existing['value'] = $value;
        }
        $existing['score'] = $score;
        $existing['comment'] = ($comment = trim($comment ?? '')) !== '' ? $comment : null;
        return $existing;
    }

    /**
     * Requires an explanation for every manual override.
     *
     * @param string|null $feedback
     * @return string
     */
    public static function requireFeedback(?string $feedback) : string
    {
        $feedback = trim($feedback ?? '');
        if ($feedback === '') {
            throw new UnexpectedValueException('Feedback is required when overriding a requirement');
        }
        return $feedback;
    }
}
