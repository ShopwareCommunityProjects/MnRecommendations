/*
 * Module "Recommendations" (Marketing menu): recommendation setups (list and
 * detail) and the placements tab (setup and active state per placement and
 * sales channel). R12, R19, R22, R26, R29.
 *
 *   acl                                          privileges (mn_recommendation_setup.*)
 *   page/mn-recommendations-list                 tabs "Setups", "Placements" and "Statistics"
 *   page/mn-recommendations-statistics           statistics tab (FEAT-0004; privilege mn_recommendation_statistics:read)
 *   page/mn-recommendations-detail               create and edit a setup (smart bar, tabs)
 *   view/mn-recommendations-detail-general       tab "General": name, type, heading, maximum, active
 *   view/mn-recommendations-detail-configuration tab "Configuration": type config, exclusions
 *   component/mn-recommendations-placements      placements tab
 *   component/mn-recommendations-type-config-ruleBased  config form of the ruleBased type
 *
 * Type config components: the "Configuration" tab of the detail page renders the component
 * "mn-recommendations-type-config-<type name>" if it is registered, with the props
 *   config    the setup's config (object or null)
 *   setup     the setup entity (read only)
 *   disabled  true without edit privilege
 *   errors    list of translated config error messages from the last save
 * and listens to "update:config" with the new config object.
 *
 * Snippets in ./snippet are loaded by the administration snippet finder.
 */
import './acl';
import './component/mn-recommendations-type-config-ruleBased';
import './component/mn-recommendations-placements';
import './page/mn-recommendations-list';
import './page/mn-recommendations-statistics';
import './page/mn-recommendations-detail';
import './view/mn-recommendations-detail-general';
import './view/mn-recommendations-detail-configuration';

/**
 * Tabs of the setup detail page, the same for create and detail
 * (route names mn.recommendations.{create,detail}.{general,configuration}).
 */
function detailChildren(privilege) {
    return {
        general: {
            component: 'mn-recommendations-detail-general',
            path: 'general',
            meta: {
                parentPath: 'mn.recommendations.index',
                privilege,
            },
        },
        configuration: {
            component: 'mn-recommendations-detail-configuration',
            path: 'configuration',
            meta: {
                parentPath: 'mn.recommendations.index',
                privilege,
            },
        },
    };
}

Shopware.Module.register('mn-recommendations', {
    type: 'plugin',
    name: 'mn-recommendations',
    title: 'mn-recommendations.general.mainMenuItemGeneral',
    description: 'mn-recommendations.general.descriptionTextModule',
    version: '1.0.0',
    targetVersion: '1.0.0',
    color: 'var(--sw-color-module-yellow-default)',
    icon: 'regular-thumbs-up',
    favicon: 'icon-module-marketing.svg',
    entity: 'mn_recommendation_setup',

    routes: {
        index: {
            component: 'mn-recommendations-list',
            path: 'index',
            meta: {
                privilege: 'mn_recommendation_setup.viewer',
            },
            props: {
                default() {
                    return { view: 'setups' };
                },
            },
        },
        placements: {
            component: 'mn-recommendations-list',
            path: 'placements',
            meta: {
                privilege: 'mn_recommendation_setup.viewer',
            },
            props: {
                default() {
                    return { view: 'placements' };
                },
            },
        },
        // FEAT-0004 R14: query setupId filters to one setup (link of the setup's 30-day card).
        statistics: {
            component: 'mn-recommendations-list',
            path: 'statistics',
            meta: {
                privilege: 'mn_recommendation_statistics:read',
            },
            props: {
                default(route) {
                    const setupId = typeof route.query.setupId === 'string' ? route.query.setupId.toLowerCase() : null;

                    return { view: 'statistics', statisticsSetupId: setupId || null };
                },
            },
        },
        create: {
            component: 'mn-recommendations-detail',
            path: 'create',
            redirect: {
                name: 'mn.recommendations.create.general',
            },
            meta: {
                parentPath: 'mn.recommendations.index',
                privilege: 'mn_recommendation_setup.creator',
            },
            children: detailChildren('mn_recommendation_setup.creator'),
        },
        detail: {
            component: 'mn-recommendations-detail',
            path: 'detail/:id',
            // Keeps "mn.recommendations.detail" (list links, old URLs) working.
            redirect: {
                name: 'mn.recommendations.detail.general',
            },
            meta: {
                parentPath: 'mn.recommendations.index',
                privilege: 'mn_recommendation_setup.viewer',
            },
            children: detailChildren('mn_recommendation_setup.viewer'),
            props: {
                default(route) {
                    return { setupId: route.params.id.toLowerCase() };
                },
            },
        },
    },

    navigation: [
        {
            id: 'mn-recommendations',
            path: 'mn.recommendations.index',
            label: 'mn-recommendations.general.mainMenuItemGeneral',
            parent: 'sw-marketing',
            color: 'var(--sw-color-module-yellow-default)',
            privilege: 'mn_recommendation_setup.viewer',
            position: 100,
        },
    ],
});
