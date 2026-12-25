import template from './muwa-teams-channel-list.html.twig';
import { channelStatusKey, describeDelivery, describeError, describeTestResult } from '../../helper/channel-form';

const { Mixin } = Shopware;
const { Criteria } = Shopware.Data;

const STATUS_VARIANTS = { ok: 'success', unreadable: 'danger' };

/**
 * Notifications are rendered as HTML and kept in the browser storage. They only get fixed texts, never the
 * name of a channel or a flow.
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: ['repositoryFactory', 'acl', 'muwaTeamsChannelApiService'],

    mixins: [
        Mixin.getByName('notification'),
    ],

    metaInfo() {
        return {
            title: this.$createTitle(),
        };
    },

    data() {
        return {
            channels: [],
            isLoading: false,
            testingIds: [],
            showEditModal: false,
            editedChannel: null,
            deletedChannel: null,
            deleteError: null,
            isDeleting: false,
        };
    },

    computed: {
        repository() {
            return this.repositoryFactory.create('muwa_teams_channel');
        },

        columns() {
            return [
                { property: 'name', label: 'muwa-teams-channel.columns.name', primary: true, sortable: false },
                { property: 'status', label: 'muwa-teams-channel.columns.status', sortable: false },
                { property: 'delivery', label: 'muwa-teams-channel.columns.delivery', sortable: false },
                { property: 'changedAt', label: 'muwa-teams-channel.columns.changedAt', sortable: false },
            ];
        },

        canEdit() {
            return this.acl.can('muwa_teams_channel.editor');
        },

        canCreate() {
            return this.acl.can('muwa_teams_channel.creator');
        },

        canDelete() {
            return this.acl.can('muwa_teams_channel.deleter');
        },

        // Shopware 6.7 renders Meteor components, which have other variant names
        errorVariant() {
            return Shopware.Feature.isActive('v6.7.0.0') ? 'critical' : 'error';
        },

        deleteButtonVariant() {
            return Shopware.Feature.isActive('v6.7.0.0') ? 'critical' : 'danger';
        },
    },

    created() {
        this.loadChannels();
    },

    methods: {
        async loadChannels() {
            this.isLoading = true;

            const criteria = new Criteria(1, 500);
            criteria.addSorting(Criteria.sort('name', 'ASC'));

            try {
                const [channels, statuses] = await Promise.all([
                    this.repository.search(criteria, Shopware.Context.api),
                    this.loadStatuses(),
                ]);
                this.channels = Array.from(channels, (channel) => ({
                    id: channel.id,
                    name: channel.name,
                    status: statuses[channel.id],
                    changedAt: channel.updatedAt ?? channel.createdAt,
                    lastDeliveryStatus: channel.lastDeliveryStatus,
                    lastDeliveryReason: channel.lastDeliveryReason,
                    lastDeliveryHttpStatus: channel.lastDeliveryHttpStatus,
                    lastDeliveryAt: channel.lastDeliveryAt,
                    lastSuccessAt: channel.lastSuccessAt,
                }));
            } catch {
                this.channels = [];
                this.createNotificationError({
                    message: this.$tc('muwa-teams-channel.notification.loadError'),
                });
            } finally {
                this.isLoading = false;
            }
        },

        /**
         * The list is still useful without the statuses, they are shown as unknown then.
         */
        async loadStatuses() {
            try {
                return await this.muwaTeamsChannelApiService.getStatuses() ?? {};
            } catch {
                return {};
            }
        },

        statusLabel(channel) {
            return this.$tc(channelStatusKey(channel.status));
        },

        statusVariant(channel) {
            return STATUS_VARIANTS[channel.status] ?? 'neutral';
        },

        formatDate(value) {
            return Shopware.Utils.format.date(value, { month: '2-digit', day: '2-digit' }) || '–';
        },

        deliveryLabel(channel) {
            const delivery = describeDelivery(channel);

            return this.$tc(delivery.key, delivery.params);
        },

        deliveryVariant(channel) {
            return describeDelivery(channel).variant;
        },

        formatDateTime(value) {
            return Shopware.Utils.format.date(value) || '–';
        },

        isTesting(channel) {
            return this.testingIds.includes(channel.id);
        },

        onCreate() {
            if (!this.canCreate) {
                return;
            }

            this.editedChannel = null;
            this.showEditModal = true;
        },

        onEdit(channel) {
            if (!this.canEdit) {
                return;
            }

            this.editedChannel = channel;
            this.showEditModal = true;
        },

        onCloseEditModal() {
            this.showEditModal = false;
            this.editedChannel = null;
        },

        async onChannelSaved() {
            this.onCloseEditModal();
            this.createNotificationSuccess({
                message: this.$tc('muwa-teams-channel.notification.saved'),
            });

            await this.loadChannels();
        },

        async onTest(channel) {
            if (!this.canEdit || this.isTesting(channel)) {
                return;
            }

            this.testingIds = [...this.testingIds, channel.id];
            try {
                const result = describeTestResult(await this.muwaTeamsChannelApiService.sendTestMessage(channel.id));
                const message = this.$tc(result.key, result.params);

                if (result.success) {
                    this.createNotificationSuccess({ message });
                } else {
                    this.createNotificationError({ message });
                }
            } catch (exception) {
                this.createNotificationError({ message: this.$tc(describeError(exception).key) });
            } finally {
                this.testingIds = this.testingIds.filter((id) => id !== channel.id);
            }

            // The test result is now the last delivery of the channel
            await this.loadChannels();
        },

        onDelete(channel) {
            if (!this.canDelete) {
                return;
            }

            this.deleteError = null;
            this.deletedChannel = channel;
        },

        onCloseDeleteModal() {
            if (this.isDeleting) {
                return;
            }

            this.deletedChannel = null;
            this.deleteError = null;
        },

        async onConfirmDelete() {
            if (this.isDeleting) {
                return;
            }

            this.deleteError = null;
            this.isDeleting = true;
            try {
                await this.repository.delete(this.deletedChannel.id, Shopware.Context.api);
            } catch (exception) {
                this.deleteError = describeError(exception);
                return;
            } finally {
                this.isDeleting = false;
            }

            this.onCloseDeleteModal();
            this.createNotificationSuccess({
                message: this.$tc('muwa-teams-channel.notification.deleted'),
            });
            await this.loadChannels();
        },
    },
};
