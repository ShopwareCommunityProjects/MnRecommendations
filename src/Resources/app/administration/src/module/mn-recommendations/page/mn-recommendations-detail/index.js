import template from './mn-recommendations-detail.html.twig';
import './mn-recommendations-detail.scss';
import { loadTypes } from '../../service/registry.api';
import { label } from '../../service/registry';
import { configErrorMessages } from '../../service/config-errors';

const { Mixin } = Shopware;
const { mapPropertyErrors } = Shopware.Component.getComponentHelper();

export const MAX_PRODUCTS_LIMIT = 48;

/**
 * Create and edit a recommendation setup (R12): name, type (registered types,
 * including those of other extensions, R22), type config, exclusions, maximum
 * number of products and the heading translated per language (R26).
 */
Shopware.Component.register('mn-recommendations-detail', {
    template,

    inject: ['repositoryFactory', 'acl'],

    mixins: [
        Mixin.getByName('placeholder'),
        Mixin.getByName('notification'),
        Mixin.getByName('discard-detail-page-changes')('setup'),
    ],

    shortcuts: {
        'SYSTEMKEY+S': 'onSave',
        ESCAPE: 'onCancel',
    },

    props: {
        setupId: {
            type: String,
            required: false,
            default: null,
        },
    },

    data() {
        return {
            setup: null,
            types: [],
            typesLoadFailed: false,
            isLoading: false,
            isSaveSuccessful: false,
            configErrors: [],
            maxProductsLimit: MAX_PRODUCTS_LIMIT,
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(this.identifier),
        };
    },

    computed: {
        identifier() {
            return this.placeholder(this.setup, 'name');
        },

        setupRepository() {
            return this.repositoryFactory.create('mn_recommendation_setup');
        },

        isSetupLoading() {
            return this.isLoading || this.setup === null;
        },

        canEdit() {
            if (this.setup?.isNew()) {
                return this.acl.can('mn_recommendation_setup.creator');
            }

            return this.acl.can('mn_recommendation_setup.editor');
        },

        typesByName() {
            return Object.fromEntries(this.types.map((type) => [type.name, type]));
        },

        currentType() {
            return this.setup ? (this.typesByName[this.setup.type] ?? null) : null;
        },

        isUnknownType() {
            return !!this.setup?.type && !this.typesLoadFailed && this.currentType === null;
        },

        typeOptions() {
            const options = this.types.map((type) => ({
                id: type.name,
                value: type.name,
                label: this.typeLabel(type),
            }));

            // Keep a stored type whose extension is gone, so the select shows it.
            if (this.setup?.type && !this.typesByName[this.setup.type]) {
                options.push({
                    id: this.setup.type,
                    value: this.setup.type,
                    label: this.$t('mn-recommendations.general.unknownType', { name: this.setup.type }),
                });
            }

            return options.sort((a, b) => a.label.localeCompare(b.label));
        },

        configComponent() {
            const name = this.currentType?.configComponent;

            if (!name || !Shopware.Component.getComponentRegistry().has(name)) {
                return null;
            }

            return name;
        },

        isShopperSpecificHint() {
            return !!this.currentType?.isShopperSpecific || !!this.setup?.excludeInCart;
        },

        tooltipSave() {
            if (this.canEdit) {
                return {
                    message: `${this.$device.getSystemKey()} + S`,
                    appearance: 'light',
                };
            }

            return {
                showDelay: 300,
                message: this.$t('sw-privileges.tooltip.warning'),
                disabled: this.canEdit,
                showOnDisabledElements: true,
            };
        },

        tooltipCancel() {
            return {
                message: 'ESC',
                appearance: 'light',
            };
        },

        ...mapPropertyErrors('setup', ['name', 'type', 'maxProducts', 'heading']),
    },

    watch: {
        setupId() {
            this.createdComponent();
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            this.loadTypes();

            if (this.setupId) {
                void this.loadSetup();

                return;
            }

            Shopware.Store.get('context').resetLanguageToDefault();
            this.setup = this.setupRepository.create();
            this.setup.active = true;
            this.setup.maxProducts = 8;
            this.setup.excludeOutOfStock = false;
            this.setup.excludeInCart = false;
            this.setup.config = null;
        },

        loadTypes() {
            loadTypes()
                .then((types) => {
                    this.types = types;
                    this.typesLoadFailed = false;
                })
                .catch(() => {
                    this.typesLoadFailed = true;
                    this.createNotificationError({
                        message: this.$t('mn-recommendations.detail.notificationTypesLoadError'),
                    });
                });
        },

        async loadSetup() {
            this.isLoading = true;

            try {
                this.setup = await this.setupRepository.get(this.setupId);
            } catch {
                this.createNotificationError({
                    message: this.$t('global.notification.notificationLoadingDataErrorMessage'),
                });
            } finally {
                this.isLoading = false;
            }
        },

        typeLabel(type) {
            return label(this.$t.bind(this), this.$te.bind(this), type.labelSnippet, type.name);
        },

        onChangeType(typeName) {
            if (this.setup.type === typeName) {
                return;
            }

            // A config belongs to its type; a new type starts without one.
            this.setup.type = typeName;
            this.setup.config = null;
            this.configErrors = [];
        },

        onUpdateConfig(config) {
            this.setup.config = config;
        },

        abortOnLanguageChange() {
            return this.setupRepository.hasChanges(this.setup);
        },

        saveOnLanguageChange() {
            return this.onSave();
        },

        onChangeLanguage() {
            void this.loadSetup();
        },

        onSave() {
            if (!this.canEdit) {
                return Promise.resolve();
            }

            this.isLoading = true;
            this.isSaveSuccessful = false;
            this.configErrors = [];

            const isNew = this.setup.isNew();
            const failedResponse = this.captureFailedResponse();

            return this.setupRepository
                .save(this.setup)
                .then(() => {
                    this.isSaveSuccessful = true;

                    if (isNew) {
                        void this.$router.push({
                            name: 'mn.recommendations.detail',
                            params: { id: this.setup.id },
                        });

                        return;
                    }

                    void this.loadSetup();
                })
                .catch((exception) => {
                    const response = exception?.response ? exception : failedResponse.error;
                    this.configErrors = configErrorMessages(response, this.$t.bind(this), this.$te.bind(this));

                    this.createNotificationError({
                        message: this.configErrors.length > 0
                            ? this.$t('mn-recommendations.detail.notificationConfigInvalid')
                            : this.$t('global.notification.notificationSaveErrorMessageRequiredFieldsInvalid'),
                    });
                })
                .finally(() => {
                    failedResponse.stop();
                    this.isLoading = false;
                });
        },

        /**
         * Keeps the failed write response of the next save. The core error resolver
         * throws a TypeError for a violation on a JSON field's root path ("/config"),
         * so the rejection of repository.save() doesn't carry the response then.
         */
        captureFailedResponse() {
            const httpClient = Shopware.Application.getContainer('init').httpClient;
            const capture = { error: null, stop: () => {} };

            const id = httpClient.interceptors.response.use(null, (error) => {
                const url = error?.config?.url ?? '';

                if (url.includes('mn-recommendation-setup') || url.includes('_action/sync')) {
                    capture.error = error;
                }

                return Promise.reject(error);
            });

            capture.stop = () => httpClient.interceptors.response.eject(id);

            return capture;
        },

        onCancel() {
            void this.$router.push({ name: 'mn.recommendations.index' });
        },
    },
});
