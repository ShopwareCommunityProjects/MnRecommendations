/*
 * Recommendation type metadata for the element config, from the admin registry endpoint
 * GET /api/_action/mn-recommendations/types (name, label snippet, requiresSourceProduct, ...).
 * The built-in values are a fallback while the endpoint can't be reached, so the
 * source-less page hint (resolved Q2) still works for the built-in types.
 */
const BUILT_IN_TYPES = {
    recentlyViewed: { name: 'recentlyViewed', label: null, requiresSourceProduct: false },
    alsoBought: { name: 'alsoBought', label: null, requiresSourceProduct: true },
    ruleBased: { name: 'ruleBased', label: null, requiresSourceProduct: true },
};

let typesPromise = null;

function normalize(payload) {
    let list = payload;

    if (list && !Array.isArray(list) && typeof list === 'object') {
        list = list.data ?? list.types ?? Object.values(list);
    }

    const types = {};

    (Array.isArray(list) ? list : []).forEach((type) => {
        if (!type || typeof type.name !== 'string') {
            return;
        }

        types[type.name] = {
            name: type.name,
            label: type.label ?? type.labelSnippet ?? null,
            requiresSourceProduct: !!type.requiresSourceProduct,
        };
    });

    return types;
}

export function loadTypes() {
    if (typesPromise) {
        return typesPromise;
    }

    const httpClient = Shopware.Application.getContainer('init').httpClient;
    const token = Shopware.Service('loginService').getToken();

    typesPromise = httpClient
        .get('_action/mn-recommendations/types', {
            headers: {
                Accept: 'application/json',
                Authorization: `Bearer ${token}`,
            },
        })
        .then((response) => ({ ...BUILT_IN_TYPES, ...normalize(response.data) }))
        .catch(() => {
            // Retry on the next element config that opens.
            typesPromise = null;

            return { ...BUILT_IN_TYPES };
        });

    return typesPromise;
}

export function requiresSourceProduct(types, typeName) {
    return !!(types?.[typeName] ?? BUILT_IN_TYPES[typeName])?.requiresSourceProduct;
}
