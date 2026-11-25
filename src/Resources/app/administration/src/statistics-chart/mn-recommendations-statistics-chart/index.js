import template from './mn-recommendations-statistics-chart.html.twig';
import './mn-recommendations-statistics-chart.scss';
import { FIGURES, SPLITS, chartSeries, granularity, groupName, xAxisOptions } from '../statistics-chart';

// Distinct line colours: the total in the core chart colour, then one per group and "others".
const COLORS = [
    '#189eff', '#ff9800', '#37d046', '#de294c', '#9c27b0', '#00bcd4', '#795548',
    '#ffc107', '#3f51b5', '#8bc34a', '#e91e63', '#607d8b',
];

/**
 * Chart over time of one figure (FEAT-0004 R16), total and optionally split by
 * setup or placement (top 10 plus "others", ranked by the server). Card with the
 * figure and split selects in the header like core sw-chart-card, chart by core sw-chart.
 *
 * Props: series (the API's "series" object, or null while loading; per day, or per month for
 * periods longer than 92 days: labels by month), figure, split,
 * labels ({ <setup id or placement key>: label }), currency ({ isoCode, decimals } of the
 * default currency), isLoading. Emits update:figure and update:split; the parent
 * reloads the series, because the server ranks the groups by the figure.
 */
Shopware.Component.register('mn-recommendations-statistics-chart', {
    template,

    emits: ['update:figure', 'update:split'],

    props: {
        series: {
            type: Object,
            required: false,
            default: null,
        },

        figure: {
            type: String,
            required: false,
            default: 'impressions',
            validator: (value) => FIGURES.includes(value),
        },

        split: {
            type: String,
            required: false,
            default: 'none',
            validator: (value) => SPLITS.includes(value),
        },

        labels: {
            type: Object,
            required: false,
            default: () => ({}),
        },

        currency: {
            type: Object,
            required: false,
            default: null,
        },

        isLoading: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    computed: {
        figureOptions() {
            return FIGURES.map((figure) => ({
                id: figure,
                value: figure,
                label: this.$t(`mn-recommendations.statisticsChart.figures.${figure}`),
            }));
        },

        splitOptions() {
            return SPLITS.map((split) => ({
                id: split,
                value: split,
                label: this.$t(`mn-recommendations.statisticsChart.splits.${split}`),
            }));
        },

        chartSeries() {
            return chartSeries(this.series, this.figure, this.split, {
                total: this.$t('mn-recommendations.statisticsChart.total'),
                others: this.$t('mn-recommendations.statisticsChart.others'),
                group: (group) => groupName(group, this.labels, (name) => this.$t('mn-recommendations.statisticsChart.deletedName', { name })),
            }, this.locale);
        },

        locale() {
            return Shopware.Store.get('session').currentLocale || 'en-GB';
        },

        hasData() {
            return this.chartSeries.length > 0;
        },

        chartOptions() {
            const isRevenue = this.figure === 'revenue';
            const currency = this.currency;
            const format = (value) => {
                const number = Number.parseFloat(value) || 0;

                return isRevenue && currency
                    ? Shopware.Utils.format.currency(number, currency.isoCode, currency.decimals)
                    : String(Math.round(number));
            };

            // per day for periods up to 92 days, per month for longer ones (series.granularity)
            const axis = xAxisOptions(granularity(this.series));

            return {
                colors: COLORS,
                stroke: { colors: COLORS },
                legend: { show: this.split !== 'none', position: 'bottom' },
                xaxis: axis.xaxis,
                yaxis: {
                    min: 0,
                    forceNiceScale: true,
                    labels: { formatter: format },
                },
                tooltip: {
                    x: axis.tooltipX,
                    y: { formatter: format },
                },
            };
        },
    },

    methods: {
        onChangeFigure(figure) {
            this.$emit('update:figure', figure);
        },

        onChangeSplit(split) {
            this.$emit('update:split', split);
        },
    },
});
