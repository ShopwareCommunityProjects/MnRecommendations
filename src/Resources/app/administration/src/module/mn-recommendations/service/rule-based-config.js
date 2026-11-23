/*
 * The ruleBased type config, version 1, as stored in mn_recommendation_setup.config:
 *
 * {
 *   "v": 1,
 *   "rules": [
 *     { "type": "sameCategory" },
 *     { "type": "sameManufacturer" },
 *     { "type": "sharedProperty", "propertyGroupId": "<property group id>" },
 *     { "type": "priceRange", "mode": "range", "percentBelow": 20, "percentAbove": 20 },
 *     { "type": "sameTag" }
 *   ]
 * }
 *
 * priceRange modes: "range" (percentBelow / percentAbove around the source
 * product's price, both >= 0, percentBelow <= 100), "cheaperOnly",
 * "moreExpensiveOnly" (no percentages). At least one rule; each rule type once
 * (sharedProperty once per property group). All rules must match. Validated by
 * the ruleBased type on write (error keys mn-recommendations.types.ruleBased.errors.*).
 * The form edits one sharedProperty rule; further ones are kept unchanged.
 * Pure helpers (no Shopware globals), so they can be tested in node.
 */

export const VERSION = 1;

export const RULE_TYPES = ['sameCategory', 'sameManufacturer', 'sharedProperty', 'priceRange', 'sameTag'];

export const PRICE_MODES = ['range', 'cheaperOnly', 'moreExpensiveOnly'];

export const DEFAULT_PERCENT = 20;

export const MAX_PERCENT_BELOW = 100;

export function createDefaultConfig() {
    return { v: VERSION, rules: [] };
}

/**
 * True if this admin can edit the config: missing (new setup) or version 1.
 * Other versions are kept untouched (R24: never reinterpret stored config).
 */
export function isSupported(config) {
    return config === null || config === undefined || (typeof config === 'object' && config.v === VERSION);
}

export function toState(config) {
    const state = {
        sameCategory: false,
        sameManufacturer: false,
        sharedProperty: false,
        propertyGroupId: null,
        priceRange: false,
        priceMode: 'range',
        percentBelow: DEFAULT_PERCENT,
        percentAbove: DEFAULT_PERCENT,
        sameTag: false,
        unknownRules: [],
    };

    const rules = config && Array.isArray(config.rules) ? config.rules : [];

    rules.forEach((rule) => {
        switch (rule?.type) {
            case 'sameCategory':
            case 'sameManufacturer':
            case 'sameTag':
                state[rule.type] = true;
                break;
            case 'sharedProperty':
                if (state.sharedProperty) {
                    state.unknownRules.push(rule);
                    break;
                }

                state.sharedProperty = true;
                state.propertyGroupId = rule.propertyGroupId ?? null;
                break;
            case 'priceRange':
                state.priceRange = true;
                state.priceMode = PRICE_MODES.includes(rule.mode) ? rule.mode : 'range';
                state.percentBelow = typeof rule.percentBelow === 'number' ? rule.percentBelow : DEFAULT_PERCENT;
                state.percentAbove = typeof rule.percentAbove === 'number' ? rule.percentAbove : DEFAULT_PERCENT;
                break;
            default:
                // Kept as is, so saving doesn't drop rules this admin doesn't know.
                state.unknownRules.push(rule);
        }
    });

    return state;
}

export function fromState(state, previousConfig = null) {
    const rules = [];

    if (state.sameCategory) {
        rules.push({ type: 'sameCategory' });
    }

    if (state.sameManufacturer) {
        rules.push({ type: 'sameManufacturer' });
    }

    if (state.sharedProperty) {
        rules.push({
            type: 'sharedProperty',
            propertyGroupId: typeof state.propertyGroupId === 'string' ? state.propertyGroupId.toLowerCase() : null,
        });
    }

    if (state.priceRange) {
        const rule = { type: 'priceRange', mode: state.priceMode };

        if (state.priceMode === 'range') {
            rule.percentBelow = state.percentBelow;
            rule.percentAbove = state.percentAbove;
        }

        rules.push(rule);
    }

    if (state.sameTag) {
        rules.push({ type: 'sameTag' });
    }

    rules.push(...state.unknownRules);

    const base = previousConfig && typeof previousConfig === 'object' && !Array.isArray(previousConfig) ? previousConfig : {};

    return { ...base, v: VERSION, rules };
}
