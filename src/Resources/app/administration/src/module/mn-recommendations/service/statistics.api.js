/*
 * The statistics endpoints of the admin API (FEAT-0004; contract in
 * src/Controller/Admin/StatisticsController.php). All need the privilege
 * mn_recommendation_statistics:read, the order origins also order:read.
 *   POST /api/_action/mn-recommendations/statistics                 tables and series of a filter
 *   GET  /api/_action/mn-recommendations/statistics/setup/{setupId} a setup's last 30 days (R18)
 *   GET  /api/_action/mn-recommendations/statistics/order/{orderId} origins of an order's lines (R19)
 */

function client() {
    return {
        httpClient: Shopware.Application.getContainer('init').httpClient,
        headers: {
            Accept: 'application/json',
            Authorization: `Bearer ${Shopware.Service('loginService').getToken()}`,
        },
    };
}

export function loadStatistics(body) {
    const { httpClient, headers } = client();

    return httpClient
        .post('_action/mn-recommendations/statistics', body, { headers })
        .then((response) => response.data);
}

export function loadSetupSummary(setupId) {
    const { httpClient, headers } = client();

    return httpClient
        .get(`_action/mn-recommendations/statistics/setup/${setupId}`, { headers })
        .then((response) => response.data);
}

export function loadOrderOrigins(orderId) {
    const { httpClient, headers } = client();

    return httpClient
        .get(`_action/mn-recommendations/statistics/order/${orderId}`, { headers })
        .then((response) => response.data ?? {});
}
