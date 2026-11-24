/*
 * Privileges of the recommendations module (Marketing > Recommendations).
 * One key, mn_recommendation_setup, covers the setups and the placements tab:
 *   viewer   sees setups, placement settings and the statistics (FEAT-0004 R20:
 *            mn_recommendation_statistics:read; saved roles get it by migration)
 *   editor   changes setups and the placement settings
 *   creator  creates setups
 *   deleter  deletes setups (their product and category assignments are deleted
 *            with them, placement settings lose the setup)
 */
const privileges = Shopware.Service('privileges');

privileges.addPrivilegeMappingEntry({
    category: 'permissions',
    parent: 'marketing',
    key: 'mn_recommendation_setup',
    roles: {
        viewer: {
            privileges: [
                'mn_recommendation_setup:read',
                'mn_recommendation_setup_translation:read',
                'mn_recommendation_placement_setting:read',
                'sales_channel:read',
                // ruleBased type config: the property group select
                'property_group:read',
                'user_config:read',
                'user_config:create',
                'user_config:update',
                // statistics tab, the setup's 30-day card, the origin on order lines
                'mn_recommendation_statistics:read',
            ],
            dependencies: [],
        },
        editor: {
            privileges: [
                'mn_recommendation_setup:update',
                'mn_recommendation_setup_translation:create',
                'mn_recommendation_setup_translation:update',
                'mn_recommendation_placement_setting:create',
                'mn_recommendation_placement_setting:update',
                'mn_recommendation_placement_setting:delete',
            ],
            dependencies: ['mn_recommendation_setup.viewer'],
        },
        creator: {
            privileges: [
                'mn_recommendation_setup:create',
                'mn_recommendation_setup_translation:create',
            ],
            dependencies: ['mn_recommendation_setup.viewer', 'mn_recommendation_setup.editor'],
        },
        deleter: {
            privileges: [
                'mn_recommendation_setup:delete',
                'mn_recommendation_setup_translation:delete',
                'mn_recommendation_product_assignment:delete',
                'mn_recommendation_category_assignment:delete',
                'mn_recommendation_placement_setting:update',
            ],
            dependencies: ['mn_recommendation_setup.viewer'],
        },
    },
});

/*
 * Other areas of this plugin work inside core modules, so the core roles get
 * the privileges they need. Merged into the core entries (the core registers
 * them before plugin modules load); an entry that doesn't exist is skipped.
 *   cms       the Shopping Experiences element lists the setups in its config
 *   product   the cross-selling tab card: assignments and the "Applies" line
 *   category  the products tab card: assignments
 * Setup names, types and headings are readable for these roles; changing the
 * setups themselves still needs mn_recommendation_setup.editor.
 */
const SETUP_READ = ['mn_recommendation_setup:read', 'mn_recommendation_setup_translation:read'];

function extendCoreRole(key, roles) {
    const exists = privileges
        .getPrivilegesMappings()
        .some((mapping) => mapping.category === 'permissions' && mapping.key === key);

    if (!exists) {
        return;
    }

    privileges.addPrivilegeMappingEntry({
        category: 'permissions',
        parent: null,
        key,
        roles: Object.fromEntries(
            Object.entries(roles).map(([role, rolePrivileges]) => [role, { privileges: rolePrivileges, dependencies: [] }]),
        ),
    });
}

extendCoreRole('cms', {
    viewer: SETUP_READ,
});

extendCoreRole('product', {
    viewer: [...SETUP_READ, 'mn_recommendation_product_assignment:read'],
    editor: [
        'mn_recommendation_product_assignment:create',
        'mn_recommendation_product_assignment:update',
        'mn_recommendation_product_assignment:delete',
    ],
});

extendCoreRole('category', {
    viewer: [...SETUP_READ, 'mn_recommendation_category_assignment:read'],
    editor: [
        'mn_recommendation_category_assignment:create',
        'mn_recommendation_category_assignment:update',
        'mn_recommendation_category_assignment:delete',
    ],
});
