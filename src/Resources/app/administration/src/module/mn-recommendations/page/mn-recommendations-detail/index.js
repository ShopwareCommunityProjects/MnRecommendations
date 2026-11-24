import template from './mn-recommendations-detail.html.twig';
import { loadTypes } from '../../service/registry.api';
import { configErrorMessages } from '../../service/config-errors';

const { Mixin } = Shopware;
const { mapPropertyErrors } = Shopware.Component.getComponentHelper();

/**
 * The fields a new setup is compared on to decide whether leaving the create page
 * needs the discard prompt (a new entity always differs from its empty origin).
 * Every field the views mn-recommendations-detail-general and
 * mn-recommendations-detail-configuration edit must be listed here.
 */
const NEW_SETUP_FIELDS = ['name', 'type', 'heading', 'maxProducts', 'active', 'excludeOutOfStock', 'excludeInCart', 'config'];

const TAB_ROUTES = {
    general: 'mn-recommendations.detail.tabs.general',
    configuration: 'mn-recommendations.detail.tabs.configuration',
};

/**
 * Create and edit a recommendation setup (R12), structured like the core promotion
 * detail: smart bar (title, Cancel, Save), language switch, language info and the
 * tabs "General" (view mn-recommendations-detail-general) and "Configuration"
 * (view mn-recommendations-detail-configuration), also while creating, because a
 * type may need its config before the first save.
 *
 * This page owns loading, saving, the language switch, shortcuts and leaving with
 * unsaved changes (prompt, then the changes are discarded), also when another
 * setup is opened while this one has changes. Switching tabs never prompts.
 *
 * The router-view passes one shared set of props and listeners to both views:
 * props setup, types, typesLoadFailed, configErrors, canEdit, isLoading; events
 * change-type, update:config. Each view declares only what it uses and sets
 * inheritAttrs: false, so the rest doesn't fall through to its root element.
 */
Shopware.Component.register('mn-recommendations-detail', {
    template,

    inject: ['repositoryFactory', 'acl'],

    mixins: [
        Mixin.getByName('placeholder'),
        Mixin.getByName('notification'),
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
            initialNewSetup: null,
            types: [],
            typesLoadFailed: false,
            isLoading: false,
            isSaveSuccessful: false,
            configErrors: [],
            nextRoute: null,
            isDisplayingLeaveWarning: false,
            forceLeave: false,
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

        isCreateMode() {
            return !this.setupId;
        },

        canEdit() {
            if (this.setup?.isNew()) {
                return this.acl.can('mn_recommendation_setup.creator');
            }

            return this.acl.can('mn_recommendation_setup.editor');
        },

        hasGeneralError() {
            return !!(this.setupNameError || this.setupTypeError || this.setupMaxProductsError || this.setupHeadingError);
        },

        hasConfigurationError() {
            return this.configErrors.length > 0;
        },

        // Stable item names: the route names change from create.* to detail.* after the first save.
        activeTab() {
            return Object.keys(TAB_ROUTES).find((tab) => this.$route.name?.endsWith(`.${tab}`)) ?? 'general';
        },

        tabItems() {
            const base = this.isCreateMode ? 'mn.recommendations.create' : 'mn.recommendations.detail';
            const params = this.isCreateMode ? {} : { id: this.$route.params.id };
            const errors = {
                general: this.hasGeneralError,
                configuration: this.hasConfigurationError,
            };

            return Object.entries(TAB_ROUTES).map(([tab, labelKey]) => {
                const route = { name: `${base}.${tab}`, params };

                return {
                    label: this.$t(labelKey),
                    name: tab,
                    hasError: errors[tab],
                    onClick: () => {
                        void this.$router.push(route);
                    },
                };
            });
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
            this.resetApiErrors();
            this.createdComponent();
        },
    },

    created() {
        this.createdComponent();
    },

    // Leaving the page asks first when there are unsaved changes (as sw-settings-rule-detail).
    beforeRouteLeave(to, from, next) {
        this.guardUnsavedChanges(to, next);
    },

    // The router reuses this component for another setup (detail/:id) and for the tabs:
    // opening another setup asks like leaving; switching tabs keeps the changes.
    beforeRouteUpdate(to, from, next) {
        if (to.params.id === from.params.id) {
            next();

            return;
        }

        this.guardUnsavedChanges(to, next);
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
            this.initialNewSetup = this.newSetupSnapshot();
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

        guardUnsavedChanges(to, next) {
            if (this.forceLeave || !this.hasUnsavedChanges()) {
                this.forceLeave = false;
                this.discardChanges();
                next();

                return;
            }

            this.nextRoute = to;
            this.isDisplayingLeaveWarning = true;
            next(false);
        },

        // A new setup always differs from its empty origin; compare with the defaults instead.
        newSetupSnapshot() {
            return JSON.stringify(NEW_SETUP_FIELDS.map((field) => this.setup[field] ?? null));
        },

        hasUnsavedChanges() {
            if (!this.setup || !this.canEdit) {
                return false;
            }

            if (this.setup.isNew()) {
                return this.newSetupSnapshot() !== this.initialNewSetup;
            }

            return this.setupRepository.hasChanges(this.setup);
        },

        discardChanges() {
            if (typeof this.setup?.discardChanges === 'function') {
                this.setup.discardChanges();
            }

            this.resetApiErrors();
        },

        resetApiErrors() {
            Shopware.Store.get('error').resetApiErrors();
            this.configErrors = [];
        },

        onLeaveModalClose() {
            this.nextRoute = null;
            this.isDisplayingLeaveWarning = false;
        },

        onLeaveModalConfirm() {
            const destination = this.nextRoute;

            this.forceLeave = true;
            this.onLeaveModalClose();

            this.$nextTick(() => {
                void this.$router.push(destination);
            });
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

            return this.setupRepository
                .save(this.setup)
                .then(() => {
                    this.isSaveSuccessful = true;

                    if (isNew) {
                        this.forceLeave = true;
                        void this.$router.push({
                            name: 'mn.recommendations.detail.general',
                            params: { id: this.setup.id },
                        });

                        return;
                    }

                    void this.loadSetup();
                })
                .catch((exception) => {
                    this.configErrors = configErrorMessages(exception, this.$t.bind(this), this.$te.bind(this));

                    this.createNotificationError({
                        message: this.configErrors.length > 0
                            ? this.$t('mn-recommendations.detail.notificationConfigInvalid')
                            : this.$t('global.notification.notificationSaveErrorMessageRequiredFieldsInvalid'),
                    });
                })
                .finally(() => {
                    this.isLoading = false;
                });
        },

        onCancel() {
            void this.$router.push({ name: 'mn.recommendations.index' });
        },
    },
});
