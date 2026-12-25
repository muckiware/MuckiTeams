import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    buildSavePayload,
    channelStatusKey,
    describeDelivery,
    describeError,
    describeTestResult,
    formErrorKeys,
    snippetKeys,
    validateForm,
} from '../../src/Resources/app/administration/src/module/muwa-teams-channel/helper/channel-form.js';

const MODULE = '../../src/Resources/app/administration/src/module/muwa-teams-channel/';
const error = (code, extra = {}) => ({ response: { data: { errors: [{ code, ...extra }] } } });

test('empty url of an existing channel is not sent', () => {
    assert.deepEqual(buildSavePayload({ id: 'a', name: ' Ops ', webhookUrl: '' }), { id: 'a', name: 'Ops' });
});
test('blank and missing urls are not sent', () => {
    assert.deepEqual(buildSavePayload({ id: 'a', name: 'Ops', webhookUrl: '  ' }), { id: 'a', name: 'Ops' });
    assert.deepEqual(buildSavePayload({ id: 'a', name: 'Ops', webhookUrl: null }), { id: 'a', name: 'Ops' });
});
test('new channel is sent without an id and with a trimmed url', () => {
    assert.deepEqual(
        buildSavePayload({ id: null, name: 'Ops', webhookUrl: ' https://example.com/hook ' }),
        { name: 'Ops', webhookUrl: 'https://example.com/hook' },
    );
});

test('new channel needs name and url', () => {
    assert.deepEqual(validateForm({ id: null, name: '', webhookUrl: '' }), ['name', 'webhookUrl']);
});
test('existing channel needs only a name', () => {
    assert.deepEqual(validateForm({ id: 'a', name: 'Ops', webhookUrl: '' }), []);
});
test('unreadable url has to be entered again', () => {
    const form = { id: 'a', name: 'Ops', webhookUrl: ' ', status: 'unreadable' };

    assert.deepEqual(validateForm(form), ['webhookUrl']);
    assert.deepEqual(validateForm({ ...form, webhookUrl: 'https://example.com/hook' }), []);
    assert.deepEqual(validateForm({ ...form, status: 'ok' }), []);
    assert.deepEqual(validateForm({ ...form, status: undefined }), []);
});
test('blank and missing values count as empty', () => {
    assert.deepEqual(validateForm({ id: null, name: '  ', webhookUrl: null }), ['name', 'webhookUrl']);
    assert.deepEqual(validateForm({ id: 'a', name: null, webhookUrl: undefined }), ['name']);
});
test('name has at most 255 characters', () => {
    assert.deepEqual(validateForm({ id: 'a', name: 'ä'.repeat(255), webhookUrl: '' }), []);
    assert.deepEqual(validateForm({ id: 'a', name: 'ä'.repeat(256), webhookUrl: '' }), ['name']);
});
test('form errors have the same texts as the server errors', () => {
    assert.deepEqual(formErrorKeys({ id: null, name: '', webhookUrl: '' }), [
        'muwa-teams-channel.errors.nameRequired',
        'muwa-teams-channel.errors.urlRequired',
    ]);
    assert.deepEqual(formErrorKeys({ id: 'a', name: 'x'.repeat(256), webhookUrl: '' }), [
        'muwa-teams-channel.errors.nameInvalid',
    ]);
});

test('every error code of the server has its own text', () => {
    const expected = {
        MUWA_TEAMS_NAME_REQUIRED: 'nameRequired',
        MUWA_TEAMS_NAME_TAKEN: 'nameTaken',
        MUWA_TEAMS_NAME_INVALID: 'nameInvalid',
        MUWA_TEAMS_URL_REQUIRED: 'urlRequired',
        MUWA_TEAMS_URL_INVALID: 'urlInvalid',
        MUWA_TEAMS_CHANNEL_NOT_FOUND: 'channelNotFound',
        MUWA_TEAMS_CHANNEL_IN_USE: 'channelInUse',
        MUWA_MISSING_PRIVILEGE: 'missingPrivilege',
        FRAMEWORK__MISSING_PRIVILEGE_ERROR: 'missingPrivilege',
        FRAMEWORK__RESOURCE_NOT_FOUND: 'channelNotFound',
    };
    Object.entries(expected).forEach(([code, key]) => {
        assert.equal(describeError(error(code)).key, `muwa-teams-channel.errors.${key}`, code);
    });
});
test('unknown errors have a general text and never expose the exception', () => {
    const general = { key: 'muwa-teams-channel.errors.general', flowNames: '' };
    const axiosError = { message: 'Network Error', config: { data: '{"webhookUrl":"https://example.com/hook"}' } };

    [error('OTHER'), error('constructor'), axiosError, new TypeError('x'), {}, null, undefined].forEach((exception) => {
        assert.deepEqual(describeError(exception), general);
    });
});
test('a channel in use names the flows', () => {
    const exception = error('MUWA_TEAMS_CHANNEL_IN_USE', {
        meta: { parameters: { '{{ flows }}': '"A", "<b>B</b>"', '{{ channelId }}': 'a' } },
    });

    assert.deepEqual(describeError(exception), {
        key: 'muwa-teams-channel.errors.channelInUse',
        flowNames: '"A", "<b>B</b>"',
    });
});

test('test result of an accepted message', () => {
    assert.deepEqual(describeTestResult({ success: true, reason: 'ok', httpStatus: 202 }), {
        success: true,
        key: 'muwa-teams-channel.test.ok',
        params: { status: '202' },
    });
});
test('every reason of a failed test has its own text', () => {
    const expected = {
        throttled: 'throttled',
        http_error: 'httpError',
        network_error: 'networkError',
        url_unreadable: 'urlUnreadable',
        something_new: 'general',
        toString: 'general',
    };
    Object.entries(expected).forEach(([reason, key]) => {
        assert.deepEqual(describeTestResult({ success: false, reason, httpStatus: null }), {
            success: false,
            key: `muwa-teams-channel.test.${key}`,
            params: { status: '–' },
        });
    });
    assert.equal(describeTestResult(undefined).key, 'muwa-teams-channel.test.general');
});
test('a failed test is never reported as ok', () => {
    assert.equal(describeTestResult({ success: false, reason: 'ok' }).key, 'muwa-teams-channel.test.general');
});

test('channel status', () => {
    assert.equal(channelStatusKey('ok'), 'muwa-teams-channel.status.ok');
    assert.equal(channelStatusKey('unreadable'), 'muwa-teams-channel.status.unreadable');
    assert.equal(channelStatusKey(undefined), 'muwa-teams-channel.status.unknown');
});

const delivery = (lastDeliveryStatus, lastDeliveryReason, lastDeliveryHttpStatus = null) => ({
    lastDeliveryStatus, lastDeliveryReason, lastDeliveryHttpStatus,
});

test('channel without a delivery', () => {
    assert.deepEqual(describeDelivery(delivery(null, null)), {
        key: 'muwa-teams-channel.delivery.none', variant: 'neutral', params: { status: '–' },
    });
    assert.equal(describeDelivery(undefined).key, 'muwa-teams-channel.delivery.none');
});
test('accepted delivery', () => {
    assert.deepEqual(describeDelivery(delivery('accepted', 'ok', 202)), {
        key: 'muwa-teams-channel.delivery.accepted', variant: 'success', params: { status: '202' },
    });
});
test('deliveries that are retried', () => {
    assert.equal(describeDelivery(delivery('retry', 'throttled', 429)).key, 'muwa-teams-channel.delivery.throttled');
    assert.equal(describeDelivery(delivery('retry', 'http_error', 503)).key, 'muwa-teams-channel.delivery.retry');
    assert.equal(describeDelivery(delivery('retry', 'network_error')).variant, 'warning');
});
test('failed deliveries name the likely cause', () => {
    const expected = [
        [delivery('failed', 'http_error', 404), 'workflowMissing'],
        [delivery('failed', 'http_error', 401), 'accessDenied'],
        [delivery('failed', 'http_error', 403), 'accessDenied'],
        [delivery('failed', 'url_unreadable'), 'urlUnreadable'],
        [delivery('failed', 'network_error'), 'networkError'],
        [delivery('failed', 'http_error', 400), 'failed'],
        [delivery('failed', 'channel_missing'), 'failed'],
    ];
    expected.forEach(([channel, key]) => {
        const result = describeDelivery(channel);
        assert.equal(result.key, `muwa-teams-channel.delivery.${key}`);
        assert.equal(result.variant, 'danger');
    });
});
test('an unknown status is never shown as accepted', () => {
    assert.equal(describeDelivery(delivery('something_new', 'ok', 200)).key, 'muwa-teams-channel.delivery.none');
});

['de-DE', 'en-GB'].forEach((locale) => {
    test(`every text used by the helper exists in ${locale}`, () => {
        const snippets = JSON.parse(readFileSync(new URL(`${MODULE}snippet/${locale}.json`, import.meta.url), 'utf8'));
        const keys = snippetKeys();

        assert.ok(keys.length > 10);
        keys.forEach((key) => {
            const text = key.split('.').reduce((node, part) => node?.[part], snippets);
            assert.equal(typeof text, 'string', key);
        });
    });
});
