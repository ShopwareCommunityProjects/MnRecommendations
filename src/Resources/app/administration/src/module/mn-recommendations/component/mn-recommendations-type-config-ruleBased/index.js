import template from './mn-recommendations-type-config-ruleBased.html.twig';
import './mn-recommendations-type-config-ruleBased.scss';
import {
    createDefaultConfig,
    fromState,
    isSupported,
    MAX_PERCENT_BELOW,
    PRICE_MODES,
    toState,
} from '../../service/rule-based-config';

/**
 * Config form of the ruleBased type (R9): same category, same manufacturer,
 * shared property (property group), price range (percent below and above, cheaper only,
 * more expensive only), same tag. All chosen rules must match.
 * Edits config v1 (see service/rule-based-config.js); a config of another
 * version is shown read only and kept unchanged (R24).
 */
Shopware.Component.register('mn-recommendations-type-config-ruleBased', {
    template,

    emits: ['update:config'],

    props: {
        config: {
            type: Object,
            required: false,
            default: null,
        },

        setup: {
            type: Object,
            required: false,
            default: null,
        },

        disabled: {
            type: Boolean,
            required: false,
            default: false,
        },

        errors: {
            type: Array,
            required: false,
            default: () => [],
        },
    },

    data() {
        return {
            state: toState(this.config),
            maxPercentBelow: MAX_PERCENT_BELOW,
        };
    },

    computed: {
        isSupported() {
            return isSupported(this.config);
        },

        isDisabled() {
            return this.disabled || !this.isSupported;
        },

        priceModeOptions() {
            return PRICE_MODES.map((mode) => ({
                id: mode,
                value: mode,
                label: this.$t(`mn-recommendations.types.ruleBased.config.priceMode.${mode}`),
            }));
        },

        hasNoRule() {
            return !this.state.sameCategory
                && !this.state.sameManufacturer
                && !this.state.sharedProperty
                && !this.state.priceRange
                && !this.state.sameTag
                && this.state.unknownRules.length === 0;
        },
    },

    watch: {
        config(config) {
            // Only take over outside changes (e.g. reload), not the echo of our own update.
            if (JSON.stringify(config) !== JSON.stringify(this.currentConfig())) {
                this.state = toState(config);
            }
        },
    },

    created() {
        // A new setup gets a valid empty v1 config right away.
        if (this.config === null && !this.disabled) {
            this.$emit('update:config', createDefaultConfig());
        }
    },

    methods: {
        currentConfig() {
            return fromState(this.state, this.config);
        },

        update(field, value) {
            if (this.isDisabled) {
                return;
            }

            this.state = { ...this.state, [field]: value };
            this.$emit('update:config', this.currentConfig());
        },
    },
});
