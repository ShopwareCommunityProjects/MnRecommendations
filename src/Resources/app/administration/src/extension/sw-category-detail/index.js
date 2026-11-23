const { Criteria } = Shopware.Data;

/**
 * Loads category.mnRecommendationAssignments with the category, so the
 * recommendations card edits them and the category save button writes them.
 * Only with the read privilege: an association the user can't read would
 * make the whole category request fail.
 */
Shopware.Component.override('sw-category-detail', {
    computed: {
        categoryCriteria() {
            const criteria = this.$super('categoryCriteria');

            if (this.acl.can('mn_recommendation_category_assignment:read')) {
                criteria.getAssociation('mnRecommendationAssignments').setLimit(100).addSorting(Criteria.sort('position', 'ASC'));
            }

            return criteria;
        },
    },
});
