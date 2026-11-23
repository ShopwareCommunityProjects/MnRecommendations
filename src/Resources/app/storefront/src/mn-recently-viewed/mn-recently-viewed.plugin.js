const { PluginBaseClass } = window;

/**
 * Recently viewed products (R1, R2, R4): records product views in the background
 * and clears the list when the shopper revokes consent. Attached once per page by
 * base.html.twig (`[data-mn-recently-viewed]`), independent of any recommendation block.
 *
 * - On a product page (option `productId`) with the consent cookie `mn-recently-viewed`
 *   it sends POST `recordUrl` with `productId`. Without consent it sends nothing.
 *   Product pages are HTTP-cached, so the view can't be recorded while rendering them.
 * - On Shopware's cookie-configuration update (`CookieConfiguration_Update`):
 *   - consent revoked: DELETE `clearUrl` (expires the guest list, deletes a customer's list);
 *   - consent given on a product page: records that product, so recording starts with it.
 *
 * The server checks the consent cookie again on every write.
 *
 * Options (data-mn-recently-viewed-options): { productId, recordUrl, clearUrl }
 */
export default class MnRecentlyViewed extends PluginBaseClass {
    static CONSENT_COOKIE = 'mn-recently-viewed';

    static COOKIE_CONFIGURATION_UPDATE = 'CookieConfiguration_Update';

    static options = {
        productId: null,
        recordUrl: '',
        clearUrl: '',
    };

    init() {
        this._onCookieConfigurationUpdate = this._onCookieConfigurationUpdate.bind(this);
        document.$emitter?.subscribe(MnRecentlyViewed.COOKIE_CONFIGURATION_UPDATE, this._onCookieConfigurationUpdate);

        if (MnRecentlyViewed.hasConsent()) {
            this.pending = this.record();
        }
    }

    /**
     * Records the current product. Resolves to true when a request was sent and accepted.
     */
    async record() {
        const { productId, recordUrl } = this.options;
        if (!productId || !recordUrl) {
            return false;
        }

        return this._send('POST', recordUrl, new URLSearchParams({ productId }).toString());
    }

    /**
     * Deletes the shopper's list on the server.
     */
    async clear() {
        if (!this.options.clearUrl) {
            return false;
        }

        return this._send('DELETE', this.options.clearUrl, null);
    }

    _onCookieConfigurationUpdate(event) {
        const updated = event?.detail ?? {};
        if (!Object.prototype.hasOwnProperty.call(updated, MnRecentlyViewed.CONSENT_COOKIE)) {
            return;
        }

        this.pending = updated[MnRecentlyViewed.CONSENT_COOKIE] ? this.record() : this.clear();
    }

    async _send(method, url, body) {
        const headers = { 'X-Requested-With': 'XMLHttpRequest' };
        if (body !== null) {
            headers['Content-Type'] = 'application/x-www-form-urlencoded';
        }

        try {
            const response = await fetch(url, {
                method,
                credentials: 'same-origin',
                headers,
                body,
                keepalive: true,
            });

            return response.ok;
        } catch (error) {
            // best effort: a lost view is not worth an error for the shopper
            return false;
        }
    }

    static hasConsent() {
        return String(document.cookie || '')
            .split(';')
            .some((pair) => {
                const index = pair.indexOf('=');
                const key = (index === -1 ? pair : pair.slice(0, index)).trim();
                const value = index === -1 ? '' : pair.slice(index + 1).trim();

                return key === MnRecentlyViewed.CONSENT_COOKIE && value !== '';
            });
    }
}
