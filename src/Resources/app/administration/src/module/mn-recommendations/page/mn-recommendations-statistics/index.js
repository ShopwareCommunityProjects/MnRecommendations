import template from './mn-recommendations-statistics.html.twig';
import './mn-recommendations-statistics.scss';
import { loadStatistics } from '../../service/statistics.api';
import { loadPlacements } from '../../service/registry.api';
import {
    COLUMNS,
    csvFileName,
    defaultDirection,
    formatCell,
    placementRows,
    requestBody,
    setupRows,
    sortRows,
    toCsv,
    toDay,
    utcToday,
} from '../../service/statistics';

const PERIODS = ['last7', 'last30', 'last90', 'custom'];

/**
 * Tab "Statistics" of Marketing > Recommendations (route mn.recommendations.statistics,
 * privilege mn_recommendation_statistics:read; FEAT-0004 R14–R17). Rendered inside
 * mn-recommendations-list like the placements tab.
 *
 *   filters  sales channel (all or one), setup (all or one; the route query setupId,
 *            set by the setup's 30-day card), period (last 7, 30 or 90 days, or a
 *            custom range; the server clamps it to the 13 months it keeps)
 *   chart    mn-recommendations-statistics-chart (props series, figure, split, labels, currency)
 *   tables   per setup and per placement, R15 columns, sorted on the client, CSV export
 *            of the rows as shown with the filters (R17)
 *
 * Layout as core pages: filter card with sw-container fields, mt-card with #grid for
 * the sw-data-grid tables; large cards (as core's variant grid) so the eight columns fit; SCSS only spaces the
 * deleted badge.
 */
Shopware.Component.register('mn-recommendations-statistics', {
    template,

    inject: ['repositoryFactory'],

    mixins: [Shopware.Mixin.getByName('notification')],

    props: {
        // Route query setupId (lowercase), null for all setups.
        setupId: {
            type: String,
            required: false,
            default: null,
        },
    },

    data() {
        return {
            salesChannelId: null,
            preset: 'last30',
            customFrom: null,
            customTo: null,
            figure: 'impressions',
            split: 'none',
            statistics: null,
            isLoading: false,
            loadFailed: false,
            requestCount: 0,
            labelSnippets: {},
            sorting: {
                setups: { column: 'impressions', direction: 'DESC' },
                placements: { column: 'impressions', direction: 'DESC' },
            },
        };
    },

    computed: {
        body() {
            return requestBody({
                salesChannelId: this.salesChannelId,
                setupId: this.setupId,
                preset: this.preset,
                from: this.customFrom,
                to: this.customTo,
                figure: this.figure,
                split: this.split,
            }, utcToday());
        },

        locale() {
            return Shopware.Store.get('session').currentLocale || 'en-GB';
        },

        currency() {
            return this.statistics?.currency ?? null;
        },

        periodOptions() {
            return PERIODS.map((period) => ({
                id: period,
                value: period,
                label: this.$t(`mn-recommendations.statistics.periods.${period}`),
            }));
        },

        format() {
            const number = new Intl.NumberFormat(this.locale);
            const percent = new Intl.NumberFormat(this.locale, { style: 'percent', minimumFractionDigits: 2, maximumFractionDigits: 2 });
            const currency = this.currency;

            return {
                number: (value) => number.format(value),
                percent: (value) => percent.format(value),
                currency: (value) => (currency
                    ? Shopware.Utils.format.currency(value, currency.isoCode, currency.decimals)
                    : number.format(value)),
                deleted: (label) => this.$t('mn-recommendations.statistics.deletedName', { name: label }),
            };
        },

        setupRows() {
            const rows = setupRows(this.statistics?.setups, this.$t.bind(this));

            return sortRows(rows, this.sorting.setups.column, this.sorting.setups.direction);
        },

        placementRows() {
            const rows = placementRows(this.statistics?.placements, this.$t.bind(this), this.$te.bind(this), this.labelSnippets);

            return sortRows(rows, this.sorting.placements.column, this.sorting.placements.direction);
        },

        // Chart labels: setup id or placement key → label as in the tables.
        chartLabels() {
            return Object.fromEntries([...this.setupRows, ...this.placementRows].map((row) => [row.key, row.label]));
        },

        setupColumns() {
            return this.columns('columnSetup');
        },

        placementColumns() {
            return this.columns('columnPlacement');
        },

        period() {
            return this.statistics?.period ?? null;
        },

        periodText() {
            if (!this.period) {
                return '';
            }

            return this.$t('mn-recommendations.statistics.periodText', {
                from: this.formatDay(this.period.from),
                to: this.formatDay(this.period.to),
            });
        },

        // The custom range started before the 13 months the figures are kept.
        isPeriodClamped() {
            return !!this.period && !!this.body && this.body.from < this.period.from;
        },

        isCustomRangeInvalid() {
            return this.preset === 'custom' && !!toDay(this.customFrom) && !!toDay(this.customTo) && this.body === null;
        },
    },

    watch: {
        body: {
            handler(body, previous) {
                if (body && JSON.stringify(body) !== JSON.stringify(previous)) {
                    void this.load();
                }
            },
            immediate: true,
        },
    },

    created() {
        loadPlacements()
            .then((placements) => {
                this.labelSnippets = Object.fromEntries(placements.map((placement) => [placement.name, placement.labelSnippet]));
            })
            .catch(() => {
                // Labels fall back to the snippet convention or the technical name.
            });
    },

    methods: {
        columns(labelKey) {
            return COLUMNS.map((column) => ({
                property: column,
                dataIndex: column,
                label: column === 'label'
                    ? this.$t(`mn-recommendations.statistics.${labelKey}`)
                    : this.$t(`mn-recommendations.statistics.columns.${column}`, { currency: this.currency?.isoCode ?? '' }),
                primary: column === 'label',
                sortable: true,
                allowResize: true,
                align: column === 'label' ? 'left' : 'right',
            }));
        },

        load() {
            const body = this.body;
            this.requestCount += 1;
            const request = this.requestCount;
            this.isLoading = true;

            return loadStatistics(body)
                .then((statistics) => {
                    if (request === this.requestCount) {
                        this.statistics = statistics;
                        this.loadFailed = false;
                    }
                })
                .catch((error) => {
                    if (request !== this.requestCount) {
                        return;
                    }
                    this.loadFailed = true;
                    this.createNotificationError({
                        message: error?.response?.data?.errors?.[0]?.detail
                            ?? this.$t('mn-recommendations.statistics.notificationLoadError'),
                    });
                })
                .finally(() => {
                    if (request === this.requestCount) {
                        this.isLoading = false;
                    }
                });
        },

        formatDay(day) {
            return new Intl.DateTimeFormat(this.locale, { dateStyle: 'medium', timeZone: 'UTC' }).format(new Date(`${day}T00:00:00Z`));
        },

        cell(row, column) {
            return formatCell(row, column, this.format);
        },

        onChangeSetup(setupId) {
            const query = { ...this.$route.query };
            delete query.setupId;
            if (setupId) {
                query.setupId = setupId;
            }

            void this.$router.replace({ name: 'mn.recommendations.statistics', query });
        },

        onChangePreset(preset) {
            if (preset === 'custom' && this.period && !this.customFrom && !this.customTo) {
                // Start the custom range with the period shown.
                this.customFrom = this.period.from;
                this.customTo = this.period.to;
            }
            this.preset = preset;
        },

        onSort(table, column) {
            const current = this.sorting[table];
            const direction = current.column === column.dataIndex
                ? (current.direction === 'ASC' ? 'DESC' : 'ASC')
                : defaultDirection(column.dataIndex);

            this.sorting[table] = { column: column.dataIndex, direction };
        },

        filterLines() {
            const all = this.$t('mn-recommendations.statistics.all');
            const salesChannel = this.salesChannelId ? (this.$refs.salesChannelSelect?.singleSelection?.translated?.name ?? this.salesChannelId) : all;
            const setup = this.setupId ? (this.$refs.setupSelect?.singleSelection?.name ?? this.setupId) : all;

            return [
                [this.$t('mn-recommendations.statistics.labelSalesChannel'), salesChannel],
                [this.$t('mn-recommendations.statistics.labelSetup'), setup],
                [this.$t('mn-recommendations.statistics.labelPeriod'), `${this.period.from} – ${this.period.to} (UTC)`],
            ];
        },

        onExport(table) {
            if (!this.period) {
                return;
            }

            const rows = table === 'setups' ? this.setupRows : this.placementRows;
            const columns = table === 'setups' ? this.setupColumns : this.placementColumns;
            const headers = Object.fromEntries(columns.map((column) => [column.property, column.label]));
            const csv = toCsv(rows, { headers, filters: this.filterLines(), format: this.format });

            const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
            const link = document.createElement('a');
            link.href = url;
            link.download = csvFileName(table, this.period);
            document.body.appendChild(link);
            link.click();
            link.remove();
            URL.revokeObjectURL(url);
        },
    },
});
