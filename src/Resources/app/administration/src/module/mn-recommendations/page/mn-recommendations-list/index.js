import template from './mn-recommendations-list.html.twig';
import { loadTypes } from '../../service/registry.api';
import { label } from '../../service/registry';

const { Mixin } = Shopware;
const { Criteria } = Shopware.Data;

/**
 * Overview with the tabs "Setups" (the setups list), "Placements"
 * (component mn-recommendations-placements) and "Statistics" (component
 * mn-recommendations-statistics, only with mn_recommendation_statistics:read).
 * The tab follows the route.
 *
 * Layout follows core: smart bar as sw-promotion-v2-list (title with count, search, Add;
 * the placements Save on the placements tab), content as sw-flow-index (sw-card-view,
 * mt-tabs, then the listing in an mt-card or the placements component). No own SCSS.
 */
Shopware.Component.register('mn-recommendations-list', {
    template,

    inject: ['repositoryFactory', 'acl'],

    mixins: [
        Mixin.getByName('listing'),
        Mixin.getByName('notification'),
    ],

    props: {
        view: {
            type: String,
            required: false,
            default: 'setups',
        },

        // Route query setupId of the statistics tab.
        statisticsSetupId: {
            type: String,
            required: false,
            default: null,
        },
    },

    data() {
        return {
            setups: null,
            types: [],
            isLoading: true,
            sortBy: 'name',
            sortDirection: 'ASC',
            total: 0,
            isPlacementsLoading: false,
            isPlacementsSaveSuccessful: false,
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(),
        };
    },

    computed: {
        setupRepository() {
            return this.repositoryFactory.create('mn_recommendation_setup');
        },

        isPlacementsView() {
            return this.view === 'placements';
        },

        isStatisticsView() {
            return this.view === 'statistics';
        },

        isSetupsView() {
            return !this.isPlacementsView && !this.isStatisticsView;
        },

        tabItems() {
            const items = [
                {
                    label: this.$t('mn-recommendations.list.tabSetups'),
                    name: 'mn.recommendations.index',
                    onClick: () => {
                        void this.$router.push({ name: 'mn.recommendations.index' });
                    },
                },
                {
                    label: this.$t('mn-recommendations.list.tabPlacements'),
                    name: 'mn.recommendations.placements',
                    onClick: () => {
                        void this.$router.push({ name: 'mn.recommendations.placements' });
                    },
                },
            ];

            // The privilege doesn't change while the page is open, so the items stay stable (LRN-0020).
            if (this.acl.can('mn_recommendation_statistics:read')) {
                items.push({
                    label: this.$t('mn-recommendations.statistics.tab'),
                    name: 'mn.recommendations.statistics',
                    onClick: () => {
                        void this.$router.push({ name: 'mn.recommendations.statistics' });
                    },
                });
            }

            return items;
        },

        columns() {
            return [
                {
                    property: 'name',
                    dataIndex: 'name',
                    label: 'mn-recommendations.list.columnName',
                    routerLink: 'mn.recommendations.detail',
                    inlineEdit: 'string',
                    allowResize: true,
                    primary: true,
                },
                {
                    property: 'type',
                    dataIndex: 'type',
                    label: 'mn-recommendations.list.columnType',
                    allowResize: true,
                },
                {
                    property: 'maxProducts',
                    dataIndex: 'maxProducts',
                    label: 'mn-recommendations.list.columnMaxProducts',
                    align: 'right',
                    allowResize: true,
                },
                {
                    property: 'active',
                    dataIndex: 'active',
                    label: 'mn-recommendations.list.columnActive',
                    inlineEdit: 'boolean',
                    align: 'center',
                    allowResize: true,
                },
            ];
        },

        setupCriteria() {
            const criteria = new Criteria(this.page, this.limit);

            // The setup definition has no search ranking, so a DAL term only matches the
            // translated heading. The search bar searches names (and headings) instead.
            if (this.isValidTerm(this.term)) {
                const term = this.term.trim();

                criteria.addFilter(Criteria.multi('OR', [
                    Criteria.contains('name', term),
                    Criteria.contains('heading', term),
                ]));
            }
            criteria.addSorting(Criteria.sort(this.sortBy, this.sortDirection, this.naturalSorting));

            return criteria;
        },

        typesByName() {
            return Object.fromEntries(this.types.map((type) => [type.name, type]));
        },
    },

    watch: {
        // Both tabs use this page; switching back to the setups reloads the list.
        view(view) {
            if (view === 'setups') {
                void this.getList();
            }
        },
    },

    created() {
        loadTypes()
            .then((types) => {
                this.types = types;
            })
            .catch(() => {
                this.types = [];
            });
    },

    methods: {
        getList() {
            if (!this.isSetupsView) {
                this.isLoading = false;

                return Promise.resolve();
            }

            this.isLoading = true;

            return this.setupRepository
                .search(this.setupCriteria)
                .then((result) => {
                    this.setups = result;
                    this.total = result.total;
                })
                .catch(() => {
                    this.createNotificationError({
                        message: this.$t('global.notification.notificationLoadingDataErrorMessage'),
                    });
                })
                .finally(() => {
                    this.isLoading = false;
                });
        },

        typeLabel(typeName) {
            const type = this.typesByName[typeName];

            if (!type) {
                return this.$t('mn-recommendations.general.unknownType', { name: typeName });
            }

            return label(this.$t.bind(this), this.$te.bind(this), type.labelSnippet, type.name);
        },

        updateTotal({ total }) {
            this.total = total;
        },

        onAddSetup() {
            void this.$router.push({ name: 'mn.recommendations.create' });
        },

        onSavePlacements() {
            const placements = this.$refs.placements;

            if (!placements) {
                return Promise.resolve();
            }

            this.isPlacementsSaveSuccessful = false;

            return placements.save().then((saved) => {
                this.isPlacementsSaveSuccessful = saved;
            });
        },

        onPlacementsLoading(isLoading) {
            this.isPlacementsLoading = isLoading;
        },
    },
});
