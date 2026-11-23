/*
 * CMS element `mn-recommendations`. The slot config keys are public contract and are read
 * by the storefront resolver: setupId, source (fixed | assigned), boxLayout, displayMode, elMinWidth.
 */
Shopware.Component.register('sw-cms-el-preview-mn-recommendations', () => import('./preview'));
Shopware.Component.register('sw-cms-el-config-mn-recommendations', () => import('./config'));
Shopware.Component.register('sw-cms-el-mn-recommendations', () => import('./component'));

Shopware.Service('cmsService').registerCmsElement({
    name: 'mn-recommendations',
    label: 'mn-recommendations-cms.element.label',
    component: 'sw-cms-el-mn-recommendations',
    configComponent: 'sw-cms-el-config-mn-recommendations',
    previewComponent: 'sw-cms-el-preview-mn-recommendations',
    defaultConfig: {
        setupId: {
            source: 'static',
            value: null,
        },
        source: {
            source: 'static',
            value: 'fixed',
        },
        boxLayout: {
            source: 'static',
            value: 'standard',
        },
        displayMode: {
            source: 'static',
            value: 'standard',
        },
        elMinWidth: {
            source: 'static',
            value: '300px',
        },
    },
});
