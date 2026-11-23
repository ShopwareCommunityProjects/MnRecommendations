import template from './mn-recommendations-detail-configuration.html.twig';
import './mn-recommendations-detail-configuration.scss';
import { label } from '../../service/registry';

/**
 * Tab "Configuration" of the setup detail page
 * (route mn.recommendations.{create,detail}.configuration): the type config component
 * and the exclusions.
 *
 * Public contract (docs/extending.md): the component "mn-recommendations-type-config-<type>"
 * is rendered when registered, with the props config, setup, disabled and errors; its
 * update:config event is passed on to the page, which stores the config. Types without
 * such a component get a short text instead. The page owns loading and saving.
 */
Shopware.Component.register('mn-recommendations-detail-configuration', {
    template,

    emits: ['change-type', 'update:config'],

    props: {
        setup: {
            type: Object,
            required: true,
        },

        types: {
            type: Array,
            required: false,
            default: () => [],
        },

        typesLoadFailed: {
            type: Boolean,
            required: false,
            default: false,
        },

        configErrors: {
            type: Array,
            required: false,
            default: () => [],
        },

        canEdit: {
            type: Boolean,
            required: false,
            default: false,
        },

        isLoading: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    computed: {
        currentType() {
            return this.types.find((type) => type.name === this.setup.type) ?? null;
        },

        configCardTitle() {
            if (!this.currentType) {
                return this.$t('mn-recommendations.detail.cardTitleConfig');
            }

            return label(this.$t.bind(this), this.$te.bind(this), this.currentType.labelSnippet, this.currentType.name);
        },

        configComponent() {
            const name = this.currentType?.configComponent;

            if (!name || !Shopware.Component.getComponentRegistry().has(name)) {
                return null;
            }

            return name;
        },

        isShopperSpecificHint() {
            return !!this.currentType?.isShopperSpecific || !!this.setup.excludeInCart;
        },
    },

    methods: {
        onUpdateConfig(config) {
            this.$emit('update:config', config);
        },
    },
});
