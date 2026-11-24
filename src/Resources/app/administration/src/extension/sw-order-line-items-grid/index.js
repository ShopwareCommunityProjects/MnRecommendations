import template from './sw-order-line-items-grid.html.twig';
import { loadOrderOrigins } from '../../module/mn-recommendations/service/statistics.api';
import { originText } from '../../module/mn-recommendations/service/statistics';

/**
 * Order detail line items (FEAT-0004 R19): an attributed line shows
 * "From recommendation: <setup> · <placement>" below its label. The origins are
 * loaded once per order, and only with mn_recommendation_statistics:read and
 * order:read (R20); without them no request is sent and nothing is shown.
 */
Shopware.Component.override('sw-order-line-items-grid', {
    template,

    // Core injects acl as well; declared here so the override doesn't depend on it.
    inject: ['acl'],

    data() {
        return {
            mnOrigins: {},
            mnOriginsOrderId: null,
        };
    },

    computed: {
        mnCanViewOrigins() {
            return this.acl.can('mn_recommendation_statistics:read') && this.acl.can('order:read');
        },
    },

    watch: {
        'order.id': {
            handler(orderId) {
                this.mnLoadOrigins(orderId);
            },
            immediate: true,
        },
    },

    methods: {
        mnLoadOrigins(orderId) {
            if (!this.mnCanViewOrigins || !orderId || orderId === this.mnOriginsOrderId) {
                return;
            }

            this.mnOriginsOrderId = orderId;
            this.mnOrigins = {};

            loadOrderOrigins(orderId)
                .then((origins) => {
                    if (this.mnOriginsOrderId === orderId) {
                        this.mnOrigins = origins && typeof origins === 'object' ? origins : {};
                    }
                })
                .catch(() => {
                    // The origin is additional information; the order stays usable without it.
                    this.mnOriginsOrderId = null;
                });
        },

        mnOriginText(item) {
            const origin = this.mnOrigins[item.id];

            return origin ? originText(this.$t.bind(this), this.$te.bind(this), origin) : null;
        },
    },
});
