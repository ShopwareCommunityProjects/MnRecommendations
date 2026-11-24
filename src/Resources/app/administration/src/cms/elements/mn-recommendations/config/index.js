import template from './sw-cms-el-config-mn-recommendations.html.twig';
import './sw-cms-el-config-mn-recommendations.scss';
import { loadTypes, requiresSourceProduct } from '../type-info';
import { normalize as normalizeBoxSettings } from '../../../../box-settings/box-settings';

const { Mixin } = Shopware;
const { Criteria } = Shopware.Data;

export default {
    template,

    inject: ['repositoryFactory'],

    mixins: [Mixin.getByName('cms-element')],

    data() {
        return {
            activeTab: 'content',
            setup: null,
            types: {},
        };
    },

    computed: {
        setupRepository() {
            return this.repositoryFactory.create('mn_recommendation_setup');
        },

        setupCriteria() {
            const criteria = new Criteria(1, 25);
            criteria.addSorting(Criteria.sort('name', 'ASC'));

            return criteria;
        },

        tabs() {
            return [
                {
                    label: this.$t('sw-cms.elements.general.config.tab.content'),
                    name: 'content',
                },
                {
                    label: this.$t('sw-cms.elements.general.config.tab.settings'),
                    name: 'settings',
                },
            ];
        },

        sourceOptions() {
            return [
                {
                    id: 1,
                    value: 'fixed',
                    label: this.$t('mn-recommendations-cms.config.sourceFixed'),
                },
                {
                    id: 2,
                    value: 'assigned',
                    label: this.$t('mn-recommendations-cms.config.sourceAssigned'),
                },
            ];
        },

        presentationOptions() {
            return [
                {
                    id: 1,
                    value: 'stacked',
                    label: this.$t('mn-recommendations-cms.config.presentationStacked'),
                },
                {
                    id: 2,
                    value: 'tabs',
                    label: this.$t('mn-recommendations-cms.config.presentationTabs'),
                },
            ];
        },

        displayModeOptions() {
            return [
                {
                    id: 1,
                    value: 'standard',
                    label: this.$t('sw-cms.elements.general.config.label.displayModeStandard'),
                },
                {
                    id: 2,
                    value: 'cover',
                    label: this.$t('sw-cms.elements.general.config.label.displayModeCover'),
                },
                {
                    id: 3,
                    value: 'contain',
                    label: this.$t('sw-cms.elements.general.config.label.displayModeContain'),
                },
            ];
        },

        boxLayoutOptions() {
            return [
                {
                    id: 1,
                    value: 'standard',
                    label: this.$t('sw-cms.elements.productBox.config.label.layoutTypeStandard'),
                },
                {
                    id: 2,
                    value: 'image',
                    label: this.$t('sw-cms.elements.productBox.config.label.layoutTypeImage'),
                },
                {
                    id: 3,
                    value: 'minimal',
                    label: this.$t('sw-cms.elements.productBox.config.label.layoutTypeMinimal'),
                },
            ];
        },

        /**
         * Box settings the storefront applies (FEAT-0002). While they are set they supersede
         * boxLayout, so that select is hidden (resolved Open question 7). A stored value the
         * storefront can't read renders the legacy box, so boxLayout stays visible then.
         */
        hasBoxSettings() {
            return normalizeBoxSettings(this.element.config.boxSettings?.value ?? null) !== null;
        },

        isCompact() {
            return normalizeBoxSettings(this.element.config.boxSettings?.value ?? null)?.size === 'compact';
        },

        // Compact boxes have their own width (architecture.md §3), so the minimum width only applies to normal boxes.
        minWidthHelpText() {
            return this.isCompact
                ? this.$t('mn-recommendations-cms.config.helpTextMinWidthCompact')
                : this.$t('sw-cms.elements.productSlider.config.helpText.minWidth');
        },

        isFixedSource() {
            return this.element.config.source.value !== 'assigned';
        },

        isProductPage() {
            return this.cmsPageState?.currentPage?.type === 'product_detail';
        },

        // Resolved Q2: types that need a current product render nothing on listing and landing pages.
        showSourceProductWarning() {
            if (this.isProductPage) {
                return false;
            }

            if (!this.isFixedSource) {
                return true;
            }

            return !!this.setup && requiresSourceProduct(this.types, this.setup.type);
        },

        sourceProductWarning() {
            if (!this.isFixedSource) {
                return this.$t('mn-recommendations-cms.config.warningAssignedWithoutProduct');
            }

            return this.$t('mn-recommendations-cms.config.warningTypeNeedsProduct', {
                type: this.typeLabel(this.setup?.type),
            });
        },
    },

    watch: {
        'element.config.setupId.value': {
            handler(setupId) {
                this.loadSetup(setupId);
            },
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            this.initElementConfig('mn-recommendations');
            this.loadSetup(this.element.config.setupId.value);

            loadTypes().then((types) => {
                this.types = types;
            });
        },

        async loadSetup(setupId) {
            if (!setupId) {
                this.setup = null;

                return;
            }

            try {
                this.setup = await this.setupRepository.get(setupId, Shopware.Context.api);
            } catch {
                this.setup = null;
            }
        },

        typeLabel(typeName) {
            if (!typeName) {
                return '';
            }

            const snippet = this.types?.[typeName]?.label;

            return snippet && this.$te(snippet) ? this.$t(snippet) : typeName;
        },

        onSetupChange(setupId) {
            this.element.config.setupId.value = setupId ?? null;
        },

        // The editor emits only on changes, so an element saved before FEAT-0002 keeps `null`.
        onBoxSettingsChange(boxSettings) {
            this.element.config.boxSettings.value = boxSettings ?? null;
        },
    },
};
