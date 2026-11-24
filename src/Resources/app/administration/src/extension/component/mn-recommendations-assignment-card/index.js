import template from './mn-recommendations-assignment-card.html.twig';
import './mn-recommendations-assignment-card.scss';

const { Criteria } = Shopware.Data;

const SETUP_ENTITY = 'mn_recommendation_setup';

/**
 * Card listing the setups assigned to a product or category, in order.
 * Works on the owner's loaded association collection
 * (`extensions.mnRecommendationAssignments`), so the changes are written
 * with the owner's own save button.
 *
 * Setup names need `mn_recommendation_setup:read`; without it the card shows
 * the number of setups only and can't be edited.
 */
Shopware.Component.register('mn-recommendations-assignment-card', {
    template,

    inject: ['repositoryFactory', 'acl'],

    mixins: [Shopware.Mixin.getByName('notification')],

    emits: ['change'],

    props: {
        // EntityCollection of assignments (the owner's extensions.mnRecommendationAssignments).
        assignments: {
            type: Object,
            required: false,
            default: null,
        },

        // mn_recommendation_product_assignment or mn_recommendation_category_assignment
        assignmentEntity: {
            type: String,
            required: true,
        },

        title: {
            type: String,
            required: true,
        },

        description: {
            type: String,
            required: false,
            default: '',
        },

        // Setup ids shown elsewhere in the card (the "Applies" line), whose names are loaded too.
        extraSetupIds: {
            type: Array,
            required: false,
            default: () => [],
        },

        disabled: {
            type: Boolean,
            required: false,
            default: false,
        },

        isLoading: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    data() {
        return {
            setups: {},
            // Removed saved assignments by setup id, reused when the setup is added again before saving.
            removed: {},
        };
    },

    computed: {
        assignmentRepository() {
            return this.repositoryFactory.create(this.assignmentEntity);
        },

        setupRepository() {
            return this.repositoryFactory.create(SETUP_ENTITY);
        },

        // Without the read privilege the owner is loaded without the association,
        // and the hydrator still creates an empty collection for it.
        isLoaded() {
            return this.assignments !== null && this.acl.can(`${this.assignmentEntity}:read`);
        },

        canReadSetups() {
            return this.acl.can(`${SETUP_ENTITY}:read`);
        },

        canEdit() {
            return (
                !this.disabled &&
                this.isLoaded &&
                this.canReadSetups &&
                ['create', 'update', 'delete'].every((action) => this.acl.can(`${this.assignmentEntity}:${action}`))
            );
        },

        sortedAssignments() {
            if (!this.isLoaded) {
                return [];
            }

            return Array.from(this.assignments).sort((a, b) => (a.position ?? 0) - (b.position ?? 0));
        },

        assignmentColumns() {
            return [
                {
                    property: 'setupId',
                    label: this.$t('mn-recommendations-assignment.card.columnSetup'),
                    primary: true,
                    sortable: false,
                },
                {
                    property: 'position',
                    label: this.$t('mn-recommendations-assignment.card.columnPosition'),
                    align: 'center',
                    width: '120px',
                    sortable: false,
                },
            ];
        },

        assignedSetupIds() {
            return this.sortedAssignments.map((assignment) => assignment.setupId);
        },

        setupCriteria() {
            const criteria = new Criteria(1, 25);
            criteria.addSorting(Criteria.sort('name', 'ASC'));
            if (this.assignedSetupIds.length > 0) {
                criteria.addFilter(Criteria.not('AND', [Criteria.equalsAny('id', this.assignedSetupIds)]));
            }

            return criteria;
        },

        neededSetupIds() {
            return [...new Set([...this.assignedSetupIds, ...this.extraSetupIds])].sort();
        },
    },

    watch: {
        // A new collection (the owner was reloaded, e.g. after saving) has its own origin.
        assignments() {
            this.removed = {};
        },

        neededSetupIds: {
            immediate: true,
            handler(ids) {
                void this.loadSetups(ids);
            },
        },
    },

    methods: {
        async loadSetups(ids) {
            const missing = ids.filter((id) => !this.setups[id]);
            if (!this.canReadSetups || missing.length === 0) {
                return;
            }

            const criteria = new Criteria(1, missing.length);
            criteria.setIds(missing);
            try {
                const result = await this.setupRepository.search(criteria, Shopware.Context.api);
                result.forEach((setup) => {
                    this.setups[setup.id] = setup;
                });
            } catch {
                // Keep the names loaded so far; the missing ones show as unknown until the next load.
                this.createNotificationError({
                    message: this.$t('mn-recommendations-assignment.card.setupLoadError'),
                });
            }
        },

        setupName(setupId) {
            const setup = this.setups[setupId];
            if (!setup) {
                return this.canReadSetups
                    ? this.$t('mn-recommendations-assignment.card.unknownSetup')
                    : this.$t('mn-recommendations-assignment.card.hiddenSetup');
            }

            return setup.active === false
                ? this.$t('mn-recommendations-assignment.card.inactiveSetup', { name: setup.name })
                : setup.name;
        },

        // "A, B" with setup names, or "2 setups" without the privilege to read setups.
        setupLabels(setupIds) {
            if (!setupIds || setupIds.length === 0) {
                return '';
            }
            if (!this.canReadSetups) {
                return this.$tc('mn-recommendations-assignment.card.setupCount', setupIds.length, { count: setupIds.length });
            }

            return setupIds.map((id) => this.setupName(id)).join(', ');
        },

        onAddSetup(setupId, setup) {
            if (!setupId || !this.canEdit || this.assignedSetupIds.includes(setupId)) {
                return;
            }
            if (setup) {
                this.setups[setupId] = setup;
            }

            let assignment = this.removed[setupId];
            if (assignment) {
                delete this.removed[setupId];
            } else {
                assignment = this.assignmentRepository.create(Shopware.Context.api);
                assignment.setupId = setupId;
            }
            assignment.position = this.sortedAssignments.length;
            this.assignments.add(assignment);
            this.renumber(this.sortedAssignments);
        },

        onRemove(assignment) {
            if (!this.canEdit) {
                return;
            }
            if (!assignment.isNew()) {
                this.removed[assignment.setupId] = assignment;
            }
            this.assignments.remove(assignment.id);
            this.renumber(this.sortedAssignments);
        },

        // The core position column has already swapped the two positions.
        onPositionChanged() {
            this.renumber(this.sortedAssignments);
        },

        renumber(ordered) {
            ordered.forEach((assignment, position) => {
                if (assignment.position !== position) {
                    assignment.position = position;
                }
            });
            this.$emit('change');
        },
    },
});
