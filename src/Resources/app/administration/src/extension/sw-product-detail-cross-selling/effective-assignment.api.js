const ApiService = Shopware.Classes.ApiService;

/**
 * Client for GET /api/_action/mn-recommendations/effective-assignment/{productId}
 * (needs product:read): {productId, salesChannelId, source, setupIds, category}.
 */
export default class EffectiveAssignmentApi extends ApiService {
    constructor(httpClient, loginService) {
        super(httpClient, loginService, 'mn-recommendations');
    }

    get(productId, salesChannelId = null) {
        const params = salesChannelId ? { salesChannelId: salesChannelId.toLowerCase() } : {};

        return this.httpClient
            .get(`_action/mn-recommendations/effective-assignment/${productId.toLowerCase()}`, {
                params,
                headers: {
                    ...this.getBasicHeaders(),
                    'sw-language-id': Shopware.Context.api.languageId,
                },
            })
            .then((response) => ApiService.handleResponse(response));
    }
}
