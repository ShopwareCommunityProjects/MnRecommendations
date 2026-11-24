const { PluginBaseClass } = window;

/**
 * Fills a recommendations placeholder (`[data-mn-recommendation-widget]`) from the uncached
 * widget route, for shopper-specific recommendations on HTTP-cached pages.
 *
 * - With `data-mn-requires-cookie="<name>"` and no such cookie (no consent), it sends no
 *   request and removes the placeholder.
 * - 204 (nothing to show), an error or a failed request: the placeholder removes itself (R20)
 *   and dispatches `mn-recommendation-widget:removed` (bubbling) on its former parent.
 * - Otherwise the returned HTML replaces the placeholder's content and the storefront plugins
 *   in it (product slider, add to cart) are initialised.
 *
 * Options (data-mn-recommendation-widget-options): { url }
 */
export default class MnRecommendationWidget extends PluginBaseClass {
    static options = {
        url: '',
    };

    init() {
        const requiredCookie = this.el.getAttribute('data-mn-requires-cookie');
        if (requiredCookie && !MnRecommendationWidget.hasCookie(requiredCookie)) {
            this._remove();

            return;
        }

        if (!this.options.url) {
            this._remove();

            return;
        }

        this.loading = this._load();
    }

    async _load() {
        try {
            const response = await fetch(this.options.url, {
                method: 'GET',
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });

            if (response.status !== 200) {
                this._remove();

                return;
            }

            const html = (await response.text()).trim();
            if (html === '') {
                this._remove();

                return;
            }

            this._replace(html);
        } catch (error) {
            this._remove();
        }
    }

    _replace(html) {
        // no longer a placeholder: a later initializePlugins() must not load it again
        this.el.removeAttribute('data-mn-recommendation-widget');
        this.el.removeAttribute('data-mn-requires-cookie');
        this.el.classList?.remove('mn-recommendations-placeholder');
        this.el.innerHTML = html;

        const { PluginManager } = window;
        if (typeof PluginManager.initializePluginsInParentElement === 'function') {
            PluginManager.initializePluginsInParentElement(this.el);
        } else {
            PluginManager.initializePlugins();
        }

        this.$emitter.publish('MnRecommendationWidget/loaded', { el: this.el });
    }

    _remove() {
        const parent = this.el.parentNode;
        this.el.remove();
        // lets a surrounding MnRecommendationTabs drop the tab of this placeholder
        parent?.dispatchEvent?.(new CustomEvent('mn-recommendation-widget:removed', { bubbles: true }));
    }

    static hasCookie(name) {
        return String(document.cookie || '')
            .split(';')
            .some((pair) => {
                const index = pair.indexOf('=');
                const key = (index === -1 ? pair : pair.slice(0, index)).trim();
                const value = index === -1 ? '' : pair.slice(index + 1).trim();

                return key === name && value !== '';
            });
    }
}
