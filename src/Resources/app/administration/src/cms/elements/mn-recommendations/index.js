/*
 * CMS element `mn-recommendations`. The slot config keys are public contract and are read
 * by the storefront resolver: setupId, source (fixed | assigned), presentation (stacked | tabs; only for
 * source assigned), boxLayout, displayMode, elMinWidth,
 * boxSettings (FEAT-0002: `null` or box settings v1 {v: 1, size, parts}; when set, it supersedes
 * boxLayout, and compact ignores elMinWidth).
 * Layouts saved before boxSettings existed have no such key: the mixin's initElementConfig adds
 * `{source: 'static', value: null}`, which renders exactly as before. The editor only writes a
 * value when the merchandiser changes it.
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
        presentation: {
            source: 'static',
            value: 'stacked',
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
        boxSettings: {
            source: 'static',
            value: null,
        },
    },
});
