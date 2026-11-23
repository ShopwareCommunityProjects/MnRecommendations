/*
 * Pure helpers for the registry endpoints and their labels (no Shopware globals,
 * so they can be tested in node).
 */

export const TYPE_LABEL_PREFIX = 'mn-recommendations.types.';
export const TYPE_CONFIG_COMPONENT_PREFIX = 'mn-recommendations-type-config-';

function list(payload) {
    if (Array.isArray(payload)) {
        return payload;
    }

    if (payload && typeof payload === 'object' && Array.isArray(payload.data)) {
        return payload.data;
    }

    return [];
}

export function normalizeTypes(payload) {
    return list(payload)
        .filter((type) => type && typeof type.name === 'string' && type.name !== '')
        .map((type) => ({
            name: type.name,
            labelSnippet: type.labelSnippet || `${TYPE_LABEL_PREFIX}${type.name}.label`,
            configComponent: type.configComponent || `${TYPE_CONFIG_COMPONENT_PREFIX}${type.name}`,
            isShopperSpecific: !!type.isShopperSpecific,
            requiresSourceProduct: !!type.requiresSourceProduct,
        }));
}

export function normalizePlacements(payload) {
    return list(payload)
        .filter((placement) => placement && typeof placement.name === 'string' && placement.name !== '')
        .map((placement) => ({
            name: placement.name,
            labelSnippet: placement.labelSnippet || '',
            supportsSalesChannelSwitch: placement.supportsSalesChannelSwitch !== false,
            allowedTypes: Array.isArray(placement.allowedTypes) ? placement.allowedTypes : null,
        }));
}

/**
 * Translates a snippet key, falling back to the technical name when the key is
 * unknown (e.g. a third-party type without admin snippets).
 */
export function label(translate, exists, snippetKey, fallback) {
    if (snippetKey && exists(snippetKey)) {
        return translate(snippetKey);
    }

    return fallback;
}

export function isTypeAllowed(placement, typeName) {
    return placement.allowedTypes === null || placement.allowedTypes.includes(typeName);
}
