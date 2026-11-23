import template from './sw-category-detail-products.html.twig';

/**
 * Recommendations card on the category's products tab: the setups assigned to
 * the category (R13), saved with the category.
 */
Shopware.Component.override('sw-category-detail-products', {
    template,

    computed: {
        mnAssignments() {
            return this.category?.extensions?.mnRecommendationAssignments ?? null;
        },
    },
});
