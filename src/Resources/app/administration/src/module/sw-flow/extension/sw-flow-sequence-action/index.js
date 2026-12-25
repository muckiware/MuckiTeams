import { ACTION_NAME, collectNameIds, describe, templateName } from '../../helper/teams-action.js';

const { Criteria } = Shopware.Data;

/**
 * Shows channel, template and content on the card of the Teams action. The flow builder only loads the names
 * its own actions need, so the names are loaded here.
 */
export default {
    compatConfig: Shopware.compatConfig,

    inject: ['repositoryFactory', 'acl'],

    data() {
        return {
            // Names by id, null if there is none
            muwaTeamsNames: { channels: {}, templates: {} },
            // Ids of the running request, empty if there is none
            muwaTeamsPendingIds: '',
            muwaTeamsRequestNumber: 0,
        };
    },

    watch: {
        sequence() {
            this.muwaTeamsLoadNames();
        },
    },

    created() {
        this.muwaTeamsLoadNames();
    },

    beforeUnmount() {
        this.muwaTeamsRequestNumber += 1;
    },

    methods: {
        getActionDescriptions(sequence, ...args) {
            if (sequence?.actionName !== ACTION_NAME) {
                return this.$super('getActionDescriptions', sequence, ...args);
            }

            const names = { ...this.muwaTeamsNames, isLoading: this.muwaTeamsPendingIds !== '' };

            return describe(sequence.config, names, (key) => this.$tc(key));
        },

        /**
         * The flow builder passes a new sequence object after every change in the flow. Only names that are not
         * known yet are requested, and a running request is only replaced if other ids are needed.
         */
        async muwaTeamsLoadNames() {
            const ids = collectNameIds(this.sequence);
            const channels = ids.channels.filter((id) => this.muwaTeamsNames.channels[id] === undefined);
            const templates = ids.templates.filter((id) => this.muwaTeamsNames.templates[id] === undefined);
            const pendingIds = [...channels, ...templates].join();

            if (pendingIds === this.muwaTeamsPendingIds) {
                return;
            }

            this.muwaTeamsPendingIds = pendingIds;
            this.muwaTeamsRequestNumber += 1;
            const requestNumber = this.muwaTeamsRequestNumber;

            const [channelNames, templateNames] = await Promise.all([
                this.muwaTeamsFetchNames('muwa_teams_channel', channels, (channel) => channel.name),
                this.muwaTeamsFetchNames('mail_template', templates, templateName, 'mailTemplateType'),
            ]);

            if (requestNumber !== this.muwaTeamsRequestNumber) {
                return;
            }

            this.muwaTeamsNames = {
                channels: { ...this.muwaTeamsNames.channels, ...channelNames },
                templates: { ...this.muwaTeamsNames.templates, ...templateNames },
            };
            this.muwaTeamsPendingIds = '';
        },

        /**
         * Never fails: deleted and not allowed ids get null and are not requested again. After a failed request
         * the ids stay unknown, so the next change of the sequence retries them. The card shows both as missing.
         * A request without the privilege would open an error notification of the administration.
         */
        async muwaTeamsFetchNames(entity, ids, getName, association = null) {
            const names = Object.fromEntries(ids.map((id) => [id, null]));
            if (ids.length === 0 || !this.acl.can(`${entity}:read`)) {
                return names;
            }

            const criteria = new Criteria(1, ids.length);
            criteria.setIds(ids);
            if (association) {
                criteria.addAssociation(association);
            }

            try {
                const entities = await this.repositoryFactory.create(entity).search(criteria, Shopware.Context.api);
                entities.forEach((item) => {
                    names[item.id] = getName(item);
                });

                return names;
            } catch {
                return {};
            }
        },
    },
};
