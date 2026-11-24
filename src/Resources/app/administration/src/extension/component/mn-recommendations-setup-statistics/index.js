import template from './mn-recommendations-setup-statistics.html.twig';
import { loadSetupSummary } from '../../../module/mn-recommendations/service/statistics.api';
import { NO_VALUE, summary } from '../../../module/mn-recommendations/service/statistics';

/**
 * Card "Statistics (last 30 days)" on the General tab of a saved setup (FEAT-0004 R18):
 * impressions, clicks, click-through rate, orders and revenue over all sales channels,
 * with a link to the statistics tab filtered to the setup.
 *
 * Renders nothing and loads nothing without the privilege mn_recommendation_statistics:read (R20).
 */
Shopware.Component.register('mn-recommendations-setup-statistics', {
    template,

    inject: ['acl'],

    props: {
        setupId: {
            type: String,
            required: true,
        },
    },

    data() {
        return {
            figures: null,
            currency: null,
            isLoading: false,
            loadFailed: false,
        };
    },

    computed: {
        canView() {
            return this.acl.can('mn_recommendation_statistics:read');
        },

        locale() {
            return Shopware.Store.get('session').currentLocale || 'en-GB';
        },

        items() {
            if (!this.figures) {
                return [];
            }

            const number = new Intl.NumberFormat(this.locale);
            const percent = new Intl.NumberFormat(this.locale, { style: 'percent', minimumFractionDigits: 2, maximumFractionDigits: 2 });
            const currency = this.currency;

            return [
                { name: 'impressions', value: number.format(this.figures.impressions) },
                { name: 'clicks', value: number.format(this.figures.clicks) },
                { name: 'ctr', value: this.figures.ctr === null ? NO_VALUE : percent.format(this.figures.ctr) },
                { name: 'orders', value: number.format(this.figures.orders) },
                {
                    name: 'revenue',
                    value: currency
                        ? Shopware.Utils.format.currency(this.figures.revenue, currency.isoCode, currency.decimals)
                        : number.format(this.figures.revenue),
                },
            ];
        },

        statisticsRoute() {
            return { name: 'mn.recommendations.statistics', query: { setupId: this.setupId } };
        },
    },

    watch: {
        setupId: {
            handler() {
                void this.load();
            },
            immediate: true,
        },
    },

    methods: {
        load() {
            if (!this.canView || !this.setupId) {
                return Promise.resolve();
            }

            this.isLoading = true;

            return loadSetupSummary(this.setupId)
                .then((payload) => {
                    this.figures = summary(payload);
                    this.currency = payload.currency ?? null;
                    this.loadFailed = false;
                })
                .catch(() => {
                    this.loadFailed = true;
                })
                .finally(() => {
                    this.isLoading = false;
                });
        },
    },
});
