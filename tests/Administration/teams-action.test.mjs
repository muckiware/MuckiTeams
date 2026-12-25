import test from 'node:test';
import assert from 'node:assert/strict';
import {
    ACTION_NAME,
    collectNameIds,
    describe,
    readConfig,
    templateName,
    validateConfig,
} from '../../src/Resources/app/administration/src/module/sw-flow/helper/teams-action.js';

const t = (key) => key;
const action = (config, extra = {}) => ({ id: 'seq', actionName: ACTION_NAME, config, ...extra });

test('new action defaults to subject only', () => {
    assert.deepEqual(readConfig(undefined), { teamsChannelId: null, mailTemplateId: null, messageContent: 'subject' });
});
test('unknown content falls back to subject', () => {
    assert.equal(readConfig({ messageContent: 'foo' }).messageContent, 'subject');
});
test('config of null, an empty list and empty ids are read as a new action', () => {
    const empty = readConfig(undefined);

    assert.deepEqual(readConfig(null), empty);
    assert.deepEqual(readConfig([]), empty);
    assert.deepEqual(readConfig({ teamsChannelId: '', mailTemplateId: 5 }), empty);
});
test('stored config is read without unknown keys and without changing it', () => {
    const stored = Object.freeze({
        teamsChannelId: 'a', mailTemplateId: 'b', messageContent: 'subject_and_text', other: 1,
    });

    assert.deepEqual(readConfig(stored), {
        teamsChannelId: 'a', mailTemplateId: 'b', messageContent: 'subject_and_text',
    });
});
test('channel and template are required', () => {
    assert.deepEqual(validateConfig(readConfig({})), ['teamsChannelId', 'mailTemplateId']);
    assert.deepEqual(validateConfig(readConfig({ teamsChannelId: 'a' })), ['mailTemplateId']);
    assert.deepEqual(validateConfig(readConfig({ teamsChannelId: 'a', mailTemplateId: 'b' })), []);
});
test('description escapes names and marks missing ones', () => {
    const html = describe({ teamsChannelId: 'a', mailTemplateId: 'b', messageContent: 'subject' }, { channels: { a: '<b>Ops</b>' }, templates: {} }, t);
    assert.ok(html.includes('&lt;b&gt;Ops&lt;/b&gt;'));
    assert.ok(html.includes('muwa-teams-flow.description.missing'));
});
test('description escapes template names and translated texts', () => {
    const html = describe(
        { teamsChannelId: 'a', mailTemplateId: 'b' },
        { channels: { a: 'Ops' }, templates: { b: `"><img src=x onerror='x'>&` } },
        () => '<i>text</i>',
    );

    assert.ok(html.includes('&quot;&gt;&lt;img src=x onerror=&#39;x&#39;&gt;&amp;'));
    assert.equal(html.replaceAll('<br>', '').includes('<'), false);
});
test('description names the content', () => {
    const names = { channels: {}, templates: {} };

    assert.ok(describe({}, names, t).includes('muwa-teams-flow.content.subject'));
    assert.ok(describe({ messageContent: 'subject_and_text' }, names, t)
        .includes('muwa-teams-flow.content.subjectAndText'));
});
test('names are not reported as missing while they are loading', () => {
    const config = { teamsChannelId: 'a', mailTemplateId: null };
    const html = describe(config, { channels: {}, templates: {}, isLoading: true }, t);

    assert.ok(html.includes('muwa-teams-flow.channel: muwa-teams-flow.description.loading'));
    assert.ok(html.includes('muwa-teams-flow.mailTemplate: muwa-teams-flow.description.missing'));
});
test('ids are collected once, from teams actions only', () => {
    const group = {
        one: action({ teamsChannelId: 'b', mailTemplateId: 't' }, { id: 'one' }),
        two: action({ teamsChannelId: 'a', mailTemplateId: 't' }, { id: 'two' }),
        mail: { id: 'mail', actionName: 'action.mail.send', config: { mailTemplateId: 'x' } },
        empty: action(null, { id: 'empty' }),
    };

    assert.deepEqual(collectNameIds(group), { channels: ['a', 'b'], templates: ['t'] });
});
test('ids of a single sequence are collected', () => {
    assert.deepEqual(collectNameIds(action({ teamsChannelId: 'a', mailTemplateId: 't' })), {
        channels: ['a'], templates: ['t'],
    });
    assert.deepEqual(collectNameIds({ id: 'seq', actionName: '', config: {} }), { channels: [], templates: [] });
});
test('template name consists of description and type', () => {
    assert.equal(templateName({
        translated: { description: 'Backup' }, mailTemplateType: { translated: { name: 'Failed' } },
    }), 'Backup – Failed');
    assert.equal(templateName({ translated: { description: null }, mailTemplateType: { name: 'Failed' } }), 'Failed');
    assert.equal(templateName({ description: 'Backup' }), 'Backup');
});
