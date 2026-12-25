import template from './muwa-teams-channel-modal.html.twig';
import {
    buildSavePayload,
    describeError,
    formErrorKeys,
    isUrlRequired,
    NAME_MAX_LENGTH,
    urlFieldKeys,
} from '../../helper/channel-form';

/**
 * Creates or edits a Teams channel. The stored webhook URL is never loaded, so its field always starts empty.
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: ['muwaTeamsChannelApiService'],

    emits: ['modal-close', 'channel-saved'],

    props: {
        /** Row of the channel list, null for a new channel */
        channel: {
            type: Object,
            required: false,
            default: null,
        },
    },

    data() {
        return {
            form: {
                id: this.channel?.id ?? null,
                name: this.channel?.name ?? '',
                webhookUrl: '',
                status: this.channel?.status,
            },
            errorKeys: [],
            isSaving: false,
        };
    },

    computed: {
        nameMaxLength() {
            return NAME_MAX_LENGTH;
        },

        title() {
            return this.$tc(this.channel
                ? 'muwa-teams-channel.modal.titleEdit'
                : 'muwa-teams-channel.modal.titleCreate');
        },

        urlRequired() {
            return isUrlRequired(this.form);
        },

        urlPlaceholder() {
            const { placeholder } = urlFieldKeys(this.form);

            return placeholder ? this.$tc(placeholder) : '';
        },

        urlHint() {
            return this.$tc(urlFieldKeys(this.form).hint);
        },

        // sw-alert passes the variant to mt-banner in 6.7, which has other names
        errorVariant() {
            return Shopware.Feature.isActive('v6.7.0.0') ? 'critical' : 'error';
        },
    },

    beforeUnmount() {
        this.clearUrl();
    },

    methods: {
        clearUrl() {
            this.form.webhookUrl = '';
        },

        onClose() {
            if (this.isSaving) {
                return;
            }

            this.clearUrl();
            this.$emit('modal-close');
        },

        async onSave() {
            if (this.isSaving) {
                return;
            }

            this.errorKeys = formErrorKeys(this.form);
            if (this.errorKeys.length > 0) {
                return;
            }

            this.isSaving = true;
            try {
                await this.muwaTeamsChannelApiService.save(buildSavePayload(this.form));
                this.clearUrl();
                this.$emit('channel-saved');
            } catch (exception) {
                this.errorKeys = [describeError(exception).key];
            } finally {
                this.isSaving = false;
            }
        },
    },
};
