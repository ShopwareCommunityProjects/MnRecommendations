import template from './mn-recommendations-list.html.twig';
import './mn-recommendations-list.scss';
import { loadTypes } from '../../service/registry.api';
import { label } from '../../service/registry';

const { Mixin } = Shopware;
const { Criteria } = Shopware.Data;

/**
 * Overview with the tabs "Setups" (the setups list) and "Placements"
 * (component mn-recommendations-placements). The tab follows the route.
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

        tabItems() {
            return [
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

            criteria.setTerm(this.term);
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
            if (this.isPlacementsView) {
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
