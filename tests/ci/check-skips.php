<?php declare(strict_types=1);

/*
 * Fails when a PHPUnit run skipped a test it wasn't allowed to skip, so a run
 * without its data (missing seed variables, OpenSearch down, plugin not
 * installed) can't look green. Reads PHPUnit's JUnit XML (--log-junit), where
 * skipped and incomplete tests both appear as <testcase><skipped/></testcase>.
 *
 *   php tests/ci/check-skips.php <junit.xml> [--allow <pattern>]... [--min-tests <n>]
 *
 * A pattern is matched (fnmatch, case-sensitive, backslashes literal) against
 * "<test class>::<test name>", the name including a data set
 * ("testX with data set \"a\""), e.g.
 *
 *   --allow 'Mn\Recommendations\Tests\Integration\OpenSearch\*'
 *   --allow 'Mn\Recommendations\Tests\Integration\CrossCutting\BoxSettingsQueryCountTest::testTimingIsRecorded'
 *
 * Also fails when the file has no test at all or fewer than --min-tests (default 1).
 * Exit codes: 0 pass, 1 unexpected skips or too few tests, 2 usage or unreadable file.
 */

/**
 * @param list<string> $arguments
 *
 * @return array{file: string, allow: list<string>, minTests: int}
 */
function mnCheckSkipsArguments(array $arguments): array
{
    $file = null;
    $allow = [];
    $minTests = 1;
    for ($i = 0, $count = \count($arguments); $i < $count; ++$i) {
        $argument = $arguments[$i];
        if ($argument === '--allow' || $argument === '--min-tests') {
            $value = $arguments[++$i] ?? null;
            if ($value === null || $value === '') {
                throw new InvalidArgumentException($argument . ' needs a value');
            }
            if ($argument === '--allow') {
                $allow[] = $value;
            } elseif (preg_match('/^\d+$/', $value) === 1) {
                $minTests = (int) $value;
            } else {
                throw new InvalidArgumentException('--min-tests needs a number');
            }
        } elseif (str_starts_with($argument, '--') || $file !== null) {
            throw new InvalidArgumentException('unexpected argument ' . $argument);
        } else {
            $file = $argument;
        }
    }
    if ($file === null) {
        throw new InvalidArgumentException('no JUnit file given');
    }

    return ['file' => $file, 'allow' => $allow, 'minTests' => max(1, $minTests)];
}

/**
 * @return array{tests: int, skipped: list<string>}
 */
function mnCheckSkipsRead(string $file): array
{
    if (!is_file($file)) {
        throw new RuntimeException('JUnit file not found: ' . $file);
    }
    $previous = libxml_use_internal_errors(true);
    $document = new DOMDocument();
    $loaded = $document->load($file, \LIBXML_NONET);
    libxml_use_internal_errors($previous);
    if (!$loaded || $document->documentElement?->nodeName !== 'testsuites') {
        throw new RuntimeException('not a PHPUnit JUnit file: ' . $file);
    }

    $tests = 0;
    $skipped = [];
    foreach ($document->getElementsByTagName('testcase') as $testCase) {
        ++$tests;
        if ($testCase->getElementsByTagName('skipped')->length === 0) {
            continue;
        }
        // "class" is the FQCN; phpt tests have none (fall back to the file)
        $class = $testCase->getAttribute('class') ?: $testCase->getAttribute('file');
        $skipped[] = $class . '::' . $testCase->getAttribute('name');
    }

    return ['tests' => $tests, 'skipped' => $skipped];
}

$argumentList = array_values(array_slice($argv, 1));

try {
    $options = mnCheckSkipsArguments($argumentList);
    $result = mnCheckSkipsRead($options['file']);
} catch (InvalidArgumentException|RuntimeException $error) {
    fwrite(\STDERR, $error->getMessage() . "\n");
    fwrite(\STDERR, "usage: php tests/ci/check-skips.php <junit.xml> [--allow <pattern>]... [--min-tests <n>]\n");
    exit(2);
}

$allowedPerPattern = array_fill_keys($options['allow'], 0);
$unexpected = [];
foreach ($result['skipped'] as $test) {
    $allowedBy = null;
    foreach ($options['allow'] as $pattern) {
        if (fnmatch($pattern, $test, \FNM_NOESCAPE)) {
            $allowedBy = $pattern;
            break;
        }
    }
    if ($allowedBy === null) {
        $unexpected[] = $test;
    } else {
        ++$allowedPerPattern[$allowedBy];
    }
}

echo \sprintf("%s: %d tests, %d skipped (%d allowed, %d unexpected)\n", $options['file'], $result['tests'], \count($result['skipped']), \count($result['skipped']) - \count($unexpected), \count($unexpected));
foreach ($allowedPerPattern as $pattern => $count) {
    echo \sprintf("  allowed %d by %s\n", $count, $pattern);
}

$failed = false;
if ($result['tests'] < $options['minTests']) {
    fwrite(\STDERR, \sprintf("Too few tests: %d, expected at least %d.\n", $result['tests'], $options['minTests']));
    $failed = true;
}
if ($unexpected !== []) {
    fwrite(\STDERR, "Skipped without being allowed (run PHPUnit with --display-skipped --display-incomplete for the reasons):\n");
    foreach ($unexpected as $test) {
        fwrite(\STDERR, '  ' . $test . "\n");
    }
    $failed = true;
}

exit($failed ? 1 : 0);
