/*
 * R13 (FEAT-0002): every snippet file pair has the same keys in English and German.
 * Generic: finds every en-GB/de-DE pair below src/ and examples/ (administration
 * `.../en-GB.json` at any depth, storefront `.../<name>.en-GB.json`), so new components
 * that own snippet files are covered without changing this test.
 * A pair also fails when a value is an empty (or whitespace-only) string or not a string,
 * so an untranslated placeholder counts as missing.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = fileURLToPath(new URL('../../', import.meta.url));
const SEARCH_DIRS = ['src', 'examples'];
const SKIP_DIRS = new Set(['node_modules', 'public', 'dist', 'vendor', '.git']);
const LOCALE_FILE = /^(?:(.+)\.)?(en-GB|de-DE)\.json$/;

function findSnippetFiles(dir, found = []) {
    for (const entry of readdirSync(dir, { withFileTypes: true })) {
        if (entry.isDirectory()) {
            if (!SKIP_DIRS.has(entry.name)) {
                findSnippetFiles(join(dir, entry.name), found);
            }
        } else if (LOCALE_FILE.test(entry.name)) {
            found.push(join(dir, entry.name));
        }
    }

    return found;
}

/** Leaf paths ("a.b.c") of a snippet tree; non-string leaves are reported as problems. */
export function flattenKeys(tree, prefix = '', problems = []) {
    const keys = [];

    for (const [key, value] of Object.entries(tree)) {
        const path = prefix === '' ? key : `${prefix}.${key}`;

        if (value !== null && typeof value === 'object' && !Array.isArray(value)) {
            keys.push(...flattenKeys(value, path, problems));
        } else {
            if (typeof value !== 'string' || value.trim() === '') {
                problems.push(`${path}: not a non-empty string`);
            }
            keys.push(path);
        }
    }

    return keys;
}

/** Differences between two snippet trees, as readable lines (empty when in parity). */
export function parityProblems(en, de) {
    const problems = [];
    const enKeys = new Set(flattenKeys(en, '', problems));
    const deKeys = new Set(flattenKeys(de, '', problems));

    for (const key of enKeys) if (!deKeys.has(key)) problems.push(`${key}: only in en-GB`);
    for (const key of deKeys) if (!enKeys.has(key)) problems.push(`${key}: only in de-DE`);

    return problems;
}

function snippetPairs() {
    const files = SEARCH_DIRS.flatMap((dir) => findSnippetFiles(join(ROOT, dir)));
    const pairs = new Map();

    for (const file of files) {
        const [, base = ''] = file.split('/').pop().match(LOCALE_FILE);
        const locale = file.endsWith('en-GB.json') ? 'en' : 'de';
        const id = join(file, '..', base);
        pairs.set(id, { ...pairs.get(id), [locale]: file });
    }

    return [...pairs.values()];
}

test('parity check itself: a key in only one language is reported', () => {
    assert.deepEqual(parityProblems({ a: { b: 'x', c: 'y' } }, { a: { b: 'x', c: 'y' } }), []);
    assert.deepEqual(parityProblems({ a: { b: 'x', c: 'y' } }, { a: { b: 'x' } }), ['a.c: only in en-GB']);
    assert.deepEqual(parityProblems({ a: 'x' }, { a: 'x', d: { e: 'z' } }), ['d.e: only in de-DE']);
    assert.deepEqual(parityProblems({ a: '' }, { a: 'x' }), ['a: not a non-empty string']);
});

test('snippet files are found for administration and storefront', () => {
    const files = snippetPairs().flatMap((pair) => [pair.en, pair.de]).filter(Boolean).map((file) => relative(ROOT, file));

    for (const expected of [
        'src/Resources/app/administration/src/box-settings/snippet/en-GB.json',
        'src/Resources/app/administration/src/module/mn-recommendations/snippet/de-DE.json',
        'src/Resources/app/administration/src/cms/snippet/en-GB.json',
        'src/Resources/app/administration/src/extension/snippet/de-DE.json',
        'src/Resources/snippet/mn-recommendations.en-GB.json',
        'src/Resources/snippet/mn-recommendations-cookie.de-DE.json',
    ]) {
        assert.ok(files.includes(expected), `${expected} not found`);
    }
});

for (const pair of snippetPairs()) {
    const name = relative(ROOT, pair.en ?? pair.de).replace(/en-GB|de-DE/, '{en-GB,de-DE}');

    test(`snippet parity: ${name}`, () => {
        assert.ok(pair.en, `${name}: en-GB file missing`);
        assert.ok(pair.de, `${name}: de-DE file missing`);

        const en = JSON.parse(readFileSync(pair.en, 'utf8'));
        const de = JSON.parse(readFileSync(pair.de, 'utf8'));

        assert.deepEqual(parityProblems(en, de), []);
    });
}
