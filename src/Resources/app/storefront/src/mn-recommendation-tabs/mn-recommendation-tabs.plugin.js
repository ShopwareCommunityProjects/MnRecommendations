const { PluginBaseClass } = window;

/**
 * Tabs of the Shopping Experiences element (presentation "tabs", FEAT-0007), on
 * `[data-mn-recommendation-tabs]`. Tabs whose placeholder turned out empty (no consent,
 * no products) are removed; when the active tab goes, the first remaining one is shown;
 * the last remaining tab is shown as a plain slider without tabs; without any tab the
 * element is removed. Switching tabs and rebuilding sliders is done by Bootstrap and
 * core's CrossSelling plugin (data-cross-selling).
 */
export default class MnRecommendationTabs extends PluginBaseClass {
    init() {
        this.el.addEventListener('mn-recommendation-widget:removed', () => this._sync());
        this._sync();
    }

    _panes() {
        return Array.from(this.el.querySelectorAll('.tab-pane'));
    }

    _sync() {
        for (const pane of this._panes()) {
            if (pane.children.length === 0) {
                this._removeTab(pane);
            }
        }

        const panes = this._panes();
        if (panes.length === 0) {
            (this.el.closest('.cms-element-mn-recommendations') ?? this.el).remove();

            return;
        }
        if (panes.length === 1) {
            this._unwrap(panes[0]);

            return;
        }
        if (!panes.some((pane) => pane.classList.contains('active'))) {
            this._show(panes[0]);
        }
    }

    _removeTab(pane) {
        const link = this.el.querySelector(`[aria-controls="${pane.id}"]`);
        (link?.closest('.nav-item') ?? link)?.remove();
        pane.remove();
    }

    _show(pane) {
        const link = this.el.querySelector(`[aria-controls="${pane.id}"]`);
        const Tab = window.bootstrap?.Tab;
        if (link && Tab) {
            Tab.getOrCreateInstance(link).show();

            return;
        }
        pane.classList.add('show', 'active');
        link?.classList.add('active');
        link?.setAttribute('aria-selected', 'true');
    }

    // One setup left: its slider without tabs, as the element shows a single setup.
    _unwrap(pane) {
        const content = Array.from(pane.childNodes);
        this.el.replaceWith(...content);
        for (const node of content) {
            const slider = node.querySelector?.('[data-product-slider="true"]');
            const instance = slider && window.PluginManager.getPluginInstanceFromElement?.(slider, 'ProductSlider');
            instance?.rebuild?.();
        }
    }
}
