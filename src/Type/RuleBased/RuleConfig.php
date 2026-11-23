<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RuleBased;

use Mn\Recommendations\Type\RuleBased\Rule\PriceRangeRule;
use Mn\Recommendations\Type\RuleBased\Rule\RuleInterface;
use Mn\Recommendations\Type\RuleBased\Rule\SameCategoryRule;
use Mn\Recommendations\Type\RuleBased\Rule\SameManufacturerRule;
use Mn\Recommendations\Type\RuleBased\Rule\SameTagRule;
use Mn\Recommendations\Type\RuleBased\Rule\SharedPropertyRule;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * The `ruleBased` setup config, version 1. The JSON shape is public (see
 * docs/extending.md) and is never reinterpreted by later versions (R24):
 *
 *   {
 *     "v": 1,
 *     "rules": [                                         // one or more, all must match
 *       {"type": "sameCategory"},
 *       {"type": "sameManufacturer"},
 *       {"type": "sharedProperty", "propertyGroupId": "<hex id>"},   // may repeat with other groups
 *       {"type": "priceRange", "mode": "range", "percentBelow": 20, "percentAbove": 20},
 *       {"type": "priceRange", "mode": "cheaperOnly"},              // or "moreExpensiveOnly"
 *       {"type": "sameTag"}
 *     ]
 *   }
 *
 * Every rule type except sharedProperty may appear once; sharedProperty once
 * per property group. Percentages are numbers from 0 (percentBelow up to 100).
 *
 * @internal
 */
final class RuleConfig
{
    public const VERSION = 1;

    public const RULE_SAME_CATEGORY = 'sameCategory';
    public const RULE_SAME_MANUFACTURER = 'sameManufacturer';
    public const RULE_SHARED_PROPERTY = 'sharedProperty';
    public const RULE_PRICE_RANGE = 'priceRange';
    public const RULE_SAME_TAG = 'sameTag';

    public const PRICE_RANGE = 'range';
    public const PRICE_CHEAPER_ONLY = 'cheaperOnly';
    public const PRICE_MORE_EXPENSIVE_ONLY = 'moreExpensiveOnly';

    /** Error keys are administration snippet keys under this prefix. */
    public const ERROR_PREFIX = 'mn-recommendations.types.ruleBased.errors.';

    public const ERROR_UNSUPPORTED_VERSION = self::ERROR_PREFIX . 'unsupportedVersion';
    public const ERROR_RULES_MISSING = self::ERROR_PREFIX . 'rulesMissing';
    public const ERROR_INVALID_RULE = self::ERROR_PREFIX . 'invalidRule';
    public const ERROR_UNKNOWN_RULE = self::ERROR_PREFIX . 'unknownRule';
    public const ERROR_DUPLICATE_RULE = self::ERROR_PREFIX . 'duplicateRule';
    public const ERROR_PROPERTY_GROUP_MISSING = self::ERROR_PREFIX . 'propertyGroupMissing';
    public const ERROR_INVALID_PRICE_MODE = self::ERROR_PREFIX . 'invalidPriceMode';
    public const ERROR_PERCENTAGE_MISSING = self::ERROR_PREFIX . 'percentageMissing';
    public const ERROR_NEGATIVE_PERCENTAGE = self::ERROR_PREFIX . 'negativePercentage';
    public const ERROR_PERCENTAGE_TOO_HIGH = self::ERROR_PREFIX . 'percentageTooHigh';

    public const RULE_TYPES = [
        self::RULE_SAME_CATEGORY,
        self::RULE_SAME_MANUFACTURER,
        self::RULE_SHARED_PROPERTY,
        self::RULE_PRICE_RANGE,
        self::RULE_SAME_TAG,
    ];

    public const PRICE_MODES = [self::PRICE_RANGE, self::PRICE_CHEAPER_ONLY, self::PRICE_MORE_EXPENSIVE_ONLY];

    /**
     * The error keys of a config; empty if it is valid.
     *
     * @param array<mixed> $config
     *
     * @return list<string>
     */
    public static function validate(array $config): array
    {
        return self::read($config)['errors'];
    }

    /**
     * The rules of a valid config, or null for a missing or invalid one
     * (such a setup recommends nothing, never the whole catalogue).
     *
     * @param array<mixed>|null $config
     */
    public static function parse(?array $config): ?RuleSet
    {
        if ($config === null) {
            return null;
        }

        $read = self::read($config);

        return $read['errors'] === [] ? new RuleSet($read['rules']) : null;
    }

    /**
     * @param array<mixed> $config
     *
     * @return array{errors: list<string>, rules: list<RuleInterface>}
     */
    private static function read(array $config): array
    {
        $errors = [];
        $rules = [];

        $version = $config['v'] ?? null;
        if ($version !== self::VERSION) {
            $errors[] = self::ERROR_UNSUPPORTED_VERSION;
        }

        $entries = $config['rules'] ?? null;
        if (!\is_array($entries) || $entries === [] || !array_is_list($entries)) {
            $errors[] = self::ERROR_RULES_MISSING;
            $entries = [];
        }

        $seen = [];
        foreach ($entries as $entry) {
            if (!\is_array($entry) || !\is_string($entry['type'] ?? null)) {
                $errors[] = self::ERROR_INVALID_RULE;

                continue;
            }

            $type = $entry['type'];
            $key = $type;
            $rule = null;
            switch ($type) {
                case self::RULE_SAME_CATEGORY:
                    $rule = new SameCategoryRule();

                    break;
                case self::RULE_SAME_MANUFACTURER:
                    $rule = new SameManufacturerRule();

                    break;
                case self::RULE_SAME_TAG:
                    $rule = new SameTagRule();

                    break;
                case self::RULE_SHARED_PROPERTY:
                    $groupId = $entry['propertyGroupId'] ?? null;
                    if (!\is_string($groupId) || !Uuid::isValid(strtolower($groupId))) {
                        $errors[] = self::ERROR_PROPERTY_GROUP_MISSING;

                        continue 2;
                    }
                    $rule = new SharedPropertyRule($groupId);
                    $key .= ':' . $rule->propertyGroupId;

                    break;
                case self::RULE_PRICE_RANGE:
                    $priceErrors = self::priceErrors($entry);
                    if ($priceErrors !== []) {
                        array_push($errors, ...$priceErrors);

                        continue 2;
                    }
                    \assert(\is_string($entry['mode']));
                    $rule = $entry['mode'] === self::PRICE_RANGE
                        ? new PriceRangeRule(self::PRICE_RANGE, self::number($entry['percentBelow']), self::number($entry['percentAbove']))
                        : new PriceRangeRule($entry['mode']);

                    break;
                default:
                    $errors[] = self::ERROR_UNKNOWN_RULE;

                    continue 2;
            }

            if (isset($seen[$key])) {
                $errors[] = self::ERROR_DUPLICATE_RULE;

                continue;
            }
            $seen[$key] = true;
            $rules[] = $rule;
        }

        return ['errors' => array_values(array_unique($errors)), 'rules' => $rules];
    }

    /**
     * @param array<mixed> $entry
     *
     * @return list<string>
     */
    private static function priceErrors(array $entry): array
    {
        $mode = $entry['mode'] ?? null;
        if (!\is_string($mode) || !\in_array($mode, self::PRICE_MODES, true)) {
            return [self::ERROR_INVALID_PRICE_MODE];
        }
        if ($mode !== self::PRICE_RANGE) {
            return [];
        }

        $errors = [];
        foreach (['percentBelow', 'percentAbove'] as $field) {
            $value = $entry[$field] ?? null;
            if (!\is_int($value) && !\is_float($value)) {
                $errors[] = self::ERROR_PERCENTAGE_MISSING;
            } elseif ($value < 0) {
                $errors[] = self::ERROR_NEGATIVE_PERCENTAGE;
            } elseif ($field === 'percentBelow' && $value > 100) {
                $errors[] = self::ERROR_PERCENTAGE_TOO_HIGH;
            }
        }

        return $errors;
    }

    private static function number(mixed $value): float
    {
        return \is_int($value) || \is_float($value) ? (float) $value : 0.0;
    }
}
