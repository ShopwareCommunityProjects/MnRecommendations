/*
 * Origin cookie for order attribution (FEAT-0004 T4: R4, R8, R9, R10).
 * The format is checked against the fixture the PHP parser test reads too.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    createOriginStore,
    formatOriginCookie,
    parseOriginCookie,
    readCookie,
} from '../../src/Resources/app/storefront/src/mn-recommendation-tracking/origin-store.js';

const FIXTURE = JSON.parse(readFileSync(new URL('../fixtures/tracking/origin-cookie.json', import.meta.url), 'utf8'));

const NAME = 'mn-recommendation-origins';
const P = '0190a6f1e3b37c0a9d5a8e3c2b1b0001';
const P2 = '0190a6f1e3b37c0a9d5a8e3c2b1b0002';
const A = '0190a6f1e3b37c0a9d5a8e3c2b1a0001';
const B = '0190a6f1e3b37c0a9d5a8e3c2b1a0002';
const T0 = 1795500000 * 1000;
const MIN = 60 * 1000;
const DAY = 24 * 60 * MIN;

/** A fake cookie jar: keeps the raw values and every written Set-Cookie string. */
function jar(initial = {}) {
    const values = { ...initial };
    const writes = [];
    let time = T0;

    const store = createOriginStore({
        getCookie: (name) => values[name] ?? null,
        setCookie: (cookie) => {
            writes.push(cookie);
            const [pair] = cookie.split(';');
            const index = pair.indexOf('=');
            const name = pair.slice(0, index);
            if (/;\s*Max-Age=0(?:;|$)/.test(cookie)) {
                delete values[name];
            } else {
                values[name] = pair.slice(index + 1);
            }
        },
        now: () => time,
    });

    return {
        store,
        values,
        writes,
        lastWrite: () => writes[writes.length - 1],
        origins: () => parseOriginCookie(values[NAME] ?? null),
        advance: (ms) => {
            time += ms;
        },
        at: (ms) => {
            time = ms;
        },
    };
}

const click = (productId, setupId = A, placement = 'mn-recommendations', pageType = 'product') => ({ productId, setupId, placement, pageType });

test('fixture: every valid sample parses to its expected value', () => {
    for (const sample of FIXTURE.valid) {
        assert.deepEqual(parseOriginCookie(sample.cookie), sample.expected, sample.name);
    }
});

test('fixture: every invalid sample parses to its expected value', () => {
    for (const sample of FIXTURE.invalid) {
        assert.deepEqual(parseOriginCookie(sample.cookie), sample.expected, sample.name);
    }
});

test('fixture: the store writes exactly the valid samples (ids lowercase)', () => {
    for (const sample of FIXTURE.valid) {
        const canonical = sample.cookie.replace(/[0-9A-F]{32}/gi, (id) => id.toLowerCase());
        assert.equal(formatOriginCookie(sample.expected), canonical, sample.name);
    }
});

test('records written by the store produce the fixture sample', () => {
    const sample = FIXTURE.valid.find((s) => s.name === '10 entries, newest first');
    const env = jar();
    for (const entry of [...sample.expected.entries].reverse()) {
        env.at(entry.ts * 1000);
        env.store.record(entry);
    }

    assert.equal(env.values[NAME], sample.cookie);
});

test('a placement with an underscore and a dot is percent-encoded', () => {
    const env = jar();
    env.store.record(click(P, A, 'my_vendor.place', ''));

    assert.match(env.values[NAME], /\.my%5Fvendor%2Eplace\.-\./);
    assert.equal(env.origins().entries[0].placement, 'my_vendor.place');
});

test('R8: without consent the cookie is a session cookie and no web storage is used', () => {
    const touched = [];
    for (const name of ['localStorage', 'sessionStorage']) {
        Object.defineProperty(globalThis, name, {
            configurable: true,
            get() {
                touched.push(name);

                return undefined;
            },
        });
    }
    try {
        const env = jar();
        env.store.startPage();
        env.store.record(click(P));
        env.advance(MIN);
        env.store.startPage();

        assert.equal(env.writes.length, 2);
        for (const cookie of env.writes) {
            assert.doesNotMatch(cookie, /Max-Age|Expires/i);
            assert.match(cookie, /; path=\/; SameSite=Lax/);
        }
        assert.deepEqual(touched, []);
    } finally {
        delete globalThis.localStorage;
        delete globalThis.sessionStorage;
    }
});

test('startPage() alone never creates the cookie', () => {
    const env = jar();
    env.store.startPage();

    assert.deepEqual(env.writes, []);
});

test('Secure is added on https', () => {
    const writes = [];
    const store = createOriginStore({ getCookie: () => null, setCookie: (c) => writes.push(c), now: () => T0, secure: true });
    store.record(click(P));

    assert.match(writes[0], /; Secure$/);
});

test('R4 same visit: a page start within 30 min keeps the entries and refreshes lastSeen', () => {
    const env = jar();
    env.store.record(click(P));
    env.advance(29 * MIN);
    env.store.startPage();

    assert.equal(env.origins().entries.length, 1);
    assert.equal(env.origins().lastSeen, T0 / 1000 + 29 * 60);
});

test('R4 new visit: 31 min idle at startPage() drops the entries', () => {
    const env = jar();
    env.store.record(click(P));
    env.advance(31 * MIN);
    env.store.startPage();

    assert.equal(env.values[NAME], undefined);
    assert.match(env.lastWrite(), /Max-Age=0/);
});

test('R4b: with consent the cookie has Max-Age 7 days and survives a new visit', () => {
    const env = jar({ 'mn-recommendation-statistics': '1' });
    env.store.record(click(P));
    assert.match(env.lastWrite(), /; Max-Age=604800/);

    env.advance(6 * DAY);
    env.store.startPage();

    assert.equal(env.origins().entries.length, 1);
    assert.match(env.lastWrite(), /; Max-Age=604800/);
});

test('R4b: with consent entries older than 7 days are dropped, newer ones stay', () => {
    const env = jar({ 'mn-recommendation-statistics': '1' });
    env.store.record(click(P));
    env.advance(2 * DAY);
    env.store.record(click(P2));
    env.advance(5 * DAY + MIN);
    env.store.startPage();

    assert.deepEqual(env.origins().entries.map((e) => e.productId), [P2]);
});

test('R10: revoking consent deletes the cookie', () => {
    const env = jar({ 'mn-recommendation-statistics': '1' });
    env.store.record(click(P));
    delete env.values['mn-recommendation-statistics'];
    env.store.setConsent(false);

    assert.equal(env.values[NAME], undefined);
    assert.match(env.lastWrite(), /^mn-recommendation-origins=; path=\/; SameSite=Lax; Max-Age=0$/);
});

test('giving consent turns the session cookie into a 7-day cookie', () => {
    const env = jar();
    env.store.record(click(P));
    env.values['mn-recommendation-statistics'] = '1';
    env.store.setConsent(true);

    assert.match(env.lastWrite(), /; Max-Age=604800/);
    assert.equal(env.origins().entries.length, 1);
});

test('R9: a start without consent removes entries from before the visit', () => {
    // recorded with consent 3 days ago, consent gone since; the visit itself is recent
    const env = jar({ 'mn-recommendation-statistics': '1' });
    env.store.record(click(P));
    env.advance(3 * DAY);
    env.store.record(click(P2));
    delete env.values['mn-recommendation-statistics'];
    env.advance(MIN);
    env.store.startPage();

    assert.deepEqual(env.origins().entries.map((e) => e.productId), [P2]);
    assert.doesNotMatch(env.lastWrite(), /Max-Age/);
});

test('R9: a start without consent after the persistent cookie outlived the visit drops everything', () => {
    const env = jar({ 'mn-recommendation-statistics': '1' });
    env.store.record(click(P));
    delete env.values['mn-recommendation-statistics'];
    env.advance(2 * DAY);
    env.store.startPage();

    assert.equal(env.values[NAME], undefined);
});

test('at most 10 entries, the newest per product, newest first', () => {
    const env = jar();
    const ids = Array.from({ length: 12 }, (_, i) => `0190a6f1e3b37c0a9d5a8e3c2b1b${(i + 1).toString(16).padStart(4, '0')}`);
    for (const id of ids) {
        env.store.record(click(id));
        env.advance(1000);
    }
    env.store.record(click(ids[5], B, 'cart', ''));

    const entries = env.origins().entries;
    assert.equal(entries.length, 10);
    assert.deepEqual(entries[0], { productId: ids[5], setupId: B, placement: 'cart', pageType: '', ts: T0 / 1000 + 12 });
    assert.deepEqual(entries.map((e) => e.productId), [ids[5], ids[11], ids[10], ids[9], ids[8], ids[7], ids[6], ids[4], ids[3], ids[2]]);
});

test('uppercase ids are stored lowercase', () => {
    const env = jar();
    env.store.record(click(P.toUpperCase(), A.toUpperCase()));

    assert.deepEqual(env.origins().entries[0].productId, P);
    assert.deepEqual(env.origins().entries[0].setupId, A);
});

test('garbage input never throws', () => {
    for (const value of ['', '~~~', '1~~', '1~zz!~', '%E0%A4%A', '1~tozso0~a.b.c.d.e_', 'x'.repeat(5000), '1~tozso0~' + '_'.repeat(100)]) {
        assert.doesNotThrow(() => parseOriginCookie(value));
        const env = jar({ [NAME]: value });
        assert.doesNotThrow(() => env.store.startPage());
        assert.doesNotThrow(() => env.store.record(click(P)));
        assert.equal(env.origins().entries[0].productId, P);
    }
    for (const value of [null, undefined, 42, {}, []]) {
        assert.equal(parseOriginCookie(value), null);
    }

    const env = jar();
    for (const bad of [undefined, null, {}, click('nope'), click(P, 'nope'), click(P, A, 'bad~name'), click(P, A, 'x'.repeat(65)), click(P, A, 'cart', 'search')]) {
        assert.doesNotThrow(() => env.store.record(bad));
    }
    assert.deepEqual(env.writes, []);

    const throwing = createOriginStore({
        getCookie: () => {
            throw new Error('blocked');
        },
        setCookie: () => {
            throw new Error('blocked');
        },
        now: () => T0,
    });
    assert.doesNotThrow(() => {
        throwing.startPage();
        throwing.record(click(P));
        throwing.setConsent(false);
        throwing.setConsent(true);
        throwing.hasConsent();
    });
});

test('readCookie returns the raw value of one cookie', () => {
    const header = 'a=1; mn-recommendation-origins=1~tozso0~x%5Fy; mn-recommendation-statistics=1';

    assert.equal(readCookie(header, NAME), '1~tozso0~x%5Fy');
    assert.equal(readCookie(header, 'mn-recommendation-statistics'), '1');
    assert.equal(readCookie(header, 'missing'), null);
    assert.equal(readCookie(undefined, NAME), null);
});
