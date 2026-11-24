import { createBrowserOriginStore, CONSENT_COOKIE } from './origin-store';
import { createImpressionCounter, impressionKey, THRESHOLDS, visibleRatio } from './impressions';

const { PluginBaseClass } = window;

export const ELEMENT_PLACEMENT = 'mn-recommendations';
export const BEACON_VERSION = 1;
export const BEACON_MAX_EVENTS = 50;
export const QUIET_MS = 3000;

const ROOT_SELECTOR = '.mn-recommendations';
const ITEM_SELECTOR = '[data-mn-recommendation-product]';
const ID_PATTERN = /^[0-9a-fA-F]{32}$/;
const PLACEMENT_PATTERN = /^[A-Za-z0-9_.-]{1,64}$/;

/**
 * The beacon body v1 (internal; shared fixture tests/fixtures/tracking/beacon.json, parsed by
 * Tracking\BeaconParser): {"v":1,"e":[{"t":"i|c|a","s":"<setup id>","p":"<placement>","g":"<page type>"}]}.
 *
 * @param {{ type: string, setupId: string, placement: string, pageType: string }[]} events
 */
export function formatBeacon(events) {
    return JSON.stringify({
        v: BEACON_VERSION,
        e: events.map(({ type, setupId, placement, pageType }) => ({ t: type, s: setupId, p: placement, g: pageType })),
    });
}

/**
 * Beacon bodies of at most 50 events each. An event is at most about 150 bytes (32-character
 * id, placement of at most 64 characters), so a body stays far below the 16 KB limit.
 */
export function beaconBodies(events) {
    const bodies = [];
    for (let index = 0; index < events.length; index += BEACON_MAX_EVENTS) {
        bodies.push(formatBeacon(events.slice(index, index + BEACON_MAX_EVENTS)));
    }

    return bodies;
}

/**
 * Recommendation tracking (FEAT-0004 R1–R3, R7, R21–R23): counts impressions, clicks and add
 * to cart of every recommendation on the page and sends them in the background to the
 * counting route. One instance per page, on the hidden mount `[data-mn-recommendation-tracking]`
 * that base.html.twig renders only when counting is on for the sales channel (R24).
 *
 * - Recommendations are found by their markup (recommendations.html.twig): roots
 *   `.mn-recommendations` with `data-mn-recommendation-setup` and `-placement` that hold at
 *   least one item `[data-mn-recommendation-product]`. Roots added later (widget responses,
 *   the off-canvas cart, other extensions' placements) are found by a MutationObserver,
 *   batched per animation frame.
 * - Impressions (R1): rules in impressions.js, measured with one IntersectionObserver.
 * - Clicks (R2): delegated `click` (also keyboard activation) and `auxclick` (middle button)
 *   on links inside an item; modal triggers (`data-ajax-modal`, `data-bs-toggle`) and in-page
 *   links don't count.
 * - Add to cart (R3): delegated `submit` of a form inside an item, once per submit.
 * - Clicks and add to cart are also remembered for order attribution in the origin cookie
 *   (origin-store.js, R4), before the event continues. The page start applies its visit and
 *   consent rules (also on a bfcache restore); the cookie consent "Statistics" keeps it for
 *   7 days, revoking it deletes it (R10).
 * - Sending (R22, R23): events are queued; clicks and add to cart are sent at once (the page
 *   may unload), impressions after 3 s of quiet or when the page is hidden. navigator.sendBeacon
 *   with a text/plain body, else fetch with keepalive. Nothing is awaited and no error is ever
 *   thrown or logged.
 * - Page type: the mount's `pageType` for the element placement `mn-recommendations`, '' for
 *   every other placement (their name says where they are).
 *
 * Options (data-mn-recommendation-tracking-options): { url, pageType }
 */
export default class MnRecommendationTracking extends PluginBaseClass {
    static COOKIE_CONFIGURATION_UPDATE = 'CookieConfiguration_Update';

    static options = {
        url: '',
        pageType: 'other',
    };

    init() {
        try {
            this._start();
        } catch {
            // counting is best effort and never breaks the page (R23)
        }
    }

    /** The interaction memory; a method so tests can replace it. */
    _createOriginStore() {
        return createBrowserOriginStore(window);
    }

    _start() {
        this._queue = [];
        this._flushTimer = null;
        this._pendingNodes = [];
        this._frameRequested = false;
        this._sweepRemoved = false;

        this._origins = this._createOriginStore();
        this._origins.startPage();

        this._impressions = createImpressionCounter({
            setTimer: (callback, ms) => window.setTimeout(callback, ms),
            clearTimer: (timer) => window.clearTimeout(timer),
            isDocumentVisible: () => document.visibilityState !== 'hidden',
            onImpression: (root) => this._onImpression(root),
        });

        if (typeof window.IntersectionObserver === 'function') {
            this._intersections = new window.IntersectionObserver((entries) => {
                for (const entry of entries) {
                    this._impressions.update(entry.target, visibleRatio(entry));
                }
            }, { threshold: THRESHOLDS });
        }

        this._onInteractionEvent = this._onInteractionEvent.bind(this);
        document.addEventListener('click', this._onInteractionEvent, true);
        document.addEventListener('auxclick', this._onInteractionEvent, true);
        document.addEventListener('submit', this._onInteractionEvent, true);
        document.addEventListener('visibilitychange', () => {
            this._impressions.documentVisibilityChanged();
            if (document.visibilityState === 'hidden') {
                this._flush();
            }
        });
        window.addEventListener('pagehide', () => this._flush());
        window.addEventListener('pageshow', (event) => {
            if (event?.persisted) {
                // restored from the bfcache: a new page view
                this._origins.startPage();
                this._impressions.newPageView();
            }
        });
        document.$emitter?.subscribe(MnRecommendationTracking.COOKIE_CONFIGURATION_UPDATE, (event) => this._onCookieConfigurationUpdate(event));

        this._scan(document.body);
        if (typeof window.MutationObserver === 'function' && document.body) {
            new window.MutationObserver((records) => this._onMutations(records)).observe(document.body, { childList: true, subtree: true });
        }
    }

    /** Setup, placement and page type of a root or item, or null when its markup is incomplete. */
    _describe(el) {
        const setupId = el?.getAttribute?.('data-mn-recommendation-setup') ?? '';
        const placement = el?.getAttribute?.('data-mn-recommendation-placement') ?? '';
        if (!ID_PATTERN.test(setupId) || !PLACEMENT_PATTERN.test(placement)) {
            return null;
        }

        return {
            setupId: setupId.toLowerCase(),
            placement,
            pageType: placement === ELEMENT_PLACEMENT ? String(this.options.pageType ?? '') : '',
        };
    }

    /** Starts following every recommendation root in or around a node. */
    _scan(node) {
        if (!node || node.nodeType !== 1) {
            return;
        }
        const candidates = [...(node.querySelectorAll?.(ROOT_SELECTOR) ?? [])];
        const around = node.closest?.(ROOT_SELECTOR);
        if (around) {
            candidates.push(around);
        }

        for (const root of candidates) {
            if (this._impressions.has(root) || !root.querySelector(ITEM_SELECTOR)) {
                continue;
            }
            const info = this._describe(root);
            if (info === null) {
                continue;
            }
            this._impressions.add(root, impressionKey(info.setupId, info.placement, info.pageType));
            this._intersections?.observe(root);
        }
    }

    _onMutations(records) {
        for (const record of records) {
            for (const node of record.addedNodes ?? []) {
                if (node?.nodeType === 1) {
                    this._pendingNodes.push(node);
                }
            }
            if (record.removedNodes?.length) {
                this._sweepRemoved = true;
            }
        }
        if ((this._pendingNodes.length === 0 && !this._sweepRemoved) || this._frameRequested) {
            return;
        }
        this._frameRequested = true;
        const next = typeof window.requestAnimationFrame === 'function'
            ? (callback) => window.requestAnimationFrame(callback)
            : (callback) => window.setTimeout(callback, 0);
        next(() => {
            this._frameRequested = false;
            const nodes = this._pendingNodes.splice(0);
            const sweep = this._sweepRemoved;
            this._sweepRemoved = false;
            try {
                if (sweep) {
                    // removed roots (e.g. a re-rendered off-canvas cart) are released
                    for (const root of this._impressions.disconnected()) {
                        this._impressions.remove(root);
                        this._intersections?.unobserve(root);
                    }
                }
                nodes.forEach((node) => this._scan(node));
            } catch {
                // best effort (R23)
            }
        });
    }

    _onImpression(root) {
        const info = this._describe(root);
        if (info === null) {
            return;
        }
        this._queue.push({ type: 'i', ...info });
        if (this._queue.length >= BEACON_MAX_EVENTS) {
            this._flush();

            return;
        }
        window.clearTimeout(this._flushTimer);
        this._flushTimer = window.setTimeout(() => this._flush(), QUIET_MS);
    }

    _onInteractionEvent(event) {
        try {
            const target = event?.target;
            let type;
            let source;
            if (event.type === 'submit') {
                if (target?.tagName !== 'FORM') {
                    return;
                }
                type = 'a';
                source = target;
            } else {
                // primary button (also Enter on a focused link) and, through auxclick, the middle button
                if ((event.type === 'click' && (event.button ?? 0) !== 0) || (event.type === 'auxclick' && event.button !== 1)) {
                    return;
                }
                const link = target?.closest?.('a[href]');
                if (!link || link.hasAttribute('data-ajax-modal') || link.hasAttribute('data-bs-toggle') || (link.getAttribute('href') ?? '').startsWith('#')) {
                    return;
                }
                type = 'c';
                source = link;
            }

            // the link or form must lie inside an item
            const item = source.closest(ITEM_SELECTOR);
            const productId = item?.getAttribute('data-mn-recommendation-product') ?? '';
            const info = item ? this._describe(item) : null;
            if (info === null || !ID_PATTERN.test(productId)) {
                return;
            }

            // a cookie write only, before the event continues (attribution, R4)
            this._origins.record({ productId, ...info });
            this._queue.push({ type, ...info });
            // the page may unload right after a click or add to cart
            this._flush();
        } catch {
            // never breaks the click or the add to cart (R23)
        }
    }

    _onCookieConfigurationUpdate(event) {
        const updated = event?.detail ?? {};
        if (Object.prototype.hasOwnProperty.call(updated, CONSENT_COOKIE)) {
            this._origins.setConsent(Boolean(updated[CONSENT_COOKIE]));
        }
    }

    /** Sends every queued event (without waiting for anything). */
    _flush() {
        window.clearTimeout(this._flushTimer);
        this._flushTimer = null;
        if (!this.options.url) {
            // nowhere to send: drop instead of growing the queue
            this._queue.length = 0;

            return;
        }
        if (this._queue.length === 0) {
            return;
        }
        for (const body of beaconBodies(this._queue.splice(0))) {
            this._send(body);
        }
    }

    _send(body) {
        const { url } = this.options;
        try {
            const navigator = window.navigator;
            if (typeof navigator?.sendBeacon === 'function' && navigator.sendBeacon(url, new Blob([body], { type: 'text/plain' }))) {
                return;
            }
        } catch {
            // fall back to fetch
        }
        try {
            const request = window.fetch(url, {
                method: 'POST',
                body,
                keepalive: true,
                credentials: 'same-origin',
                headers: { 'Content-Type': 'text/plain' },
            });
            request?.catch?.(() => {});
        } catch {
            // lost counts never cause an error (R23)
        }
    }
}
