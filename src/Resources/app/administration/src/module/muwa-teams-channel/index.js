import './acl';
import MuwaTeamsChannelApiService from './service/muwa-teams-channel.api.service';

import deDE from './snippet/de-DE.json';
import enGB from './snippet/en-GB.json';

Shopware.Service().register('muwaTeamsChannelApiService', (container) => {
    const initContainer = Shopware.Application.getContainer('init');

    return new MuwaTeamsChannelApiService(initContainer.httpClient, container.loginService);
});

Shopware.Component.register('muwa-teams-channel-list', () => import('./page/muwa-teams-channel-list'));
Shopware.Component.register('muwa-teams-channel-modal', () => import('./component/muwa-teams-channel-modal'));

Shopware.Module.register('muwa-teams-channel', {
    type: 'plugin',
    name: 'muwaTeamsChannel',
    title: 'muwa-teams-channel.general.mainMenuLabel',
    description: 'muwa-teams-channel.general.description',
    color: '#c04d01',
    icon: 'regular-comments',

    snippets: {
        'de-DE': deDE,
        'en-GB': enGB,
    },

    routes: {
        index: {
            component: 'muwa-teams-channel-list',
            path: 'index',
            meta: {
                parentPath: 'sw.settings.index.plugins',
                privilege: 'muwa_teams_channel.viewer',
            },
        },
    },

    settingsItem: [
        {
            name: 'muwa-teams-channel-index',
            to: 'muwa.teams.channel.index',
            group: 'plugins',
            icon: 'regular-comments',
            backgroundEnabled: true,
            privilege: 'muwa_teams_channel.viewer',
            label: 'muwa-teams-channel.general.mainMenuLabel',
        },
    ],
});
