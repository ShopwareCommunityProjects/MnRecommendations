<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Support\StoreApiGuide;

/**
 * Reads the examples of the Store API guide (docs/store-api.md) in the
 * format fixed in architecture.md section 8 (FEAT-0008 T7/T8):
 *
 * - a request is the fenced `http` block directly after the line
 *   `<!-- mn-example: <name> -->`;
 * - its response is the fenced `json` block directly after the line
 *   `<!-- mn-response: <name> status=<code> -->`. A 204 response has no
 *   `json` block: the block after it belongs to whatever comes next;
 * - only marked blocks are examples; placeholders are `{{name}}`.
 *
 * "Directly after" allows blank lines only. Every format error throws, so a
 * broken marker fails the check instead of silently dropping an example:
 * also any line that mentions `mn-example` or `mn-response` without being
 * a valid marker (except the guide's format comment, written `<!- - … - ->`).
 *
 * @internal
 *
 * @phpstan-type GuideExample array{name: string, http: string, status: int, response: mixed, hasResponseBody: bool}
 * @phpstan-type GuideRequest array{method: string, path: string, headers: array<string, string>, body: string|null}
 */
final class GuideParser
{
    private const EXAMPLE_MARKER = '/^<!-- mn-example: (\S+) -->$/';

    private const RESPONSE_MARKER = '/^<!-- mn-response: (\S+) status=(\d{3}) -->$/';

    private const NO_CONTENT = 204;

    /**
     * The number of example markers in the text, counted with a separate pass over the text (malformed marker lines already make parse() throw).
     */
    public static function countExampleMarkers(string $markdown): int
    {
        return (int) preg_match_all('/^<!-- mn-example: \S+ -->$/m', $markdown);
    }

    /**
     * The examples in document order.
     *
     * @return list<GuideExample>
     */
    public static function parse(string $markdown): array
    {
        $lines = preg_split('/\r\n|\n/', $markdown);
        \assert(\is_array($lines));
        /** @var array<string, string> $requests name => http block */
        $requests = [];
        /** @var array<string, array{status: int, response: mixed, hasResponseBody: bool}> $responses */
        $responses = [];
        $count = \count($lines);

        for ($i = 0; $i < $count; ++$i) {
            $line = rtrim($lines[$i]);
            if (preg_match(self::EXAMPLE_MARKER, $line, $match) === 1) {
                $name = $match[1];
                if (isset($requests[$name])) {
                    throw new \UnexpectedValueException(\sprintf('Example "%s" is marked twice (line %d).', $name, $i + 1));
                }
                $block = self::fencedBlockAfter($lines, $i, 'http');
                if ($block === null) {
                    throw new \UnexpectedValueException(\sprintf('Example "%s" (line %d) is not directly followed by a fenced http block.', $name, $i + 1));
                }
                $requests[$name] = $block;

                continue;
            }
            if (preg_match(self::RESPONSE_MARKER, $line, $match) !== 1) {
                if ((str_contains($line, 'mn-example') || str_contains($line, 'mn-response')) && !str_contains($line, '<!- -')) {
                    throw new \UnexpectedValueException(\sprintf('Line %d mentions an example marker but is not one: %s', $i + 1, $line));
                }

                continue;
            }
            $name = $match[1];
            $status = (int) $match[2];
            if (isset($responses[$name])) {
                throw new \UnexpectedValueException(\sprintf('Response "%s" is marked twice (line %d).', $name, $i + 1));
            }
            $block = self::fencedBlockAfter($lines, $i, 'json');
            if ($status === self::NO_CONTENT && $block !== null) {
                throw new \UnexpectedValueException(\sprintf('Response "%s" (line %d) has status 204 but is followed by a json block.', $name, $i + 1));
            }
            if ($status !== self::NO_CONTENT && $block === null) {
                throw new \UnexpectedValueException(\sprintf('Response "%s" (line %d) is not directly followed by a fenced json block.', $name, $i + 1));
            }
            try {
                $response = $block === null ? null : json_decode($block, true, 512, \JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new \UnexpectedValueException(\sprintf('Response "%s" (line %d) is not valid JSON: %s', $name, $i + 1, $e->getMessage()), 0, $e);
            }
            $responses[$name] = ['status' => $status, 'response' => $response, 'hasResponseBody' => $block !== null];
        }

        $examples = [];
        foreach ($requests as $name => $http) {
            if (!isset($responses[$name])) {
                throw new \UnexpectedValueException(\sprintf('Example "%s" has no mn-response marker.', $name));
            }
            $examples[] = ['name' => $name, 'http' => $http, ...$responses[$name]];
        }
        $orphans = array_diff(array_keys($responses), array_keys($requests));
        if ($orphans !== []) {
            throw new \UnexpectedValueException('Responses without an example: ' . implode(', ', $orphans));
        }

        return $examples;
    }

    /**
     * The example's request with its placeholders filled in. An unknown
     * placeholder throws: the check never sends `{{…}}`.
     *
     * @param GuideExample $example
     * @param array<string, string> $values placeholder name (without braces) => value
     *
     * @return GuideRequest
     */
    public static function request(array $example, array $values): array
    {
        $http = preg_replace_callback('/\{\{(\w+)\}\}/', static function (array $match) use ($values, $example): string {
            if (!isset($values[$match[1]])) {
                throw new \UnexpectedValueException(\sprintf('Example "%s": no value for the placeholder {{%s}}.', $example['name'], $match[1]));
            }

            return $values[$match[1]];
        }, $example['http']);
        \assert(\is_string($http));

        $lines = preg_split('/\r\n|\n/', $http);
        \assert(\is_array($lines));
        $requestLine = array_shift($lines);
        if ($requestLine === null || preg_match('/^(GET|POST|PATCH|PUT|DELETE) (\S+)$/', trim($requestLine), $match) !== 1) {
            throw new \UnexpectedValueException(\sprintf('Example "%s": the first line is not "METHOD path".', $example['name']));
        }

        $headers = [];
        while ($lines !== [] && trim($lines[0]) !== '') {
            $header = (string) array_shift($lines);
            $colon = strpos($header, ':');
            if ($colon === false) {
                throw new \UnexpectedValueException(\sprintf('Example "%s": "%s" is not a header.', $example['name'], $header));
            }
            $headers[strtolower(trim(substr($header, 0, $colon)))] = trim(substr($header, $colon + 1));
        }
        $body = trim(implode("\n", $lines));

        return ['method' => $match[1], 'path' => $match[2], 'headers' => $headers, 'body' => $body === '' ? null : $body];
    }

    /**
     * The content of the fenced block of the language that follows line $index,
     * with only blank lines between; null when the next non-blank line isn't that fence.
     *
     * @param list<string> $lines
     */
    private static function fencedBlockAfter(array $lines, int $index, string $language): ?string
    {
        $count = \count($lines);
        $i = $index + 1;
        while ($i < $count && trim($lines[$i]) === '') {
            ++$i;
        }
        if ($i >= $count || rtrim($lines[$i]) !== '```' . $language) {
            return null;
        }
        $content = [];
        for (++$i; $i < $count; ++$i) {
            if (rtrim($lines[$i]) === '```') {
                return implode("\n", $content);
            }
            $content[] = $lines[$i];
        }

        throw new \UnexpectedValueException(\sprintf('The %s block after line %d is not closed.', $language, $index + 1));
    }
}
