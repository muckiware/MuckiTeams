export const ACTION_NAME = 'action.teams.send';

const CONTENT_SUBJECT = 'subject';
export const CONTENT_SUBJECT_AND_TEXT = 'subject_and_text';

const REQUIRED_FIELDS = ['teamsChannelId', 'mailTemplateId'];

const CONTENT_LABELS = {
    [CONTENT_SUBJECT]: 'muwa-teams-flow.content.subject',
    [CONTENT_SUBJECT_AND_TEXT]: 'muwa-teams-flow.content.subjectAndText',
};

const HTML_ENTITIES = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };

function readId(value) {
    return typeof value === 'string' && value !== '' ? value : null;
}

function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, (character) => HTML_ENTITIES[character]);
}

/**
 * Returns a new object with exactly the keys of this action, whatever is stored.
 */
export function readConfig(config) {
    return {
        teamsChannelId: readId(config?.teamsChannelId),
        mailTemplateId: readId(config?.mailTemplateId),
        messageContent: config?.messageContent === CONTENT_SUBJECT_AND_TEXT
            ? CONTENT_SUBJECT_AND_TEXT
            : CONTENT_SUBJECT,
    };
}

/**
 * @returns {string[]} Names of the required fields which are empty
 */
export function validateConfig(config) {
    return REQUIRED_FIELDS.filter((field) => !config[field]);
}

export function contentOptions(translate) {
    return Object.entries(CONTENT_LABELS).map(([value, key]) => ({ value, label: translate(key) }));
}

/**
 * @param {Object} sequence A single sequence or an object of sequences, as the flow builder passes it
 * @returns {{channels: string[], templates: string[]}} Sorted and unique
 */
export function collectNameIds(sequence) {
    const sequences = sequence.id ? [sequence] : Object.values(sequence);
    const configs = sequences
        .filter((item) => item?.actionName === ACTION_NAME)
        .map((item) => readConfig(item.config));
    const unique = (field) => [...new Set(configs.map((config) => config[field]).filter(Boolean))].sort();

    return { channels: unique('teamsChannelId'), templates: unique('mailTemplateId') };
}

/**
 * Same parts as in the template selection of the flow builder.
 */
export function templateName(template) {
    const type = template.mailTemplateType;

    return [
        template.translated?.description ?? template.description,
        type?.translated?.name ?? type?.name,
    ].filter(Boolean).join(' – ');
}

/**
 * Description on the action card. The flow builder renders it with v-html, so everything has to be escaped.
 *
 * @param {Object} config
 * @param {{channels: Object, templates: Object, isLoading?: boolean}} names Names by id
 * @param {function(string): string} translate
 */
export function describe(config, names, translate) {
    const { teamsChannelId, mailTemplateId, messageContent } = readConfig(config);
    const nameOf = (id, known) => {
        const isPending = id !== null && names.isLoading && known[id] === undefined;

        return known[id] || translate(isPending
            ? 'muwa-teams-flow.description.loading'
            : 'muwa-teams-flow.description.missing');
    };

    return [
        ['muwa-teams-flow.channel', nameOf(teamsChannelId, names.channels)],
        ['muwa-teams-flow.mailTemplate', nameOf(mailTemplateId, names.templates)],
        ['muwa-teams-flow.messageContent', translate(CONTENT_LABELS[messageContent])],
    ].map(([key, value]) => `${escapeHtml(translate(key))}: ${escapeHtml(value)}`).join('<br>');
}
