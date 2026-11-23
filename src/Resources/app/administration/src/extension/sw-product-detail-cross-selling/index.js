import template from './sw-product-detail-cross-selling.html.twig';
import './sw-product-detail-cross-selling.scss';
import EffectiveAssignmentApi from './effective-assignment.api';

/**
 * Recommendations card on the product's cross-selling tab: the product's own
 * setup assignments (saved with the product) and the line
 * "Applies: own setting / from parent product / from category {name} / none"
 * for a chosen sales channel (R15).
 */
Shopware.Component.override('sw-product-detail-cross-selling', {
    template,

    inject: ['loginService'],

    data() {
        return {
            mnEffective: null,
            mnEffectiveLoading: false,
            mnEffectiveFailed: false,
            mnSalesChannelId: null,
            mnDirty: false,
            mnRequestId: 0,
        };
    },

    computed: {
        mnEffectiveApi() {
            return new EffectiveAssignmentApi(Shopware.Application.getContainer('init').httpClient, this.loginService);
        },

        mnAssignments() {
            return this.product?.extensions?.mnRecommendationAssignments ?? null;
        },

        mnCardDescription() {
            return this.isChild
                ? this.$t('mn-recommendations-assignment.product.descriptionVariant')
                : this.$t('mn-recommendations-assignment.product.description');
        },

        // Changes when the product is (re)loaded, e.g. after saving.
        mnProductKey() {
            if (this.isLoading || !this.product?.id || this.product.isNew?.()) {
                return null;
            }

            return `${this.product.id}|${this.product.updatedAt ?? ''}`;
        },

        mnSalesChannelOptions() {
            const options = [];
            (this.product?.visibilities ?? []).forEach((visibility) => {
                if (options.some((option) => option.value === visibility.salesChannelId)) {
                    return;
                }
                options.push({
                    value: visibility.salesChannelId,
                    label: visibility.salesChannel?.translated?.name ?? visibility.salesChannel?.name ?? visibility.salesChannelId,
                });
            });

            return options;
        },

        mnAppliesText() {
            const effective = this.mnEffective;
            if (!effective) {
                return '';
            }

            switch (effective.source) {
                case 'own':
                    return this.$t('mn-recommendations-assignment.product.sourceOwn');
                case 'parent':
                    return this.$t('mn-recommendations-assignment.product.sourceParent');
                case 'category':
                    return this.$t('mn-recommendations-assignment.product.sourceCategory', {
                        name: effective.category?.name ?? '',
                    });
                default:
                    return this.$t('mn-recommendations-assignment.product.sourceNone');
            }
        },

        mnEffectiveSetupIds() {
            return this.mnEffective?.setupIds ?? [];
        },
    },

    watch: {
        mnProductKey: {
            immediate: true,
            handler(key) {
                this.mnDirty = false;
                if (key) {
                    void this.mnLoadEffective();
                }
            },
        },
    },

    methods: {
        async mnLoadEffective() {
            const productId = this.product?.id;
            if (!productId) {
                return;
            }

            // Only the latest request may update the card: quick sales channel switches
            // can answer out of order.
            const token = ++this.mnRequestId;
            this.mnEffectiveLoading = true;
            this.mnEffectiveFailed = false;
            try {
                const effective = await this.mnEffectiveApi.get(productId, this.mnSalesChannelId);
                if (token !== this.mnRequestId || effective.productId !== productId.toLowerCase()) {
                    return;
                }
                this.mnEffective = effective;
                this.mnSalesChannelId = effective.salesChannelId ?? this.mnSalesChannelId;
            } catch {
                if (token === this.mnRequestId) {
                    this.mnEffective = null;
                    this.mnEffectiveFailed = true;
                }
            } finally {
                if (token === this.mnRequestId) {
                    this.mnEffectiveLoading = false;
                }
            }
        },

        mnOnSalesChannelChange(salesChannelId) {
            this.mnSalesChannelId = salesChannelId || null;
            void this.mnLoadEffective();
        },

        mnOnAssignmentChange() {
            this.mnDirty = true;
        },
    },
});
