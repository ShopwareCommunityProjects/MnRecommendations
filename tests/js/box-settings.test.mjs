import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    PARTS,
    SIZES,
    VERSION,
    ERROR_INVALID,
    ERROR_NAME_OR_IMAGE_REQUIRED,
    defaultBoxSettings,
    isSupported,
    normalize,
    validate,
    canDeselect,
    withPart,
    withSize,
    summary,
} from '../../src/Resources/app/administration/src/box-settings/box-settings.js';

const SNIPPET_DIR = new URL('../../src/Resources/app/administration/src/box-settings/snippet/', import.meta.url);

function lookup(tree, key) {
    return key.split('.').reduce((node, segment) => (node && typeof node === 'object' ? node[segment] : undefined), tree);
}

function translatorFor(locale) {
    const tree = JSON.parse(readFileSync(new URL(`${locale}.json`, SNIPPET_DIR), 'utf8'));

    return (key) => {
        const text = lookup(tree, key);
        assert.equal(typeof text, 'string', `missing ${locale} snippet ${key}`);

        return text;
    };
}

test('contract: part and size names equal architecture.md section 1 (Core\\BoxSettings)', () => {
    assert.deepEqual([...PARTS], ['image', 'name', 'price', 'rating', 'variantCharacteristics', 'addToCart']);
    assert.deepEqual([...SIZES], ['normal', 'compact']);
    assert.equal(VERSION, 1);
    assert.equal(ERROR_NAME_OR_IMAGE_REQUIRED, 'mn-recommendations.boxSettings.errors.nameOrImageRequired');
    assert.equal(ERROR_INVALID, 'mn-recommendations.boxSettings.errors.invalid');
    assert.ok(Object.isFrozen(PARTS) && Object.isFrozen(SIZES));
});

test('defaultBoxSettings: normal with all six parts, a fresh copy each time', () => {
    const value = defaultBoxSettings();
    assert.deepEqual(value, { v: 1, size: 'normal', parts: [...PARTS] });
    value.parts.pop();
    assert.equal(defaultBoxSettings().parts.length, 6);
    assert.deepEqual(validate(defaultBoxSettings()), []);
});

test('normalize: null and legacy (not customised) values give null', () => {
    assert.equal(normalize(null), null);
    assert.equal(normalize(undefined), null);
    // FEAT-0001 element slots have no key or an empty config value.
    assert.equal(normalize({}), null);
    assert.equal(normalize(''), null);
    assert.equal(normalize('compact'), null);
    assert.equal(normalize(['image', 'name']), null);
});

test('normalize: other versions are never reinterpreted', () => {
    assert.equal(normalize({ v: 2, size: 'compact', parts: ['image'] }), null);
    assert.equal(normalize({ v: '1', size: 'compact', parts: ['image'] }), null);
    assert.equal(normalize({ size: 'compact', parts: ['image'] }), null);
    assert.equal(isSupported(null), true);
    assert.equal(isSupported({ v: 1 }), true);
    assert.equal(isSupported({ v: 2 }), false);
    assert.equal(isSupported('x'), false);
});

test('normalize: unknown parts dropped, unknown size becomes normal, canonical order, no duplicates', () => {
    assert.deepEqual(
        normalize({ v: 1, size: 'huge', parts: ['price', 'sparkles', 'image', 'price', 'name'] }),
        { v: 1, size: 'normal', parts: ['image', 'name', 'price'] },
    );
    assert.deepEqual(normalize({ v: 1, size: 'compact', parts: ['addToCart', 'image'] }).parts, ['image', 'addToCart']);
    assert.equal(normalize({ v: 1, parts: ['name'] }).size, 'normal');
});

test('normalize: without name and image the name is added (as BoxSettings::fromArray)', () => {
    assert.deepEqual(normalize({ v: 1, size: 'compact', parts: ['price', 'rating'] }), { v: 1, size: 'compact', parts: ['name', 'price', 'rating'] });
    assert.deepEqual(normalize({ v: 1, size: 'normal', parts: [] }).parts, ['name']);
    assert.deepEqual(normalize({ v: 1, size: 'normal' }).parts, ['name']);
    assert.deepEqual(normalize({ v: 1, size: 'normal', parts: 'image' }).parts, ['name']);
    assert.deepEqual(normalize({ v: 1, size: 'normal', parts: ['image'] }).parts, ['image']);
});

test('validate: null is valid; name and image both off gives nameOrImageRequired', () => {
    assert.deepEqual(validate(null), []);
    assert.deepEqual(validate(undefined), []);
    assert.deepEqual(validate({ v: 1, size: 'compact', parts: ['image', 'name', 'price'] }), []);
    assert.deepEqual(validate({ v: 1, size: 'compact', parts: ['image'] }), []);
    assert.deepEqual(validate({ v: 1, size: 'compact', parts: ['name'] }), []);
    assert.deepEqual(validate({ v: 1, size: 'compact', parts: ['price', 'addToCart'] }), [ERROR_NAME_OR_IMAGE_REQUIRED]);
    assert.deepEqual(validate({ v: 1, size: 'normal', parts: [] }), [ERROR_NAME_OR_IMAGE_REQUIRED]);
});

test('validate: structure errors give invalid', () => {
    for (const value of ['x', 3, [], ['image'], { v: 2, size: 'normal', parts: ['name'] }, { size: 'normal', parts: ['name'] }]) {
        assert.deepEqual(validate(value), [ERROR_INVALID], JSON.stringify(value));
    }
    assert.deepEqual(validate({ v: 1, size: 'huge', parts: ['name'] }), [ERROR_INVALID]);
    assert.deepEqual(validate({ v: 1, parts: ['name'] }), [ERROR_INVALID]);
    assert.deepEqual(validate({ v: 1, size: 'normal', parts: ['name', 'sparkles'] }), [ERROR_INVALID]);
    assert.deepEqual(validate({ v: 1, size: 'normal' }), [ERROR_INVALID]);
    assert.deepEqual(validate({ v: 1, size: 'normal', parts: ['sparkles'] }), [ERROR_INVALID, ERROR_NAME_OR_IMAGE_REQUIRED]);
});

test('canDeselect: refuses the last of name and image, allows everything else', () => {
    const onlyName = { v: 1, size: 'compact', parts: ['name', 'price'] };
    const onlyImage = { v: 1, size: 'compact', parts: ['image', 'price'] };
    const both = { v: 1, size: 'compact', parts: ['image', 'name', 'price'] };

    assert.equal(canDeselect(onlyName, 'name'), false);
    assert.equal(canDeselect(onlyImage, 'image'), false);
    assert.equal(canDeselect(both, 'name'), true);
    assert.equal(canDeselect(both, 'image'), true);
    for (const part of ['price', 'rating', 'variantCharacteristics', 'addToCart']) {
        assert.equal(canDeselect(onlyName, part), true, part);
    }
    // Not selected: nothing to refuse.
    assert.equal(canDeselect(onlyName, 'image'), true);
    assert.equal(canDeselect(null, 'name'), true);
});

test('withPart and withSize: normalized copies, refusal gives null, input untouched', () => {
    const both = { v: 1, size: 'normal', parts: ['image', 'name'] };

    const withoutImage = withPart(both, 'image', false);
    assert.deepEqual(withoutImage, { v: 1, size: 'normal', parts: ['name'] });
    assert.equal(withPart(withoutImage, 'name', false), null);
    assert.deepEqual(withPart(withoutImage, 'addToCart', true).parts, ['name', 'addToCart']);
    assert.deepEqual(withPart(withoutImage, 'name', true).parts, ['name']);
    assert.equal(withPart(withoutImage, 'sparkles', true), null);
    assert.equal(withPart(null, 'name', true), null);
    assert.equal(withPart({ v: 2, parts: [] }, 'name', true), null);
    assert.deepEqual(both.parts, ['image', 'name']);

    assert.deepEqual(withSize(both, 'compact'), { v: 1, size: 'compact', parts: ['image', 'name'] });
    assert.equal(withSize(both, 'huge').size, 'normal');
    assert.equal(withSize(null, 'compact'), null);
});

test('summary: "Default" when not customised, else size and parts in both languages', () => {
    const en = translatorFor('en-GB');
    const de = translatorFor('de-DE');
    const compact = { v: 1, size: 'compact', parts: ['price', 'name', 'image'] };

    assert.equal(summary(null, en), 'Default');
    assert.equal(summary(null, de), 'Standard');
    assert.equal(summary({ v: 2, size: 'compact', parts: ['image'] }, en), 'Default');
    assert.equal(summary(compact, en), 'Compact · Image, Name, Price');
    assert.equal(summary(compact, de), 'Kompakt · Bild, Name, Preis');
    assert.equal(
        summary(defaultBoxSettings(), en),
        'Normal · Image, Name, Price, Rating, Variant characteristics, Add to cart button',
    );
    // Every label the editor and the summary use exists in both languages.
    for (const t of [en, de]) {
        for (const part of PARTS) t(`mn-recommendations.boxSettings.parts.${part}`);
        for (const size of SIZES) t(`mn-recommendations.boxSettings.size.${size}`);
        t(`global.error-codes.${ERROR_NAME_OR_IMAGE_REQUIRED}`);
        t(`global.error-codes.${ERROR_INVALID}`);
        t('mn-recommendations.boxSettings.unreadableValue');
        t('mn-recommendations.boxSettings.unsupportedVersion');
    }
});
