/**
 * A minimal Shopware storefront for the JS unit tests (`node --test tests/js/*.test.mjs`).
 * Shared by all storefront tests; extend it only in a backwards-compatible way.
 *
 * Usage: import this module first, then load the storefront code with a
 * dynamic import, so the module aliases below are active:
 *
 *   import { installStorefront, fakeElement } from './shopware-stub.mjs';
 *
 *   const env = installStorefront({ cookies: { 'mn-recently-viewed': '1' }, responses: { 'GET /widgets/x': { status: 204 } } });
 *   const { default: MyPlugin } = await import('../../src/Resources/app/storefront/src/my/my.plugin.js');
 *
 * What it provides:
 * - window.PluginBaseClass and window.PluginManager (records registrations and initializePlugins() calls);
 * - the storefront modules plugins import: `src/plugin-system/plugin.class`,
 *   `src/helper/storage/cookie-storage.helper` (CookieStorageHelper on the cookie jar)
 *   and `src/service/http-client.service` (HttpClient, deprecated in 6.7: prefer fetch);
 * - fetch(), answering from `responses` and recording every request;
 * - document.cookie (a cookie jar), document.$emitter (subscribe/unsubscribe/publish,
 *   e.g. 'CookieConfiguration_Update'), document.body and querySelector(All) on fake elements,
 *   document.visibilityState, and add/removeEventListener + dispatchEvent on document and window
 *   (events are plain objects: dispatchEvent({ type: 'click', target, button: 0 }));
 * - installObservers(): fake IntersectionObserver and MutationObserver; installBeacon(): a fake
 *   navigator.sendBeacon;
 * - fakeElement(): a small element with attributes, dataset, children, innerHTML/outerHTML
 *   records, insertAdjacentHTML, remove(), replaceWith() and event listeners.
 *
 * Extensionless relative imports (`./x/x.plugin`) resolve to `.js`, and the plugin's
 * storefront and administration sources load as ES modules on every Node version.
 */
import { register } from 'node:module';

const STATE = Symbol.for('mn.recommendations.storefront-stub');

const aliases = {
    'src/plugin-system/plugin.class': 'PluginBaseClass',
    'src/helper/storage/cookie-storage.helper': 'CookieStorageHelper',
    'src/service/http-client.service': 'HttpClient',
};

const hooks = `
const aliases = ${JSON.stringify(aliases)};
export async function resolve(specifier, context, next) {
    const bare = specifier.replace(/\\.js$/, '');
    if (Object.hasOwn(aliases, bare)) {
        const source = 'export default globalThis[Symbol.for(${JSON.stringify(STATE.description)})].classes.' + aliases[bare] + ';';
        return { url: 'data:text/javascript,' + encodeURIComponent(source), shortCircuit: true };
    }
    try {
        return await next(specifier, context);
    } catch (error) {
        if (specifier.startsWith('.') && !/\\.[cm]?js$/.test(specifier)) {
            return next(specifier + '.js', context);
        }
        throw error;
    }
}
export async function load(url, context, next) {
    if (url.startsWith('file:') && url.includes('/src/Resources/app/') && url.endsWith('.js')) {
        return next(url, { ...context, format: 'module' });
    }
    return next(url, context);
}
`;

if (!globalThis[STATE]) {
    register('data:text/javascript,' + encodeURIComponent(hooks));
    globalThis[STATE] = { classes: {}, env: null };
}

const stub = globalThis[STATE];

function env() {
    if (!stub.env) {
        throw new Error('Call installStorefront() before using the storefront stub.');
    }

    return stub.env;
}

function kebab(name) {
    return String(name).replace(/([a-z0-9])([A-Z])/g, '$1-$2').toLowerCase();
}

/** addEventListener/removeEventListener/dispatchEvent on a plain object (document, window). */
function listenable(target) {
    const listeners = new Map();
    target.addEventListener = (type, callback) => {
        if (!listeners.has(type)) {
            listeners.set(type, []);
        }
        listeners.get(type).push(callback);
    };
    target.removeEventListener = (type, callback) => {
        listeners.set(type, (listeners.get(type) ?? []).filter((listener) => listener !== callback));
    };
    target.dispatchEvent = (event) => {
        for (const callback of [...(listeners.get(event.type) ?? [])]) {
            callback(event);
        }

        return true;
    };

    return target;
}

class Emitter {
    constructor() {
        this.listeners = new Map();
    }

    subscribe(event, callback) {
        const name = String(event).split('.')[0];
        if (!this.listeners.has(name)) {
            this.listeners.set(name, []);
        }
        this.listeners.get(name).push(callback);

        return true;
    }

    unsubscribe(event) {
        this.listeners.delete(String(event).split('.')[0]);

        return true;
    }

    publish(event, detail = {}) {
        for (const callback of this.listeners.get(event) ?? []) {
            callback({ type: event, detail });
        }
    }
}

class PluginBaseClass {
    constructor(el, options = {}, pluginName = false) {
        this.el = el;
        this.$emitter = new Emitter();
        this._pluginName = pluginName || this.constructor.name;
        let attributeOptions = {};
        const raw = el?.getAttribute?.(`data-${kebab(this._pluginName)}-options`);
        if (raw) {
            attributeOptions = JSON.parse(raw);
        }
        this.options = { ...(this.constructor.options ?? {}), ...options, ...attributeOptions };
        this._initialized = false;
        env().pluginManager.instances.push({ name: this._pluginName, instance: this });
        this.init();
        this._initialized = true;
    }

    init() {}

    update() {}

    destroy() {}
}

const PluginManager = {
    register(name, pluginClass, selector = document.body, options = {}) {
        env().pluginManager.registered.push({ name, pluginClass, selector, options });

        return true;
    },
    initializePlugins() {
        env().pluginManager.initializeCalls += 1;

        return Promise.resolve();
    },
    initializePlugin(name, selector, options) {
        env().pluginManager.initializeCalls += 1;
        env().pluginManager.initializedPlugins.push({ name, selector, options });

        return Promise.resolve();
    },
    getPluginInstances(name) {
        return env().pluginManager.instances.filter((entry) => entry.name === name).map((entry) => entry.instance);
    },
    getPluginInstancesFromElement(el) {
        return new Map(env().pluginManager.instances.filter((entry) => entry.instance.el === el).map((entry) => [entry.name, entry.instance]));
    },
    getPlugin(name) {
        return env().pluginManager.registered.find((entry) => entry.name === name) ?? null;
    },
};

class CookieStorageHelper {
    static isSupported() {
        return true;
    }

    static setItem(key, value, expirationDays) {
        if (typeof key === 'undefined' || key === null) {
            throw new Error('You must specify a key to set a cookie');
        }
        if (expirationDays !== undefined && expirationDays <= 0) {
            env().cookies.delete(key);

            return;
        }
        env().cookies.set(key, String(value));
    }

    static getItem(key) {
        if (!key || !env().cookies.has(key)) {
            return false;
        }

        return env().cookies.get(key);
    }

    static removeItem(key) {
        env().cookies.delete(key);
    }
}

function respond(method, url, body) {
    const path = String(url).replace(/^https?:\/\/[^/]+/, '');
    const { responses, requests } = env();
    requests.push({ method, url: path, body });
    const pathOnly = path.split('?')[0];
    const spec = [`${method} ${path}`, `${method} ${pathOnly}`, path, pathOnly]
        .map((key) => responses[key])
        .find((candidate) => candidate !== undefined);
    if (spec === undefined) {
        throw new Error(`no response for ${method} ${path}`);
    }
    const resolved = typeof spec === 'function' ? spec({ method, url: path, body }) : spec;
    const normalized = typeof resolved === 'string' ? { status: 200, body: resolved } : resolved;

    return { status: normalized.status ?? 200, body: normalized.body ?? '', headers: normalized.headers ?? {} };
}

class HttpClient {
    get(url, callback) {
        return this._send('GET', url, null, callback);
    }

    post(url, data, callback) {
        return this._send('POST', url, data, callback);
    }

    delete(url, data, callback) {
        return this._send('DELETE', url, data, callback);
    }

    patch(url, data, callback) {
        return this._send('PATCH', url, data, callback);
    }

    abort() {}

    _send(method, url, data, callback) {
        const response = respond(method, url, data);
        const request = { status: response.status, responseText: response.body };
        callback?.(response.body, request);

        return request;
    }
}

async function fetchStub(url, init = {}) {
    const method = (init.method ?? 'GET').toUpperCase();
    const response = respond(method, url, init.body ?? null);
    const headers = Object.fromEntries(Object.entries(response.headers).map(([key, value]) => [key.toLowerCase(), value]));

    return {
        status: response.status,
        ok: response.status >= 200 && response.status < 300,
        headers: { get: (name) => headers[name.toLowerCase()] ?? null },
        text: async () => response.body,
        json: async () => JSON.parse(response.body),
    };
}

/**
 * Simple selectors only: an optional tag, classes and attribute conditions, e.g. `a[href]`,
 * `.mn-recommendations`, `[data-x]` or `[data-x="y"]` (no lists, no combinators).
 */
function matches(element, selector) {
    const match = /^([a-zA-Z][\w-]*)?((?:\.[\w-]+)*)((?:\[[\w-]+(?:="[^"]*")?\])*)$/.exec(selector.trim());
    if (!match || selector.trim() === '') {
        throw new Error(`fakeElement supports only simple selectors like a[href], .x, [data-x] or [data-x="y"], not ${selector}`);
    }
    const [, tag, classes, attributeConditions] = match;
    if (tag && element.tagName !== tag.toUpperCase()) {
        return false;
    }
    const own = String(element.getAttribute('class') ?? '').split(/\s+/);
    if (classes && !classes.split('.').filter(Boolean).every((name) => own.includes(name))) {
        return false;
    }
    for (const [, name, value] of attributeConditions.matchAll(/\[([\w-]+)(?:="([^"]*)")?\]/g)) {
        if (!element.hasAttribute(name) || (value !== undefined && element.getAttribute(name) !== value)) {
            return false;
        }
    }

    return true;
}

/**
 * A small stand-in for an HTML element: attributes, classList, closest()/matches() and
 * querySelector(All) with simple selectors, isConnected (attached to the current document.body).
 *
 * @param {{ tag?: string, attributes?: Record<string, string>, children?: object[] }} options
 */
export function fakeElement({ tag = 'div', attributes = {}, children = [] } = {}) {
    const attrs = new Map(Object.entries(attributes));
    const listeners = new Map();
    const element = {
        nodeType: 1,
        tagName: tag.toUpperCase(),
        parentNode: null,
        children: [],
        removed: false,
        innerHTML: '',
        outerHTML: null,
        replacedWith: null,
        inserted: [],
        getAttribute: (name) => (attrs.has(name) ? attrs.get(name) : null),
        setAttribute: (name, value) => attrs.set(name, String(value)),
        hasAttribute: (name) => attrs.has(name),
        removeAttribute: (name) => attrs.delete(name),
        get parentElement() {
            return element.parentNode;
        },
        get isConnected() {
            let node = element;
            while (node.parentNode) {
                node = node.parentNode;
            }

            return node === globalThis.document?.body;
        },
        get classList() {
            const names = () => String(attrs.get('class') ?? '').split(/\s+/).filter(Boolean);

            return {
                contains: (name) => names().includes(name),
                add: (...added) => attrs.set('class', [...new Set([...names(), ...added])].join(' ')),
                remove: (...removed) => attrs.set('class', names().filter((name) => !removed.includes(name)).join(' ')),
            };
        },
        matches: (selector) => matches(element, selector),
        closest(selector) {
            for (let node = element; node; node = node.parentNode) {
                if (node.nodeType === 1 && matches(node, selector)) {
                    return node;
                }
            }

            return null;
        },
        get dataset() {
            const data = {};
            for (const [name, value] of attrs) {
                if (name.startsWith('data-')) {
                    data[name.slice(5).replace(/-([a-z])/g, (_, letter) => letter.toUpperCase())] = value;
                }
            }

            return data;
        },
        appendChild(child) {
            child.parentNode = element;
            element.children.push(child);

            return child;
        },
        remove() {
            element.removed = true;
            if (element.parentNode) {
                element.parentNode.children = element.parentNode.children.filter((child) => child !== element);
                element.parentNode = null;
            }
        },
        replaceWith(...nodes) {
            element.replacedWith = nodes;
            element.remove();
        },
        insertAdjacentHTML(position, html) {
            element.inserted.push({ position, html });
        },
        addEventListener(type, callback) {
            if (!listeners.has(type)) {
                listeners.set(type, []);
            }
            listeners.get(type).push(callback);
        },
        removeEventListener(type, callback) {
            listeners.set(type, (listeners.get(type) ?? []).filter((listener) => listener !== callback));
        },
        dispatchEvent(event) {
            for (const callback of listeners.get(event.type) ?? []) {
                callback(event);
            }

            return true;
        },
        querySelectorAll(selector) {
            const found = [];
            const walk = (node) => {
                for (const child of node.children) {
                    if (matches(child, selector)) {
                        found.push(child);
                    }
                    walk(child);
                }
            };
            walk(element);

            return found;
        },
        querySelector(selector) {
            return element.querySelectorAll(selector)[0] ?? null;
        },
    };
    children.forEach((child) => element.appendChild(child));

    return element;
}

/**
 * Sets up a fresh storefront: cookies, fetch responses, DOM body and plugin registry.
 * Call it at the start of every test.
 *
 * @param {{ cookies?: Record<string, string>, responses?: Record<string, object|string|Function>, body?: object, location?: string }} options
 *   responses: keyed by 'METHOD /path?query', 'METHOD /path', '/path?query' or '/path';
 *   a value is { status, body, headers }, a body string (200) or a function of the request.
 */
export function installStorefront({ cookies = {}, responses = {}, body = fakeElement({ tag: 'body' }), location = 'https://shop.test/' } = {}) {
    stub.env = {
        cookies: new Map(Object.entries(cookies)),
        responses,
        requests: [],
        pluginManager: { registered: [], instances: [], initializeCalls: 0, initializedPlugins: [] },
    };
    const current = stub.env;
    const url = new URL(location);

    const document = {
        body,
        visibilityState: 'visible',
        $emitter: new Emitter(),
        get cookie() {
            return [...current.cookies].map(([key, value]) => `${key}=${value}`).join('; ');
        },
        set cookie(value) {
            const [pair, ...attributes] = String(value).split(';');
            const index = pair.indexOf('=');
            const key = pair.slice(0, index).trim();
            const expired = attributes.some((attribute) => {
                const [name, attributeValue = ''] = attribute.split('=');
                const lower = name.trim().toLowerCase();

                return (lower === 'max-age' && Number(attributeValue) <= 0)
                    || (lower === 'expires' && new Date(attributeValue).getTime() <= Date.now());
            });
            if (expired) {
                current.cookies.delete(key);
            } else {
                current.cookies.set(key, pair.slice(index + 1));
            }
        },
        querySelectorAll: (selector) => body.querySelectorAll(selector),
        querySelector: (selector) => body.querySelector(selector),
    };

    listenable(document);
    globalThis.document = document;
    listenable(globalThis);
    globalThis.location = { href: url.href, origin: url.origin, protocol: url.protocol, pathname: url.pathname };
    globalThis.fetch = fetchStub;
    globalThis.window = globalThis;
    globalThis.PluginBaseClass = PluginBaseClass;
    globalThis.PluginManager = PluginManager;

    return {
        /** every fetch/HttpClient request: { method, url, body } */
        requests: current.requests,
        /** the cookie jar (Map) */
        cookies: current.cookies,
        /** { registered, instances, initializeCalls, initializedPlugins } */
        pluginManager: current.pluginManager,
        document,
        /** publish a storefront event on document.$emitter, e.g. 'CookieConfiguration_Update' */
        publish: (event, detail) => document.$emitter.publish(event, detail),
    };
}

stub.classes.PluginBaseClass = PluginBaseClass;
stub.classes.CookieStorageHelper = CookieStorageHelper;
stub.classes.HttpClient = HttpClient;

// Plugins read these globals when their module is evaluated.
globalThis.window = globalThis;
globalThis.PluginBaseClass = PluginBaseClass;
globalThis.PluginManager = PluginManager;

/**
 * Fake IntersectionObserver and MutationObserver on window. Call after installStorefront().
 *
 * @returns {{ intersect: Function, mutate: Function, observing: Function }}
 *   intersect(target, ratio, entry?): reports a visible ratio of target to every observer of it;
 *   mutate(...addedNodes): reports added nodes to every mutation observer;
 *   remove(...removedNodes): reports removed nodes to every mutation observer;
 *   observing(target): whether an IntersectionObserver observes target.
 */
export function installObservers() {
    const intersectionObservers = [];
    const mutationObservers = [];

    globalThis.IntersectionObserver = class {
        constructor(callback, options = {}) {
            this.callback = callback;
            this.options = options;
            this.targets = new Set();
            intersectionObservers.push(this);
        }

        observe(target) {
            this.targets.add(target);
        }

        unobserve(target) {
            this.targets.delete(target);
        }

        disconnect() {
            this.targets.clear();
        }
    };
    globalThis.MutationObserver = class {
        constructor(callback) {
            this.callback = callback;
            this.observed = null;
            mutationObservers.push(this);
        }

        observe(target, options) {
            this.observed = { target, options };
        }

        disconnect() {
            this.observed = null;
        }
    };

    return {
        intersect(target, ratio, entry = {}) {
            for (const observer of intersectionObservers.filter((candidate) => candidate.targets.has(target))) {
                observer.callback([{ target, isIntersecting: ratio > 0, intersectionRatio: ratio, ...entry }], observer);
            }
        },
        mutate(...addedNodes) {
            for (const observer of mutationObservers.filter((candidate) => candidate.observed !== null)) {
                observer.callback([{ type: 'childList', addedNodes, removedNodes: [] }], observer);
            }
        },
        remove(...removedNodes) {
            for (const observer of mutationObservers.filter((candidate) => candidate.observed !== null)) {
                observer.callback([{ type: 'childList', addedNodes: [], removedNodes }], observer);
            }
        },
        observing: (target) => intersectionObservers.some((observer) => observer.targets.has(target)),
    };
}

/**
 * A fake navigator.sendBeacon recording { url, data, accepted } (data is what the code passed,
 * e.g. a Blob; accepted is the return value).
 *
 * @param {boolean|Function} result the return value, or a function of (url, data)
 */
export function installBeacon(result = true) {
    const sent = [];
    Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        value: {
            sendBeacon(url, data) {
                const accepted = typeof result === 'function' ? result(url, data) : result;
                sent.push({ url, data, accepted });

                return accepted;
            },
        },
    });

    return sent;
}
