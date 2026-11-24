/**
 * Interaction memory for order attribution (FEAT-0004 R4, R8–R10): the first-party
 * cookie `mn-recommendation-origins`, written only in the browser and read by the
 * server once, when an order is placed (Tracking\OriginCookie, OrderAttribution).
 *
 * Pure module: every browser access goes through the injected functions, so the rules
 * are unit-tested with a fake clock and fake cookies (tests/js/origin-store.test.mjs).
 * It never uses localStorage or sessionStorage (R8) and never throws.
 *
 * Format v1 (internal; shared fixture tests/fixtures/tracking/origin-cookie.json):
 *   1~<lastSeen>~<entry>_<entry>...   entry = <productId>.<setupId>.<placement>.<pageType>.<ts>
 * - ids: 32 hex characters, written lowercase;
 * - lastSeen, ts: epoch seconds in base 36;
 * - placement: percent-encoded, every byte outside [A-Za-z0-9-] as %XX (uppercase hex),
 *   so the separators '~', '_' and '.' never appear raw; decoded [A-Za-z0-9_.-]{1,64};
 * - page type: product|category|home|landing|other, or '-' for none;
 * - at most 10 entries, the newest per product id, newest first.
 *
 * Rules (architecture.md section 2):
 * - without consent (`mn-recommendation-statistics` = `1` missing): a session cookie (no
 *   Expires/Max-Age). A page start more than 30 min after `lastSeen` starts a new visit and
 *   drops every entry; entries older than 24 h are dropped too, the same backstop the server
 *   applies, so entries from before the visit (recorded while consent was still given) never
 *   survive a start without consent (R9);
 * - with consent: the same cookie with Max-Age 7 days; entries older than 7 days are dropped;
 * - revoking consent deletes the cookie (R10);
 * - the cookie is created only by record() (a click or add to cart); startPage() only
 *   refreshes or removes an existing one.
 */

export const ORIGIN_COOKIE = 'mn-recommendation-origins';
export const CONSENT_COOKIE = 'mn-recommendation-statistics';
export const CONSENT_VALUE = '1';
export const VERSION = '1';
export const MAX_ENTRIES = 10;
export const VISIT_IDLE_SECONDS = 30 * 60;
export const VISIT_BACKSTOP_SECONDS = 24 * 60 * 60;
export const CONSENT_WINDOW_SECONDS = 7 * 24 * 60 * 60;
export const PAGE_TYPES = ['product', 'category', 'home', 'landing', 'other'];

const EMPTY_PAGE_TYPE = '-';
const ID_PATTERN = /^[0-9a-fA-F]{32}$/;
const BASE36_PATTERN = /^[0-9a-z]{1,10}$/;
const ENCODED_PLACEMENT_PATTERN = /^(?:[A-Za-z0-9-]|%[0-9A-Fa-f]{2})+$/;
const PLACEMENT_PATTERN = /^[A-Za-z0-9_.-]{1,64}$/;

function parseBase36(value) {
    return BASE36_PATTERN.test(value) ? parseInt(value, 36) : null;
}

/** Percent-encodes every character outside [A-Za-z0-9-] (the placement is ASCII by its pattern). */
export function encodePlacement(placement) {
    return placement.replace(/[^A-Za-z0-9-]/g, (char) => `%${char.charCodeAt(0).toString(16).toUpperCase().padStart(2, '0')}`);
}

/** The decoded placement, or null when the encoding or the decoded name is invalid. */
export function decodePlacement(encoded) {
    if (!ENCODED_PLACEMENT_PATTERN.test(encoded)) {
        return null;
    }
    const decoded = encoded.replace(/%([0-9A-Fa-f]{2})/g, (match, hex) => String.fromCharCode(parseInt(hex, 16)));

    return PLACEMENT_PATTERN.test(decoded) ? decoded : null;
}

function parseEntry(raw) {
    const parts = raw.split('.');
    if (parts.length !== 5) {
        return null;
    }
    const [productId, setupId, encodedPlacement, pageToken, rawTs] = parts;
    if (!ID_PATTERN.test(productId) || !ID_PATTERN.test(setupId)) {
        return null;
    }
    const placement = decodePlacement(encodedPlacement);
    const ts = parseBase36(rawTs);
    if (placement === null || ts === null) {
        return null;
    }
    if (pageToken !== EMPTY_PAGE_TYPE && !PAGE_TYPES.includes(pageToken)) {
        return null;
    }

    return {
        productId: productId.toLowerCase(),
        setupId: setupId.toLowerCase(),
        placement,
        pageType: pageToken === EMPTY_PAGE_TYPE ? '' : pageToken,
        ts,
    };
}

/**
 * Parses a raw cookie value: { lastSeen, entries } or null. Invalid entries are dropped one
 * by one; the first entry per product and the first 10 entries are kept. Never throws.
 */
export function parseOriginCookie(value) {
    if (typeof value !== 'string' || value === '') {
        return null;
    }
    const parts = value.split('~');
    if (parts.length !== 3 || parts[0] !== VERSION) {
        return null;
    }
    const lastSeen = parseBase36(parts[1]);
    if (lastSeen === null) {
        return null;
    }

    const entries = [];
    const seen = new Set();
    for (const raw of parts[2] === '' ? [] : parts[2].split('_')) {
        if (entries.length >= MAX_ENTRIES) {
            break;
        }
        const entry = parseEntry(raw);
        if (entry !== null && !seen.has(entry.productId)) {
            seen.add(entry.productId);
            entries.push(entry);
        }
    }

    return { lastSeen, entries };
}

/** Writes { lastSeen, entries } as a cookie value (the inverse of parseOriginCookie). */
export function formatOriginCookie({ lastSeen, entries }) {
    const written = entries.slice(0, MAX_ENTRIES).map((entry) => [
        entry.productId.toLowerCase(),
        entry.setupId.toLowerCase(),
        encodePlacement(entry.placement),
        entry.pageType === '' ? EMPTY_PAGE_TYPE : entry.pageType,
        entry.ts.toString(36),
    ].join('.'));

    return `${VERSION}~${lastSeen.toString(36)}~${written.join('_')}`;
}

/** The raw value of a cookie in a `document.cookie` string, or null. */
export function readCookie(cookieString, name) {
    if (typeof cookieString !== 'string') {
        return null;
    }
    for (const pair of cookieString.split(';')) {
        const index = pair.indexOf('=');
        if (index !== -1 && pair.slice(0, index).trim() === name) {
            return pair.slice(index + 1).trim();
        }
    }

    return null;
}

/**
 * @param {object} deps
 * @param {(name: string) => (string|null)} deps.getCookie raw cookie value or null
 * @param {(cookie: string) => void} deps.setCookie receives a full Set-Cookie string as written to document.cookie
 * @param {() => number} deps.now epoch milliseconds
 * @param {boolean} deps.secure add `Secure` (https)
 */
export function createOriginStore({ getCookie, setCookie, now, secure = false }) {
    const seconds = () => Math.floor(now() / 1000);

    function read(name) {
        try {
            const value = getCookie(name);

            return typeof value === 'string' ? value : null;
        } catch {
            return null;
        }
    }

    function write(value, maxAge) {
        let cookie = `${ORIGIN_COOKIE}=${value}; path=/; SameSite=Lax`;
        if (maxAge !== null) {
            cookie += `; Max-Age=${maxAge}`;
        }
        if (secure) {
            cookie += '; Secure';
        }
        try {
            setCookie(cookie);
        } catch {
            // best effort (R23)
        }
    }

    function remove() {
        write('', 0);
    }

    function hasConsent() {
        return read(CONSENT_COOKIE) === CONSENT_VALUE;
    }

    function store(state) {
        write(formatOriginCookie(state), hasConsent() ? CONSENT_WINDOW_SECONDS : null);
    }

    /** Applies the visit and consent rules and refreshes lastSeen; call once per page view. */
    function startPage() {
        try {
            const raw = read(ORIGIN_COOKIE);
            if (raw === null || raw === '') {
                return;
            }
            const state = parseOriginCookie(raw);
            if (state === null) {
                remove();

                return;
            }

            const time = seconds();
            let entries;
            if (hasConsent()) {
                entries = state.entries.filter((entry) => time - entry.ts <= CONSENT_WINDOW_SECONDS);
            } else if (time - state.lastSeen > VISIT_IDLE_SECONDS) {
                entries = [];
            } else {
                entries = state.entries.filter((entry) => time - entry.ts <= VISIT_BACKSTOP_SECONDS);
            }

            if (entries.length === 0) {
                remove();

                return;
            }
            store({ lastSeen: time, entries });
        } catch {
            // never breaks the page (R23)
        }
    }

    /** Remembers a click or add to cart; the newest interaction per product wins. */
    function record(interaction) {
        try {
            const { productId, setupId, placement, pageType } = interaction ?? {};
            if (!ID_PATTERN.test(productId ?? '') || !ID_PATTERN.test(setupId ?? '') || !PLACEMENT_PATTERN.test(placement ?? '')) {
                return;
            }
            const page = pageType ?? '';
            if (page !== '' && !PAGE_TYPES.includes(page)) {
                return;
            }

            const time = seconds();
            const id = productId.toLowerCase();
            const previous = parseOriginCookie(read(ORIGIN_COOKIE))?.entries ?? [];
            const entries = [
                { productId: id, setupId: setupId.toLowerCase(), placement, pageType: page, ts: time },
                ...previous.filter((entry) => entry.productId !== id),
            ].slice(0, MAX_ENTRIES);

            store({ lastSeen: time, entries });
        } catch {
            // never breaks the click (R23)
        }
    }

    /** Consent given: keep the memory for 7 days; revoked: delete it (R10). */
    function setConsent(granted) {
        try {
            if (!granted) {
                remove();

                return;
            }
            const state = parseOriginCookie(read(ORIGIN_COOKIE));
            if (state !== null && state.entries.length > 0) {
                write(formatOriginCookie(state), CONSENT_WINDOW_SECONDS);
            }
        } catch {
            // best effort
        }
    }

    return { startPage, record, setConsent, hasConsent };
}

/** The store on the real document (used by the tracker plugin). */
export function createBrowserOriginStore(win = window) {
    return createOriginStore({
        getCookie: (name) => readCookie(win.document.cookie, name),
        setCookie: (cookie) => {
            win.document.cookie = cookie;
        },
        now: () => Date.now(),
        secure: win.location?.protocol === 'https:',
    });
}
