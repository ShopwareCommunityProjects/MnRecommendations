import template from './sw-cms-el-mn-recommendations.html.twig';
import './sw-cms-el-mn-recommendations.scss';
import { normalize as normalizeBoxSettings } from '../../../../box-settings/box-settings';

const { Mixin, Filter } = Shopware;

/** Approximate compact box width for the canvas (the storefront uses T3's constants). */
const COMPACT_MIN_WIDTH = 150;
const COMPACT_GAP = 16;
const MAX_BOXES = 3;
const MAX_COMPACT_BOXES = 6;

/*
 * Canvas rendering in the layout editor: the setup's heading and demo product boxes
 * in the chosen box layout, like the core product slider. Real products only exist
 * in the storefront, because results depend on the current product and shopper.
 * With box settings (FEAT-0002) the demo boxes show only the selected parts, and compact
 * boxes are smaller, so more fit in a row; without them the canvas is unchanged.
 */
export default {
    template,

    inject: ['repositoryFactory'],

    mixins: [Mixin.getByName('cms-element')],

    data() {
        return {
            setup: null,
            boxLimit: 3,
        };
    },

    computed: {
        setupRepository() {
            return this.repositoryFactory.create('mn_recommendation_setup');
        },

        /** `null` (legacy boxes) or the normalized settings the storefront applies. */
        boxSettings() {
            return normalizeBoxSettings(this.element.config.boxSettings?.value ?? null);
        },

        isCompact() {
            return this.boxSettings?.size === 'compact';
        },

        demoImageUrl() {
            return Filter.getByName('asset')('administration/administration/static/img/cms/preview_glasses_large.webp');
        },

        displayModeClass() {
            const displayMode = this.element.config.displayMode?.value;

            return displayMode && displayMode !== 'standard' ? `is--${displayMode}` : null;
        },

        isAssignedSource() {
            return this.element.config.source.value === 'assigned';
        },

        title() {
            if (this.isAssignedSource) {
                return this.$t('mn-recommendations-cms.element.titleAssigned');
            }

            if (!this.setup) {
                return this.$t('mn-recommendations-cms.element.titleNoSetup');
            }

            return this.setup.translated?.heading || this.setup.heading || this.setup.name;
        },

        demoProductElement() {
            return {
                config: {
                    boxLayout: {
                        source: 'static',
                        value: this.element.config.boxLayout.value,
                    },
                    displayMode: {
                        source: 'static',
                        value: this.element.config.displayMode.value,
                    },
                },
                data: null,
            };
        },

        productHolderStyle() {
            if (this.isCompact) {
                return {
                    gridTemplateColumns: `repeat(auto-fit, minmax(${COMPACT_MIN_WIDTH}px, 1fr))`,
                    gap: `0 ${COMPACT_GAP}px`,
                };
            }

            const minWidth = this.element.config.elMinWidth.value;

            if (!minWidth || minWidth.indexOf('px') === -1) {
                return null;
            }

            return { gridTemplateColumns: `repeat(auto-fit, minmax(${minWidth}, 1fr))` };
        },

        currentDeviceView() {
            return this.cmsPageState.currentCmsDeviceView;
        },
    },

    watch: {
        'element.config.setupId.value': {
            handler(setupId) {
                this.loadSetup(setupId);
            },
        },

        'element.config.elMinWidth.value': {
            handler() {
                this.updateBoxLimit();
            },
        },

        currentDeviceView() {
            this.$nextTick(() => this.updateBoxLimit());
        },

        isCompact() {
            this.$nextTick(() => this.updateBoxLimit());
        },
    },

    created() {
        this.initElementConfig('mn-recommendations');
        this.initElementData('mn-recommendations');
        this.loadSetup(this.element.config.setupId.value);
    },

    mounted() {
        this.updateBoxLimit();

        if (this.$refs.productHolder && typeof ResizeObserver !== 'undefined') {
            this.resizeObserver = new ResizeObserver(() => this.updateBoxLimit());
            this.resizeObserver.observe(this.$refs.productHolder);
        }
    },

    beforeUnmount() {
        this.resizeObserver?.disconnect();
        this.resizeObserver = null;
    },

    methods: {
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

        hasPart(part) {
            return this.boxSettings?.parts.includes(part) ?? false;
        },

        // Same estimate as the core product slider: how many boxes fit next to each other.
        updateBoxLimit() {
            const width = this.$refs.productHolder?.offsetWidth;

            if (width === undefined) {
                return;
            }

            // Compact ignores elMinWidth (architecture.md §3); at least two fit even on mobile (R7).
            if (this.isCompact) {
                const fitting = Math.floor((width + COMPACT_GAP) / (COMPACT_MIN_WIDTH + COMPACT_GAP));

                this.boxLimit = Math.max(2, Math.min(MAX_COMPACT_BOXES, fitting));

                return;
            }

            if (this.currentDeviceView === 'mobile' || width < 500) {
                this.boxLimit = 1;

                return;
            }

            const minWidth = parseInt(String(this.element.config.elMinWidth.value ?? '').replace('px', ''), 10);

            if (!minWidth || minWidth <= 0) {
                this.boxLimit = MAX_BOXES;

                return;
            }

            const elWidth = minWidth >= 300 ? minWidth - 100 : minWidth;

            this.boxLimit = Math.max(1, Math.min(MAX_BOXES, Math.floor(width / (elWidth + 32))));
        },
    },
};
