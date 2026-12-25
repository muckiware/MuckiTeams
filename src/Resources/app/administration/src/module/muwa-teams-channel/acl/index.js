Shopware.Service('privileges').addPrivilegeMappingEntry({
    category: 'permissions',
    parent: 'settings',
    key: 'muwa_teams_channel',
    roles: {
        viewer: {
            privileges: ['muwa_teams_channel:read'],
            dependencies: [],
        },
        editor: {
            privileges: ['muwa_teams_channel:update'],
            dependencies: ['muwa_teams_channel.viewer'],
        },
        creator: {
            privileges: ['muwa_teams_channel:create'],
            dependencies: [
                'muwa_teams_channel.viewer',
                'muwa_teams_channel.editor',
            ],
        },
        deleter: {
            privileges: ['muwa_teams_channel:delete'],
            dependencies: ['muwa_teams_channel.viewer'],
        },
    },
});

/**
 * The flow action shows the channel names, so whoever may see flows has to read channels. The privileges
 * service (6.6 and 6.7) merges entries with the same category and key and concatenates their privileges:
 * the core mapping of `flow` stays as it is.
 */
Shopware.Service('privileges').addPrivilegeMappingEntry({
    category: 'permissions',
    parent: 'settings',
    key: 'flow',
    roles: {
        viewer: {
            privileges: ['muwa_teams_channel:read'],
            dependencies: [],
        },
    },
});
