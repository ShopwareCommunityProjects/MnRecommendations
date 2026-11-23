/*
 * Block `mn-recommendations` in the "Commerce" category with one slot `recommendations`
 * holding the element `mn-recommendations`. Allowed on every page type (product,
 * listing, landing and shop pages).
 */
Shopware.Component.register('sw-cms-preview-mn-recommendations', () => import('./preview'));
Shopware.Component.register('sw-cms-block-mn-recommendations', () => import('./component'));

Shopware.Service('cmsService').registerCmsBlock({
    name: 'mn-recommendations',
    label: 'mn-recommendations-cms.block.label',
    category: 'commerce',
    component: 'sw-cms-block-mn-recommendations',
    previewComponent: 'sw-cms-preview-mn-recommendations',
    defaultConfig: {
        marginBottom: '20px',
        marginTop: '20px',
        marginLeft: null,
        marginRight: null,
        sizingMode: 'boxed',
    },
    slots: {
        recommendations: 'mn-recommendations',
    },
});
