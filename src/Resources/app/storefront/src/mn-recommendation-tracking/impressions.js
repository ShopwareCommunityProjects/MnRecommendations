/**
 * Impression rules of recommendation tracking (FEAT-0004 R1), free of browser globals so
 * they are unit-tested with fake observer entries and a fake clock (tests/js/tracking.test.mjs).
 *
 * - A recommendation root is "visible" while at least half of it is in the viewport, or,
 *   for roots taller than twice the viewport, while it covers at least half of the viewport
 *   (half of a tall stacked slider may never fit on a phone screen).
 * - It counts one impression after 1000 ms of uninterrupted visibility. Dropping below half,
 *   a hidden document (tab in the background) or removing the root interrupts the timer.
 * - Each key `setup|placement|pageType` counts at most once per page view, so the same setup
 *   twice in one placement, or a re-rendered off-canvas cart, counts once. A bfcache restore
 *   starts a new page view (newPageView()).
 * - Hidden tab panes (display: none) never intersect until shown, so they count nothing.
 */

export const DWELL_MS = 1000;
export const MIN_VISIBLE_RATIO = 0.5;
export const TALL_ROOT_FACTOR = 2;

/**
 * IntersectionObserver thresholds in steps of 0.01 of the root: a tall root is measured against
 * the viewport, so it must get callbacks at small fractions of itself (a root ten times the
 * viewport covers half of the viewport at 0.05 of itself).
 */
export const THRESHOLDS = Array.from({ length: 101 }, (_, index) => index / 100);

/** The key an impression is counted for, once per page view. */
export function impressionKey(setupId, placement, pageType) {
    return `${setupId}|${placement}|${pageType}`;
}

/**
 * The visible share of a root from an IntersectionObserver entry: of the root itself, or of
 * the viewport for roots taller than twice the viewport.
 */
export function visibleRatio(entry) {
    if (!entry || entry.isIntersecting === false) {
        return 0;
    }
    const rootHeight = entry.rootBounds?.height ?? 0;
    const height = entry.boundingClientRect?.height ?? 0;
    if (rootHeight > 0 && height > TALL_ROOT_FACTOR * rootHeight) {
        return Math.min(1, (entry.intersectionRect?.height ?? 0) / rootHeight);
    }

    return entry.intersectionRatio ?? 0;
}

/**
 * @param {object} deps
 * @param {(callback: Function, ms: number) => any} deps.setTimer
 * @param {(timer: any) => void} deps.clearTimer
 * @param {() => boolean} deps.isDocumentVisible
 * @param {(root: object, key: string) => void} deps.onImpression
 */
export function createImpressionCounter({ setTimer, clearTimer, isDocumentVisible, onImpression }) {
    /** root → { key, visible, timer } */
    const roots = new Map();
    /** keys counted in this page view */
    const counted = new Set();

    function cancel(state) {
        if (state.timer !== null) {
            clearTimer(state.timer);
            state.timer = null;
        }
    }

    function start(root, state) {
        if (!state.visible || state.timer !== null || counted.has(state.key) || !isDocumentVisible()) {
            return;
        }
        state.timer = setTimer(() => {
            state.timer = null;
            if (!state.visible || counted.has(state.key) || !isDocumentVisible() || root.isConnected === false) {
                return;
            }
            counted.add(state.key);
            onImpression(root, state.key);
        }, DWELL_MS);
    }

    function startAll() {
        for (const [root, state] of roots) {
            if (root.isConnected === false) {
                cancel(state);
                roots.delete(root);
            } else {
                start(root, state);
            }
        }
    }

    return {
        /** Starts following a root (no-op when it is already followed). */
        add(root, key) {
            if (!roots.has(root)) {
                roots.set(root, { key, visible: false, timer: null });
            }
        },

        has(root) {
            return roots.has(root);
        },

        /** Stops following a root (removed from the page): cancels its timer and forgets it. */
        remove(root) {
            const state = roots.get(root);
            if (state) {
                cancel(state);
                roots.delete(root);
            }
        },

        /** The followed roots that are no longer in the document. */
        disconnected() {
            return [...roots.keys()].filter((root) => root.isConnected === false);
        },

        /** A new visible ratio of a root (from visibleRatio()). */
        update(root, ratio) {
            const state = roots.get(root);
            if (!state) {
                return;
            }
            state.visible = ratio >= MIN_VISIBLE_RATIO;
            if (state.visible) {
                start(root, state);
            } else {
                cancel(state);
            }
        },

        /** The document became hidden (interrupts every timer) or visible again (restarts them). */
        documentVisibilityChanged() {
            if (isDocumentVisible()) {
                startAll();
            } else {
                roots.forEach(cancel);
            }
        },

        /** A bfcache restore: a new page view, every key may count again. */
        newPageView() {
            counted.clear();
            roots.forEach(cancel);
            startAll();
        },
    };
}
