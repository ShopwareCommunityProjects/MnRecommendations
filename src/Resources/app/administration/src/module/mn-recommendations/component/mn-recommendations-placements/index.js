import template from './mn-recommendations-placements.html.twig';
import './mn-recommendations-placements.scss';
import { loadPlacements, loadTypes } from '../../service/registry.api';
import { label } from '../../service/registry';
import {
    boxSettingsErrorsByCell,
    buildMatrix,
    cellKey,
    collectChanges,
    jsonEquals,
    setupsForPlacement,
    validateMatrix,
} from '../../service/placement-matrix';
import { summary, validate as validateBoxSettings } from '../../../../box-settings/box-settings';

const { Mixin } = Shopware;
const { Criteria } = Shopware.Data;

const PLACEMENT_SETTING_ENTITY = 'mn_recommendation_placement_setting';

/**
 * Placements tab (R19, R23, R29 of FEAT-0001; R1, R2, R4, R9 of FEAT-0002): for every
 * registered placement (third-party ones included) and every sales channel the setup it
 * shows, whether it is active and its product box settings. Saves one
 * mn_recommendation_placement_setting row per placement and sales channel (created when
 * the merchandiser first changes the cell; a missing row is off with default boxes).
 * The setup select offers only setups of the placement's allowedTypes.
 * Placements without a sales channel switch get no active toggle; a chosen
 * setup is stored as active.
 * Box settings are edited in a modal with the shared editor; Apply keeps the value in the
 * cell, the page's Save writes all changed cells in one sync request (all or nothing).
 * Server violations on /boxSettings/<n> are shown on their cell.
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
            serverErrors: {},
            boxSettingsModal: null,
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

        // Setup problems per cell (the box settings problem is shown with the box settings).
        problemsByCell() {
            return Object.fromEntries(this.problems
                .filter((problem) => problem.reason !== 'boxSettingsInvalid')
                .map((problem) => [cellKey(problem.placement, problem.salesChannelId), problem.reason]));
        },

        boxSettingsProblemCells() {
            return new Set(this.problems
                .filter((problem) => problem.reason === 'boxSettingsInvalid')
                .map((problem) => cellKey(problem.placement, problem.salesChannelId)));
        },

        boxSettingsModalTitle() {
            if (!this.boxSettingsModal) {
                return '';
            }

            return this.$t('mn-recommendations.placementsTab.boxSettings.modalTitle', {
                placement: this.placementLabel(this.boxSettingsModal.placement),
                salesChannel: this.salesChannelName(this.boxSettingsModal.salesChannel),
            });
        },

        canApplyBoxSettings() {
            return this.boxSettingsModal !== null
                && this.canEdit
                && validateBoxSettings(this.boxSettingsModal.value).length === 0;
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
            this.serverErrors = {};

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

        salesChannelName(salesChannel) {
            return salesChannel.translated?.name || salesChannel.name;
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
            const reason = this.problemsByCell[cellKey(placement.name, salesChannelId)];

            if (!reason) {
                return null;
            }

            return {
                code: `mn-recommendations.placementsTab.errors.${reason}`,
                detail: this.$t(`mn-recommendations.placementsTab.errors.${reason}`),
            };
        },

        boxSettingsSummary(placement, salesChannelId) {
            return summary(this.cell(placement, salesChannelId).boxSettings, this.$t.bind(this));
        },

        /** The first server violation of the cell's box settings, else a client-side problem. */
        boxSettingsError(placement, salesChannelId) {
            const key = cellKey(placement.name, salesChannelId);
            const serverErrors = this.serverErrors[key];

            if (serverErrors && serverErrors.length > 0) {
                return serverErrors[0];
            }

            if (this.boxSettingsProblemCells.has(key)) {
                const code = 'mn-recommendations.placementsTab.errors.boxSettingsInvalid';

                return { code, detail: this.$t(code) };
            }

            return null;
        },

        revalidate() {
            this.problems = this.problems.length > 0 ? validateMatrix(this.matrix, this.placements, this.setupTypes) : [];
        },

        onChangeSetup(placement, salesChannelId, setupId) {
            this.cell(placement, salesChannelId).setupId = setupId || null;
            this.revalidate();
        },

        onChangeActive(placement, salesChannelId, active) {
            this.cell(placement, salesChannelId).active = !!active;
            this.revalidate();
        },

        onOpenBoxSettings(placement, salesChannel) {
            const value = this.cell(placement, salesChannel.id).boxSettings;

            this.boxSettingsModal = {
                placement,
                salesChannel,
                // The editor works on a copy; Cancel leaves the cell untouched.
                value: value === null || value === undefined ? null : JSON.parse(JSON.stringify(value)),
            };
        },

        onChangeBoxSettingsDraft(value) {
            if (this.boxSettingsModal) {
                this.boxSettingsModal.value = value;
            }
        },

        onCloseBoxSettings() {
            this.boxSettingsModal = null;
        },

        // Closed with the close button, Escape or the backdrop: same as Cancel.
        onBoxSettingsModalChange(isOpen) {
            if (!isOpen) {
                this.boxSettingsModal = null;
            }
        },

        onApplyBoxSettings() {
            if (!this.canApplyBoxSettings) {
                return;
            }

            const { placement, salesChannel, value } = this.boxSettingsModal;
            const cell = this.cell(placement, salesChannel.id);

            if (!jsonEquals(cell.boxSettings ?? null, value ?? null)) {
                cell.boxSettings = value;

                // A changed value gets a new server verdict on the next save.
                const { [cellKey(placement.name, salesChannel.id)]: _removed, ...rest } = this.serverErrors;
                this.serverErrors = rest;
            }

            this.boxSettingsModal = null;
            this.revalidate();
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

            const written = [];
            const entities = [];

            changes.forEach((change) => {
                const entity = (change.id && this.settingEntities[change.id]) || this.settingRepository.create();

                entity.placement = change.placement;
                entity.salesChannelId = change.salesChannelId;
                entity.setupId = change.setupId;
                entity.active = change.active;
                entity.boxSettings = change.boxSettings;

                // The sync payload holds only entities with changes; keep the same order, so
                // a violation's index points to its cell.
                if (this.settingRepository.changesetGenerator.generate(entity).changes !== null) {
                    written.push(change);
                    entities.push(entity);
                }
            });

            if (entities.length === 0) {
                return true;
            }

            this.isLoading = true;
            this.serverErrors = {};

            try {
                // One request, one transaction: either every changed row is written or none.
                await this.settingRepository.sync(entities);
                await this.load();

                return true;
            } catch (error) {
                this.serverErrors = boxSettingsErrorsByCell(error?.response?.data?.errors, written);
                this.createNotificationError({
                    message: this.$t(Object.keys(this.serverErrors).length > 0
                        ? 'mn-recommendations.placementsTab.notificationInvalid'
                        : 'mn-recommendations.placementsTab.notificationSaveError'),
                });
                this.isLoading = false;

                return false;
            }
        },
    },
});
