const { Criteria } = Shopware.Data;

/**
 * Loads product.mnRecommendationAssignments with the product, so the
 * recommendations card edits them and the product save button writes them.
 * Only with the read privilege: an association the user can't read would
 * make the whole product request fail.
 */
Shopware.Component.override('sw-product-detail', {
    computed: {
        productCriteria() {
            const criteria = this.$super('productCriteria');

            if (this.acl.can('mn_recommendation_product_assignment:read')) {
                criteria.getAssociation('mnRecommendationAssignments').setLimit(100).addSorting(Criteria.sort('position', 'ASC'));
            }

            return criteria;
        },
    },
});
