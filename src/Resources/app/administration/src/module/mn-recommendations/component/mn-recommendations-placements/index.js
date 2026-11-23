import template from './mn-recommendations-placements.html.twig';
import './mn-recommendations-placements.scss';
import { loadPlacements, loadTypes } from '../../service/registry.api';
import { label } from '../../service/registry';
import {
    buildMatrix,
    collectChanges,
    setupsForPlacement,
    validateMatrix,
} from '../../service/placement-matrix';

const { Mixin } = Shopware;
const { Criteria } = Shopware.Data;

const PLACEMENT_SETTING_ENTITY = 'mn_recommendation_placement_setting';

/**
 * Placements tab (R19, R23, R29): for every registered placement and every
 * sales channel the setup it shows and whether it is active. Saves one
 * mn_recommendation_placement_setting row per placement and sales channel
 * (created when the merchandiser first changes the cell; a missing row is off).
 * The setup select offers only setups of the placement's allowedTypes.
 * Placements without a sales channel switch get no active toggle; a chosen
 * setup is stored as active.
 *
 * The parent page calls save() (resolves true on success) and listens to "loading".
 */
Shopware.Component.register('mn-recommendations-placements', {
    template,

    inject: ['repositoryFactory', 'acl'],

    emits: ['loading'],

    mixins: [Mixin.getByName('notification')],

    data() {
        return {
            placements: [],
            types: [],
            salesChannels: [],
            setups: [],
            matrix: {},
            settingEntities: {},
            problems: [],
            isLoading: true,
            loadFailed: false,
        };
    },

    computed: {
        settingRepository() {
            return this.repositoryFactory.create(PLACEMENT_SETTING_ENTITY);
        },

        salesChannelRepository() {
            return this.repositoryFactory.create('sales_channel');
        },

        setupRepository() {
            return this.repositoryFactory.create('mn_recommendation_setup');
        },

        canEdit() {
            return this.acl.can('mn_recommendation_setup.editor');
        },

        typesByName() {
            return Object.fromEntries(this.types.map((type) => [type.name, type]));
        },

        setupTypes() {
            return Object.fromEntries(this.setups.map((setup) => [setup.id, setup.type]));
        },

        problemsByCell() {
            return Object.fromEntries(this.problems.map((problem) => [
                `${problem.placement}|${problem.salesChannelId}`,
                problem.reason,
            ]));
        },
    },

    watch: {
        isLoading(isLoading) {
            this.$emit('loading', isLoading);
        },
    },

    created() {
        void this.load();
    },

    methods: {
        async load() {
            this.isLoading = true;
            this.loadFailed = false;
            this.problems = [];

            try {
                const [placements, types, salesChannels, setups, settings] = await Promise.all([
                    loadPlacements(),
                    loadTypes().catch(() => []),
                    this.loadSalesChannels(),
                    this.loadSetups(),
                    this.loadSettings(),
                ]);

                this.placements = placements;
                this.types = types;
                this.salesChannels = salesChannels;
                this.setups = setups;
                this.settingEntities = Object.fromEntries(settings.map((setting) => [setting.id, setting]));
                this.matrix = buildMatrix(
                    placements,
                    salesChannels.map((salesChannel) => salesChannel.id),
                    settings,
                );
            } catch {
                this.loadFailed = true;
                this.createNotificationError({
                    message: this.$t('global.notification.notificationLoadingDataErrorMessage'),
                });
            } finally {
                this.isLoading = false;
            }
        },

        loadSalesChannels() {
            const criteria = new Criteria(1, 500);
            criteria.addSorting(Criteria.sort('name', 'ASC'));

            return this.salesChannelRepository.search(criteria).then((result) => [...result]);
        },

        loadSetups() {
            const criteria = new Criteria(1, 500);
            criteria.addSorting(Criteria.sort('name', 'ASC'));

            return this.setupRepository.search(criteria).then((result) => result.map((setup) => ({
                id: setup.id,
                name: setup.name,
                type: setup.type,
                active: setup.active,
            })));
        },

        // All rows, page by page (one per placement and sales channel).
        async loadSettings(page = 1, settings = []) {
            const criteria = new Criteria(page, 500);
            const result = await this.settingRepository.search(criteria);
            settings.push(...result);

            if (result.total > page * 500) {
                return this.loadSettings(page + 1, settings);
            }

            return settings;
        },

        placementLabel(placement) {
            return label(this.$t.bind(this), this.$te.bind(this), placement.labelSnippet, placement.name);
        },

        allowedTypesLabel(placement) {
            if (placement.allowedTypes === null) {
                return '';
            }

            const names = placement.allowedTypes.map((typeName) => {
                const type = this.typesByName[typeName];

                return type ? label(this.$t.bind(this), this.$te.bind(this), type.labelSnippet, typeName) : typeName;
            });

            return this.$t('mn-recommendations.placementsTab.textAllowedTypes', { types: names.join(', ') });
        },

        setupOptions(placement, salesChannelId) {
            const options = setupsForPlacement(placement, this.setups).map((setup) => ({
                id: setup.id,
                value: setup.id,
                label: setup.active
                    ? setup.name
                    : this.$t('mn-recommendations.placementsTab.setupInactive', { name: setup.name }),
            }));

            // Keep a stored setup that no longer fits, so the select can show it.
            const current = this.matrix[placement.name]?.[salesChannelId]?.setupId;
            const setup = this.setups.find((candidate) => candidate.id === current);

            if (setup && !options.some((option) => option.value === current)) {
                options.push({ id: setup.id, value: setup.id, label: setup.name });
            }

            return options;
        },

        cell(placement, salesChannelId) {
            return this.matrix[placement.name][salesChannelId];
        },

        cellError(placement, salesChannelId) {
            const reason = this.problemsByCell[`${placement.name}|${salesChannelId}`];

            if (!reason) {
                return null;
            }

            return {
                code: `mn-recommendations.placementsTab.errors.${reason}`,
                detail: this.$t(`mn-recommendations.placementsTab.errors.${reason}`),
            };
        },

        onChangeSetup(placement, salesChannelId, setupId) {
            this.cell(placement, salesChannelId).setupId = setupId || null;
            this.problems = this.problems.length > 0 ? validateMatrix(this.matrix, this.placements, this.setupTypes) : [];
        },

        onChangeActive(placement, salesChannelId, active) {
            this.cell(placement, salesChannelId).active = !!active;
            this.problems = this.problems.length > 0 ? validateMatrix(this.matrix, this.placements, this.setupTypes) : [];
        },

        async save() {
            if (!this.canEdit || this.isLoading) {
                return false;
            }

            this.problems = validateMatrix(this.matrix, this.placements, this.setupTypes);

            if (this.problems.length > 0) {
                this.createNotificationError({
                    message: this.$t('mn-recommendations.placementsTab.notificationInvalid'),
                });

                return false;
            }

            const changes = collectChanges(this.matrix, this.placements);

            if (changes.length === 0) {
                return true;
            }

            const entities = changes.map((change) => {
                const entity = (change.id && this.settingEntities[change.id]) || this.settingRepository.create();

                entity.placement = change.placement;
                entity.salesChannelId = change.salesChannelId;
                entity.setupId = change.setupId;
                entity.active = change.active;

                return entity;
            });

            this.isLoading = true;

            try {
                await this.settingRepository.saveAll(entities);
                await this.load();

                return true;
            } catch {
                this.createNotificationError({
                    message: this.$t('mn-recommendations.placementsTab.notificationSaveError'),
                });
                this.isLoading = false;

                return false;
            }
        },
    },
});
