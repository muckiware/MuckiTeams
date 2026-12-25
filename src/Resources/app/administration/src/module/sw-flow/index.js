import { ACTION_NAME } from './helper/teams-action.js';

// The snippet files are collected by the snippet finder of the administration, there is no module to register
Shopware.Component.register('sw-flow-teams-send-modal', () => import('./component/sw-flow-teams-send-modal'));
Shopware.Component.override('sw-flow-sequence-action', () => import('./extension/sw-flow-sequence-action'));

const flowBuilderService = Shopware.Service('flowBuilderService');

flowBuilderService.addActionNames({ TEAMS_SEND: ACTION_NAME });
flowBuilderService.addIcons({ teamsSend: 'regular-comments' });
flowBuilderService.addLabels({ teamsSend: 'muwa-teams-flow.actionLabel' });
flowBuilderService.addActionGroupMapping({ [ACTION_NAME]: 'general' });
