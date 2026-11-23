import template from './mn-recommendations-type-config-exampleNewArrivals.html.twig';

const DEFAULT_DAYS = 30;
const MAX_DAYS = 365;

/**
 * Config form of the type exampleNewArrivals. The setup detail page renders the
 * component named mn-recommendations-type-config-<type name> when it is registered,
 * passes the props below and stores what it emits with update:config.
 * Config version 1: {"v": 1, "days": 30}.
 */
Shopware.Component.register('mn-recommendations-type-config-exampleNewArrivals', {
    template,

    emits: ['update:config'],

    props: {
        // the stored config (an object, or null for a new setup)
        config: {
            type: Object,
            required: false,
            default: null,
        },

        // the setup entity, read only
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

        // messages of the server's config errors (already translated)
        errors: {
            type: Array,
            required: false,
            default: () => [],
        },
    },

    data() {
        return {
            maxDays: MAX_DAYS,
        };
    },

    computed: {
        days() {
            return Number.isInteger(this.config?.days) ? this.config.days : DEFAULT_DAYS;
        },
    },

    methods: {
        onChangeDays(value) {
            this.$emit('update:config', { v: 1, days: value });
        },
    },
});
