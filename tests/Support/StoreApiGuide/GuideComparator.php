<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Support\StoreApiGuide;

/**
 * Compares a documented response of the Store API guide with the real one
 * (architecture.md section 8, FEAT-0008 R20):
 *
 * - the status must be the same;
 * - every documented field path exists, with the same JSON type (null,
 *   boolean, number, string, list, object; an empty `[]` matches a list or
 *   an object; integers and floats are both numbers);
 * - objects with a plugin apiAlias (`mn_recommendations_*`) have no
 *   undocumented fields, and neither have objects without an apiAlias
 *   inside them (box settings, layout);
 * - other objects (products, CMS objects, core objects, errors) must contain
 *   the documented fields, and extra fields are allowed;
 * - a documented apiAlias must be the real one;
 * - lists are compared element by element for the documented elements: a
 *   documented list may be shorter, never longer, than the real one;
 * - for errors, `errors[0].code` must be documented and the same.
 *
 * Other values are illustrative and not compared.
 *
 * @internal
 */
final class GuideComparator
{
    public const PLUGIN_ALIAS_PREFIX = 'mn_recommendations_';

    /**
     * The differences, empty when guide and API agree.
     *
     * @param mixed $documented the decoded documented body, null when the guide documents none (204)
     * @param mixed $actual the decoded real body, null when it is empty
     *
     * @return list<string>
     */
    public function compare(int $documentedStatus, mixed $documented, bool $documentsBody, int $actualStatus, mixed $actual, bool $hasBody): array
    {
        if ($documentedStatus !== $actualStatus) {
            return [\sprintf('status: documented %d, got %d', $documentedStatus, $actualStatus)];
        }
        if (!$documentsBody) {
            return $hasBody ? ['$: the guide documents no body, the API sends one'] : [];
        }
        if (!$hasBody) {
            return ['$: the guide documents a body, the API sends none'];
        }

        $differences = [];
        if ($documentedStatus >= 400) {
            $documentedCode = self::errorCode($documented);
            $actualCode = self::errorCode($actual);
            if (!\is_string($documentedCode) || $documentedCode === '') {
                $differences[] = '$.errors[0].code: an error example must document its error code';
            } elseif ($documentedCode !== $actualCode) {
                $differences[] = \sprintf('$.errors[0].code: documented %s, got %s', var_export($documentedCode, true), var_export($actualCode, true));
            }
        }
        $this->compareValue('$', $documented, $actual, false, $differences);

        return $differences;
    }

    /**
     * @param list<string> $differences
     */
    private function compareValue(string $path, mixed $documented, mixed $actual, bool $strict, array &$differences): void
    {
        $documentedType = self::type($documented);
        $actualType = self::type($actual);
        if (!self::compatible($documentedType, $actualType)) {
            $differences[] = \sprintf('%s: documented %s, got %s', $path, $documentedType, $actualType);

            return;
        }
        if (!\is_array($documented) || !\is_array($actual) || $documented === []) {
            return;
        }

        if ($documentedType === 'list') {
            foreach ($documented as $index => $element) {
                if (!\array_key_exists($index, $actual)) {
                    $differences[] = \sprintf('%s: documented at least %d elements, got %d', $path, \count($documented), \count($actual));

                    return;
                }
                $this->compareValue($path . '[' . $index . ']', $element, $actual[$index], $strict, $differences);
            }

            return;
        }

        $documentedAlias = $documented['apiAlias'] ?? null;
        $actualAlias = $actual['apiAlias'] ?? null;
        $alias = \is_string($documentedAlias) ? $documentedAlias : (\is_string($actualAlias) ? $actualAlias : null);
        if ($alias !== null) {
            $strict = str_starts_with($alias, self::PLUGIN_ALIAS_PREFIX)
                || (\is_string($actualAlias) && str_starts_with($actualAlias, self::PLUGIN_ALIAS_PREFIX));
        }
        if (\is_string($documentedAlias) && \is_string($actualAlias) && $documentedAlias !== $actualAlias) {
            $differences[] = \sprintf('%s.apiAlias: documented "%s", got "%s"', $path, $documentedAlias, $actualAlias);
        }

        foreach ($documented as $key => $value) {
            if (!\array_key_exists($key, $actual)) {
                $differences[] = \sprintf('%s.%s: documented, missing in the response', $path, $key);

                continue;
            }
            $this->compareValue($path . '.' . $key, $value, $actual[$key], $strict, $differences);
        }
        if ($strict) {
            foreach (array_keys(array_diff_key($actual, $documented)) as $key) {
                $differences[] = \sprintf('%s.%s: in the response, not documented', $path, $key);
            }
        }
    }

    private static function type(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            \is_bool($value) => 'boolean',
            \is_int($value), \is_float($value) => 'number',
            \is_string($value) => 'string',
            $value === [] => 'empty',
            \is_array($value) => array_is_list($value) ? 'list' : 'object',
            default => get_debug_type($value),
        };
    }

    private static function compatible(string $documented, string $actual): bool
    {
        if ($documented === $actual) {
            return true;
        }
        $containers = ['list', 'object'];

        return ($documented === 'empty' && \in_array($actual, $containers, true))
            || ($actual === 'empty' && \in_array($documented, $containers, true));
    }

    private static function errorCode(mixed $body): mixed
    {
        if (!\is_array($body) || !\is_array($body['errors'] ?? null)) {
            return null;
        }
        $first = $body['errors'][0] ?? null;

        return \is_array($first) ? ($first['code'] ?? null) : null;
    }
}
