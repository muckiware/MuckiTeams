/**
 * Validation, payload and text selection of the Teams channel page. Pure ES module.
 */

const SNIPPET = 'muwa-teams-channel';

const GENERAL = 'general';

export const NAME_MAX_LENGTH = 255;

const ERRORS = new Map([
    ['MUWA_TEAMS_NAME_REQUIRED', 'nameRequired'],
    ['MUWA_TEAMS_NAME_TAKEN', 'nameTaken'],
    ['MUWA_TEAMS_NAME_INVALID', 'nameInvalid'],
    ['MUWA_TEAMS_URL_REQUIRED', 'urlRequired'],
    ['MUWA_TEAMS_URL_INVALID', 'urlInvalid'],
    ['MUWA_TEAMS_CHANNEL_NOT_FOUND', 'channelNotFound'],
    ['MUWA_TEAMS_CHANNEL_IN_USE', 'channelInUse'],
    ['MUWA_MISSING_PRIVILEGE', 'missingPrivilege'],
    ['FRAMEWORK__MISSING_PRIVILEGE_ERROR', 'missingPrivilege'],
    ['FRAMEWORK__RESOURCE_NOT_FOUND', 'channelNotFound'],
]);

const FAILED_TESTS = new Map([
    ['throttled', 'throttled'],
    ['http_error', 'httpError'],
    ['network_error', 'networkError'],
    ['url_unreadable', 'urlUnreadable'],
]);

const STATUSES = ['ok', 'unreadable'];

const URL_HINTS = new Map([
    ['ok', 'urlHintEdit'],
    ['unreadable', 'urlHintUnreadable'],
]);

/**
 * Failed deliveries with an own text, by HTTP status. Teams answers 404 when the workflow was deleted.
 */
const FAILED_DELIVERIES = new Map([
    [404, 'workflowMissing'],
    [401, 'accessDenied'],
    [403, 'accessDenied'],
]);

const FAILED_REASONS = new Map([
    ['url_unreadable', 'urlUnreadable'],
    ['network_error', 'networkError'],
]);

const DELIVERY_KEYS = ['none', 'accepted', 'throttled', 'retry', 'workflowMissing', 'accessDenied', 'urlUnreadable',
    'networkError', 'failed'];

const errorKey = (name) => `${SNIPPET}.errors.${name}`;
const testKey = (name) => `${SNIPPET}.test.${name}`;
const statusKey = (name) => `${SNIPPET}.status.${name}`;
const deliveryKey = (name) => `${SNIPPET}.delivery.${name}`;
const modalKey = (name) => `${SNIPPET}.modal.${name}`;
const trimmed = (value) => (value ?? '').trim();

/**
 * @typedef {{id: ?string, name: ?string, webhookUrl: ?string, status: (string|undefined)}} ChannelForm
 *     status is the one of the stored URL, undefined if it could not be loaded
 */

/**
 * An unreadable URL has to be entered again: saving only the name would look like a repair.
 *
 * @param {ChannelForm} form
 * @returns {boolean}
 */
export function isUrlRequired(form) {
    return !form.id || form.status === 'unreadable';
}

/**
 * Only a readable URL is called stored.
 *
 * @param {ChannelForm} form
 * @returns {{placeholder: ?string, hint: string}} snippet keys
 */
export function urlFieldKeys(form) {
    if (!form.id) {
        return { placeholder: null, hint: modalKey('urlHintCreate') };
    }

    return {
        placeholder: STATUSES.includes(form.status) ? statusKey(form.status) : null,
        hint: modalKey(URL_HINTS.get(form.status) ?? 'urlHintUnknown'),
    };
}

/**
 * An empty URL is left out: the server then keeps the stored one.
 *
 * @param {ChannelForm} form
 * @returns {{id: (string|undefined), name: string, webhookUrl: (string|undefined)}}
 */
export function buildSavePayload(form) {
    const webhookUrl = trimmed(form.webhookUrl);

    return {
        ...(form.id ? { id: form.id } : {}),
        name: trimmed(form.name),
        ...(webhookUrl ? { webhookUrl } : {}),
    };
}

/**
 * @param {ChannelForm} form
 * @returns {{field: string, error: string}[]}
 */
function findFormErrors(form) {
    const errors = [];
    const name = trimmed(form.name);

    if (name === '') {
        errors.push({ field: 'name', error: 'nameRequired' });
    } else if ([...name].length > NAME_MAX_LENGTH) {
        errors.push({ field: 'name', error: 'nameInvalid' });
    }

    if (isUrlRequired(form) && trimmed(form.webhookUrl) === '') {
        errors.push({ field: 'webhookUrl', error: 'urlRequired' });
    }

    return errors;
}

/**
 * @param {ChannelForm} form
 * @returns {string[]} names of the invalid fields
 */
export function validateForm(form) {
    return findFormErrors(form).map(({ field }) => field);
}

/**
 * @param {ChannelForm} form
 * @returns {string[]} snippet keys
 */
export function formErrorKeys(form) {
    return findFormErrors(form).map(({ error }) => errorKey(error));
}

/**
 * Reduces a failed request to a text. The exception itself must not be shown or logged: it contains the request.
 *
 * @param {*} exception
 * @returns {{key: string, flowNames: string}} flowNames is untrusted plain text, only set for a channel in use
 */
export function describeError(exception) {
    const error = exception?.response?.data?.errors?.[0];

    return {
        key: errorKey(ERRORS.get(error?.code) ?? GENERAL),
        flowNames: error?.meta?.parameters?.['{{ flows }}'] ?? '',
    };
}

/**
 * @param {?{success: boolean, reason: string, httpStatus: ?number}} result
 * @returns {{success: boolean, key: string, params: {status: string}}}
 */
export function describeTestResult(result) {
    const success = result?.success === true;

    return {
        success,
        key: testKey(success ? 'ok' : FAILED_TESTS.get(result?.reason) ?? GENERAL),
        params: { status: String(result?.httpStatus ?? '–') },
    };
}

/**
 * @param {string|undefined} status undefined if the status could not be loaded
 * @returns {string} snippet key
 */
export function channelStatusKey(status) {
    return statusKey(STATUSES.includes(status) ? status : 'unknown');
}

/**
 * @param {?string} reason
 * @param {?number} httpStatus
 * @returns {string}
 */
function failedDelivery(reason, httpStatus) {
    return FAILED_REASONS.get(reason) ?? FAILED_DELIVERIES.get(httpStatus) ?? 'failed';
}

/**
 * Text and colour of the last delivery attempt of a channel: a flow message or a test message.
 *
 * @param {?{lastDeliveryStatus: ?string, lastDeliveryReason: ?string, lastDeliveryHttpStatus: ?number}} channel
 * @returns {{key: string, variant: string, params: {status: string}}}
 */
export function describeDelivery(channel) {
    const status = channel?.lastDeliveryStatus;
    const reason = channel?.lastDeliveryReason;
    const httpStatus = channel?.lastDeliveryHttpStatus ?? null;
    const params = { status: String(httpStatus ?? '–') };

    if (status === 'accepted') {
        return { key: deliveryKey('accepted'), variant: 'success', params };
    }

    if (status === 'retry') {
        return { key: deliveryKey(reason === 'throttled' ? 'throttled' : 'retry'), variant: 'warning', params };
    }

    if (status === 'failed') {
        return { key: deliveryKey(failedDelivery(reason, httpStatus)), variant: 'danger', params };
    }

    return { key: deliveryKey('none'), variant: 'neutral', params };
}

/**
 * @returns {string[]} every snippet key this helper can return
 */
export function snippetKeys() {
    return [
        ...[...ERRORS.values(), GENERAL].map(errorKey),
        ...['ok', ...FAILED_TESTS.values(), GENERAL].map(testKey),
        ...[...STATUSES, 'unknown'].map(statusKey),
        ...['urlHintCreate', ...URL_HINTS.values(), 'urlHintUnknown'].map(modalKey),
        ...DELIVERY_KEYS.map(deliveryKey),
    ];
}
