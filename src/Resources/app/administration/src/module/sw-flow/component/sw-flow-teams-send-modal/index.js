import template from './sw-flow-teams-send-modal.html.twig';
import { CONTENT_SUBJECT_AND_TEXT, contentOptions, readConfig, validateConfig } from '../../helper/teams-action.js';

const { Criteria } = Shopware.Data;
const { ShopwareError } = Shopware.Classes;

// Translated by the administration as "This field must not be empty"
const REQUIRED_ERROR_CODE = 'c1051bb4-d103-4f74-8988-acbcafc7fdc3';

/**
 * Configuration of the Teams action. The flow builder opens it by its name, which is derived from the action name.
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: ['repositoryFactory', 'acl'],

    emits: ['modal-close', 'process-finish'],

    props: {
        /** Empty object for a new action */
        sequence: {
            type: Object,
            required: true,
        },
    },

    data() {
        return {
            // A copy: the sequence stays unchanged until the flow builder saves the result
            form: readConfig(this.sequence.config),
            invalidFields: [],
            hasChannels: true,
            isLoading: true,
        };
    },

    computed: {
        channelCriteria() {
            const criteria = new Criteria(1, 25);
            criteria.addSorting(Criteria.sort('name', 'ASC'));

            return criteria;
        },

        templateCriteria() {
            const criteria = new Criteria(1, 25);
            criteria.addAssociation('mailTemplateType');

            return criteria;
        },

        contentOptions() {
            return contentOptions((key) => this.$tc(key));
        },

        channelError() {
            return this.requiredError('teamsChannelId');
        },

        templateError() {
            return this.requiredError('mailTemplateId');
        },

        showNoChannels() {
            return !this.hasChannels && !this.form.teamsChannelId;
        },

        canOpenChannels() {
            return this.acl.can('muwa_teams_channel.viewer');
        },

        showPrivacyHint() {
            return this.form.messageContent === CONTENT_SUBJECT_AND_TEXT;
        },
    },

    created() {
        return this.createdComponent();
    },

    methods: {
        async createdComponent() {
            await Promise.all([this.checkChannel(), this.checkTemplate()]);
            this.isLoading = false;
        },

        async checkChannel() {
            const id = this.form.teamsChannelId;
            if (id && await this.exists('muwa_teams_channel', id)) {
                return;
            }

            this.clearDeleted('teamsChannelId');
            this.hasChannels = await this.exists('muwa_teams_channel');
        },

        async checkTemplate() {
            const id = this.form.mailTemplateId;
            if (id && !await this.exists('mail_template', id)) {
                this.clearDeleted('mailTemplateId');
            }
        },

        /**
         * Without an id: is there any entity? A missing privilege or a failed request counts as existing, so that
         * it never empties a stored value. A request without the privilege would open an error notification.
         */
        async exists(entity, id = null) {
            if (!this.acl.can(`${entity}:read`)) {
                return true;
            }

            const criteria = new Criteria(1, 1);
            if (id) {
                criteria.setIds([id]);
            }

            try {
                const result = await this.repositoryFactory.create(entity).searchIds(criteria, Shopware.Context.api);

                return result.data.length > 0;
            } catch {
                return true;
            }
        },

        clearDeleted(field) {
            if (!this.form[field]) {
                return;
            }

            this.form[field] = null;
            this.invalidFields = [...this.invalidFields, field];
        },

        requiredError(field) {
            return this.invalidFields.includes(field) ? new ShopwareError({ code: REQUIRED_ERROR_CODE }) : null;
        },

        onFieldChange(field) {
            if (this.form[field]) {
                this.invalidFields = this.invalidFields.filter((name) => name !== field);
            }
        },

        onClose() {
            this.$emit('modal-close');
        },

        onSave() {
            if (this.isLoading) {
                return;
            }

            const config = readConfig(this.form);
            this.invalidFields = validateConfig(config);
            if (this.invalidFields.length > 0) {
                return;
            }

            this.$emit('process-finish', { ...this.sequence, config });
        },
    },
};
