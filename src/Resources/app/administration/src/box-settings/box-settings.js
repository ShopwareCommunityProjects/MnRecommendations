/*
 * Box settings v1: which parts a recommendation product box shows and its size.
 * Mirrors Mn\Recommendations\Core\BoxSettings (architecture.md of FEAT-0002, section 1):
 *   {"v": 1, "size": "normal" | "compact", "parts": [<subset of PARTS>]}
 * `null` means "not customised": the storefront renders the FEAT-0001 boxes unchanged.
 * A value of another version is never reinterpreted (as type configs, R24).
 * Pure helpers (no Shopware globals), so they can be tested in node.
 */

export const VERSION = 1;

export const PARTS = Object.freeze(['image', 'name', 'price', 'rating', 'variantCharacteristics', 'addToCart']);

export const SIZES = Object.freeze(['normal', 'compact']);

/** A box needs at least one of these parts, so it stays recognisable and clickable. */
export const IDENTIFYING_PARTS = Object.freeze(['name', 'image']);

export const ERROR_NAME_OR_IMAGE_REQUIRED = 'mn-recommendations.boxSettings.errors.nameOrImageRequired';

export const ERROR_INVALID = 'mn-recommendations.boxSettings.errors.invalid';

const SNIPPET_PREFIX = 'mn-recommendations.boxSettings';

function isPlainObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

/** The value the editor starts with when the merchandiser switches customising on. */
export function defaultBoxSettings() {
    return { v: VERSION, size: 'normal', parts: [...PARTS] };
}

/** True for `null` (not customised) and for any value of version 1. */
export function isSupported(value) {
    return value === null || value === undefined || (isPlainObject(value) && value.v === VERSION);
}

/**
 * Same semantics as BoxSettings::fromArray(): `null` for null, a non-object or a version
 * other than 1. Unknown parts are dropped, an unknown size becomes "normal", and without
 * name and image the name is added. Parts come back in PARTS order, without duplicates.
 */
export function normalize(value) {
    if (!isPlainObject(value) || value.v !== VERSION) {
        return null;
    }

    const given = Array.isArray(value.parts) ? value.parts : [];
    const needsName = !IDENTIFYING_PARTS.some((part) => given.includes(part));
    const parts = PARTS.filter((part) => given.includes(part) || (needsName && part === 'name'));

    return {
        v: VERSION,
        size: SIZES.includes(value.size) ? value.size : 'normal',
        parts,
    };
}

/**
 * Same semantics as BoxSettings::validate() for writes: a list of error keys, empty when valid.
 * `null` (not customised) is valid. Structure errors (not an object, wrong "v", unknown size
 * or part, parts not a list) give ERROR_INVALID; a list without name and image gives
 * ERROR_NAME_OR_IMAGE_REQUIRED.
 */
export function validate(value) {
    if (value === null || value === undefined) {
        return [];
    }

    if (!isPlainObject(value) || value.v !== VERSION) {
        return [ERROR_INVALID];
    }

    const errors = [];
    const parts = value.parts;

    if (!SIZES.includes(value.size) || !Array.isArray(parts) || parts.some((part) => !PARTS.includes(part))) {
        errors.push(ERROR_INVALID);
    }

    if (Array.isArray(parts) && !IDENTIFYING_PARTS.some((part) => parts.includes(part))) {
        errors.push(ERROR_NAME_OR_IMAGE_REQUIRED);
    }

    return errors;
}

/**
 * Whether the part may be switched off: never the last of name and image (R1).
 * A part that isn't selected can always be "deselected" (nothing changes).
 */
export function canDeselect(value, part) {
    const settings = normalize(value);

    if (settings === null || !IDENTIFYING_PARTS.includes(part) || !settings.parts.includes(part)) {
        return true;
    }

    return IDENTIFYING_PARTS.some((other) => other !== part && settings.parts.includes(other));
}

/**
 * A copy with the part switched on or off (normalized). Returns `null` if the change is
 * refused (see canDeselect) or the value is not editable (not version 1).
 */
export function withPart(value, part, selected) {
    const settings = normalize(value);

    if (settings === null || !PARTS.includes(part)) {
        return null;
    }

    if (!selected && !canDeselect(settings, part)) {
        return null;
    }

    const parts = selected
        ? [...settings.parts, part]
        : settings.parts.filter((current) => current !== part);

    return normalize({ ...settings, parts });
}

/** A copy with another size (normalized), or `null` if the value is not editable. */
export function withSize(value, size) {
    const settings = normalize(value);

    if (settings === null) {
        return null;
    }

    return normalize({ ...settings, size });
}

export function sizeLabelKey(size) {
    return `${SNIPPET_PREFIX}.size.${size}`;
}

export function partLabelKey(part) {
    return `${SNIPPET_PREFIX}.parts.${part}`;
}

/**
 * One-line summary for lists: "Default" when not customised (or not readable, which the
 * storefront also renders as default), else "<Size> · <Part>, <Part>, ...".
 * `translate` is the administration's $t (or any key => text function).
 */
export function summary(value, translate) {
    const settings = normalize(value);

    if (settings === null) {
        return translate(`${SNIPPET_PREFIX}.summary.default`);
    }

    const parts = settings.parts.map((part) => translate(partLabelKey(part))).join(', ');

    return `${translate(sizeLabelKey(settings.size))} · ${parts}`;
}
