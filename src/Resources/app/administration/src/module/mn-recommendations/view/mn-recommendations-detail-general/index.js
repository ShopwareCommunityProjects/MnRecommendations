import template from './mn-recommendations-detail-general.html.twig';
import { label } from '../../service/registry';

const { mapPropertyErrors } = Shopware.Component.getComponentHelper();

/**
 * Tab "General" of the setup detail page (route mn.recommendations.{create,detail}.general):
 * name, type (registered types, including those of other extensions, R22), heading
 * (translated per language, R26), maximum number of products, active, and a banner
 * for a stored type that isn't registered any more. Fields in sw-container as in
 * sw-promotion-v2-detail-base. The page owns loading and saving.
 *
 * A new field edited here must also be added to NEW_SETUP_FIELDS in
 * page/mn-recommendations-detail/index.js (discard prompt on the create page).
 */
Shopware.Component.register('mn-recommendations-detail-general', {
    template,

    mixins: [
        Shopware.Mixin.getByName('placeholder'),
    ],

    // The page passes one shared set of props and listeners to both tabs; only the used ones are declared.
    inheritAttrs: false,

    emits: ['change-type'],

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
        typesByName() {
            return Object.fromEntries(this.types.map((type) => [type.name, type]));
        },

        isUnknownType() {
            return !!this.setup.type && !this.typesLoadFailed && !this.typesByName[this.setup.type];
        },

        typeOptions() {
            const options = this.types.map((type) => ({
                id: type.name,
                value: type.name,
                label: label(this.$t.bind(this), this.$te.bind(this), type.labelSnippet, type.name),
            }));

            // Keep a stored type whose extension is gone, so the select shows it.
            if (this.setup.type && !this.typesByName[this.setup.type]) {
                options.push({
                    id: this.setup.type,
                    value: this.setup.type,
                    label: this.$t('mn-recommendations.general.unknownType', { name: this.setup.type }),
                });
            }

            return options.sort((a, b) => a.label.localeCompare(b.label));
        },

        ...mapPropertyErrors('setup', ['name', 'type', 'maxProducts', 'heading']),
    },

    methods: {
        onChangeType(typeName) {
            this.$emit('change-type', typeName);
        },
    },
});
