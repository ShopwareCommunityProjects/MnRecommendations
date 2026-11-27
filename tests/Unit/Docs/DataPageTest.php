<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Docs;

use Mn\Recommendations\MnRecommendations;
use PHPUnit\Framework\TestCase;

/**
 * docs/data-and-privacy.md lists every piece of data the code stores (R10,
 * LRN-0044): one case per kind of data. The expected items come from the
 * code (MnRecommendations::TABLES, the cookie names and storage keys in the
 * sources, the order tables of the migrations), never from a copy, so a new
 * table, cookie, storage key or order column fails here until the page has it.
 */
class DataPageTest extends TestCase
{
    private const PAGE = 'docs/data-and-privacy.md';

    public function testEveryTableIsListedWithPurposePersonalDataRetentionAndConsent(): void
    {
        $rows = self::tableRows(self::section('Database tables'));

        $listed = array_keys($rows);
        $expected = MnRecommendations::TABLES;
        sort($listed);
        sort($expected);
        static::assertSame($expected, $listed, 'the page lists exactly the tables of MnRecommendations::TABLES');

        foreach ($rows as $table => $cells) {
            static::assertCount(4, $cells, $table . ': purpose, personal data, retention, consent');
            foreach ($cells as $cell) {
                static::assertNotSame('', $cell, $table . ' has an empty cell');
            }
        }
    }

    public function testEveryCookieIsListedWithPurposeContentsRetentionAndConsent(): void
    {
        // positive control: the scanner finds the forms the sources use
        static::assertSame(
            ['mn-a', 'mn-b', 'mn-c', 'mn-d'],
            self::cookieNames([
                'x.js' => "static CONSENT_COOKIE = 'mn-a';\nstatic COOKIE_CONFIGURATION_UPDATE = 'CookieConfiguration_Update';",
                'y.php' => "public const ORIGIN_COOKIE = 'mn-b';",
                'GuestCookie.php' => "public const NAME = 'mn-c';",
                'z.twig' => "requiresCookie: 'mn-d'",
            ]),
        );

        $found = self::cookieNames(self::sources(['php', 'js', 'twig']));
        static::assertNotSame([], $found, 'the sources define cookies');

        $rows = self::tableRows(self::section('Cookies'));
        $listed = array_keys($rows);
        sort($listed);
        static::assertSame($found, $listed, 'the page lists exactly the cookies in the sources');

        foreach ($rows as $cookie => $cells) {
            static::assertCount(4, $cells, $cookie . ': purpose, contents, retention, consent');
            foreach ($cells as $cell) {
                static::assertNotSame('', $cell, $cookie . ' has an empty cell');
            }
        }
    }

    public function testEveryBrowserStorageKeyIsListed(): void
    {
        // positive control: the scanner finds keys and refuses uses it can't read
        static::assertSame(['mn-k1', 'mn-k2', 'mn-k3'], self::storageKeys([
            'a.js' => "// localStorage.setItem('commented', 1)\nwindow.localStorage.setItem('mn-k1', v);\nsessionStorage.getItem(\"mn-k2\");\nStorage.removeItem('mn-k3');",
        ]));
        static::assertSame([null], self::storageKeys(['b.js' => 'localStorage.setItem(key, v);']));

        $found = self::storageKeys(self::sources(['js', 'ts'], 'src/Resources/app'));
        static::assertNotContains(null, $found, 'every storage use names its key as a literal, so the page can be checked');

        $section = self::section('Browser storage');
        $listed = array_keys(self::tableRows($section));
        sort($listed);
        static::assertSame($found, $listed, 'the page lists exactly the storage keys in the sources');

        if ($found === []) {
            static::assertStringContainsString('`localStorage`', $section);
            static::assertStringContainsString('`sessionStorage`', $section);
            static::assertMatchesRegularExpression('/^None\./m', $section, 'the page states that nothing is stored');
        }
    }

    public function testEveryOrderTableAndItsFieldsAreListed(): void
    {
        $orderTables = [];
        foreach (self::createdTables() as $table => $definition) {
            if (preg_match('/REFERENCES\s+`(order|order_line_item)`/', $definition) === 1) {
                $orderTables[$table] = $definition;
            }
        }
        static::assertNotSame([], $orderTables, 'a migration references orders');

        $section = self::section('Order data');
        $fields = array_merge(...array_map(
            static fn (string $key): array => array_map(static fn (string $f): string => trim($f, ' `'), explode(',', $key)),
            array_keys(self::tableRows($section)),
        ));

        foreach ($orderTables as $table => $definition) {
            static::assertStringContainsString('`' . $table . '`', $section);
            preg_match_all('/^\s*`(\w+)`\s+[A-Z]/m', $definition, $columns);
            static::assertNotSame([], $columns[1], $table . ' has columns');
            foreach ($columns[1] as $column) {
                static::assertContains($column, $fields, $table . '.' . $column . ' is described in "Order data"');
            }
        }
    }

    private static function root(): string
    {
        return \dirname(__DIR__, 3);
    }

    /**
     * The text of the page's "## <heading>" section, up to the next "## ".
     */
    private static function section(string $heading): string
    {
        $page = file_get_contents(self::root() . '/' . self::PAGE);
        static::assertIsString($page);
        $parts = preg_split('/^## /m', $page) ?: [];
        foreach ($parts as $part) {
            if (str_starts_with($part, $heading . "\n")) {
                return $part;
            }
        }
        static::fail('section "' . $heading . '" not found in ' . self::PAGE);
    }

    /**
     * Markdown table rows whose first cell is a code span: first cell => the other cells.
     *
     * @return array<string, list<string>>
     */
    private static function tableRows(string $section): array
    {
        $rows = [];
        foreach (explode("\n", $section) as $line) {
            if (preg_match('/^\|\s*(`[^|]+)\|(.*)\|\s*$/', $line, $match) !== 1) {
                continue;
            }
            $key = trim($match[1]);
            if (preg_match('/^`[^`]+`$/', $key) === 1) {
                $key = trim($key, '`');
            }
            $rows[$key] = array_map('trim', explode('|', $match[2]));
        }

        return $rows;
    }

    /**
     * @param list<string> $extensions
     *
     * @return array<string, string> path => contents
     */
    private static function sources(array $extensions, string $dir = 'src'): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root() . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            \assert($file instanceof \SplFileInfo);
            $path = $file->getPathname();
            // built assets are generated from the sources
            if (str_contains($path, '/Resources/public/') || str_contains($path, '/storefront/dist/') || !\in_array($file->getExtension(), $extensions, true)) {
                continue;
            }
            $files[$path] = (string) file_get_contents($path);
        }

        return $files;
    }

    /**
     * Cookie names in the sources: constants named *COOKIE*, NAME in *Cookie.php
     * classes, and Twig's requiresCookie. Only cookie-like values (lowercase,
     * digits, hyphens), so event names such as CookieConfiguration_Update don't count.
     *
     * @param array<string, string> $files
     *
     * @return list<string>
     */
    private static function cookieNames(array $files): array
    {
        $names = [];
        foreach ($files as $path => $source) {
            $patterns = ['/\b\w*COOKIE\w*\s*=\s*[\'"]([^\'"]+)[\'"]/', '/requiresCookie\s*:\s*[\'"]([^\'"]+)[\'"]/'];
            if (str_ends_with($path, 'Cookie.php')) {
                $patterns[] = '/const\s+NAME\s*=\s*\'([^\']+)\'/';
            }
            foreach ($patterns as $pattern) {
                preg_match_all($pattern, $source, $matches);
                foreach ($matches[1] as $name) {
                    if (preg_match('/^[a-z0-9-]+$/', $name) === 1) {
                        $names[$name] = true;
                    }
                }
            }
        }
        $names = array_keys($names);
        sort($names);

        return $names;
    }

    /**
     * Keys used with localStorage, sessionStorage or Shopware's storage helper,
     * comments removed. A use without a literal key yields null.
     *
     * @param array<string, string> $files
     *
     * @return list<string|null>
     */
    private static function storageKeys(array $files): array
    {
        $keys = [];
        foreach ($files as $source) {
            $code = (string) preg_replace(['#/\*.*?\*/#s', '#(^|[^:])//[^\n]*#'], ['', '$1'], $source);
            preg_match_all('/\b(?:localStorage|sessionStorage|Storage)\b\s*(?:\.\s*(?:setItem|getItem|removeItem)\s*\(\s*([\'"])([^\'"]+)\1|\[\s*([\'"])([^\'"]+)\3|())/', $code, $matches, \PREG_SET_ORDER);
            foreach ($matches as $match) {
                $key = ($match[2] ?? '') !== '' ? $match[2] : (($match[4] ?? '') !== '' ? $match[4] : null);
                $keys[$key ?? "\0"] = $key;
            }
        }
        $keys = array_values($keys);
        usort($keys, static fn (?string $a, ?string $b): int => strcmp((string) $a, (string) $b));

        return $keys;
    }

    /**
     * The migrations' tables: table => column and key definitions from CREATE TABLE,
     * plus one "`column` TYPE" line per column a later ALTER TABLE `<table>` ADD [COLUMN] adds.
     *
     * @return array<string, string>
     */
    private static function createdTables(): array
    {
        $sources = self::sources(['php'], 'src/Migration');
        $tables = [];
        foreach ($sources as $source) {
            preg_match_all('/CREATE TABLE IF NOT EXISTS `(\w+)` \((.*?)\)\s*ENGINE=/s', $source, $matches, \PREG_SET_ORDER);
            foreach ($matches as $match) {
                $tables[$match[1]] = $match[2];
            }
        }
        static::assertNotSame([], $tables, 'migrations create tables');

        foreach ($sources as $source) {
            // the statement runs to the end of its PHP string literal
            preg_match_all('/ALTER TABLE `(\w+)`([^\'"]*)/', $source, $statements, \PREG_SET_ORDER);
            foreach ($statements as $statement) {
                preg_match_all('/\bADD\s+(?:COLUMN\s+)?`(\w+)`\s+([A-Z]+)/', $statement[2], $columns, \PREG_SET_ORDER);
                foreach ($columns as $column) {
                    $tables[$statement[1]] = ($tables[$statement[1]] ?? '') . "\n`" . $column[1] . '` ' . $column[2];
                }
            }
        }

        return $tables;
    }
}
