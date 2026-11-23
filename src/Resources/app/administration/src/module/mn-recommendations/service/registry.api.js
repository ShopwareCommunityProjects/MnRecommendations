/*
 * Reads the registered recommendation types and placements (built-in and those
 * of other extensions) from the admin API:
 *   GET /api/_action/mn-recommendations/types       (needs mn_recommendation_setup:read)
 *     [{name, labelSnippet, configComponent, isShopperSpecific, requiresSourceProduct}]
 *   GET /api/_action/mn-recommendations/placements  (needs mn_recommendation_placement_setting:read)
 *     [{name, labelSnippet, supportsSalesChannelSwitch, allowedTypes}]
 * Both lists are loaded once per admin session; a failed request is retried on the next call.
 */
import { normalizePlacements, normalizeTypes } from './registry.js';

const cache = {};

function get(path, normalize) {
    if (!cache[path]) {
        const httpClient = Shopware.Application.getContainer('init').httpClient;
        const token = Shopware.Service('loginService').getToken();

        cache[path] = httpClient
            .get(path, {
                headers: {
                    Accept: 'application/json',
                    Authorization: `Bearer ${token}`,
                },
            })
            .then((response) => normalize(response.data))
            .catch((error) => {
                delete cache[path];

                throw error;
            });
    }

    return cache[path];
}

export function loadTypes() {
    return get('_action/mn-recommendations/types', normalizeTypes);
}

export function loadPlacements() {
    return get('_action/mn-recommendations/placements', normalizePlacements);
}
