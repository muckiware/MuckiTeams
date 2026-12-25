import test from 'node:test';
import assert from 'node:assert/strict';

class Criteria {
    constructor(page, limit) {
        Object.assign(this, { page, limit, ids: [], associations: [] });
    }

    setIds(ids) {
        this.ids = ids;
    }

    addAssociation(name) {
        this.associations.push(name);
    }
}

globalThis.Shopware = { Data: { Criteria }, Context: { api: {} } };

const { default: component } = await import(
    '../../src/Resources/app/administration/src/module/sw-flow/extension/sw-flow-sequence-action/index.js'
);

const NAMES = {
    muwa_teams_channel: (id) => ({ id, name: `channel ${id}` }),
    mail_template: (id) => ({ id, translated: { description: `template ${id}` } }),
};
const teams = (channelId, templateId) => ({
    id: 'seq', actionName: 'action.teams.send', config: { teamsChannelId: channelId, mailTemplateId: templateId },
});
const flush = () => new Promise((resolve) => { setImmediate(resolve); });

function create(sequence, { search = null, can = () => true } = {}) {
    const calls = [];
    const vm = {
        ...component.data(),
        ...component.methods,
        sequence,
        calls,
        superCalls: [],
        acl: { can },
        $tc: (key) => key,
        $super(...args) {
            this.superCalls.push(args);
            return 'core';
        },
        repositoryFactory: {
            create: (entity) => ({
                search: (criteria) => {
                    calls.push({ entity, ids: criteria.ids });
                    return search
                        ? search(entity, criteria)
                        : Promise.resolve(criteria.ids.map((id) => NAMES[entity](id)));
                },
            }),
        },
        change(next) {
            this.sequence = next;
            component.watch.sequence.call(this);
        },
    };
    component.created.call(vm);

    return vm;
}

test('other actions are left to the core with the original arguments', () => {
    const vm = create({});
    const mail = { actionName: 'action.mail.send' };

    assert.equal(vm.getActionDescriptions(mail, 'extra'), 'core');
    assert.deepEqual(vm.superCalls, [['getActionDescriptions', mail, 'extra']]);
    assert.equal(vm.getActionDescriptions({}), 'core');
    assert.deepEqual(vm.calls, []);
});
test('names are loaded with one request per entity', async () => {
    const vm = create({ one: teams('a', 't'), two: teams('b', 't') });
    await flush();

    assert.deepEqual(vm.calls, [
        { entity: 'muwa_teams_channel', ids: ['a', 'b'] },
        { entity: 'mail_template', ids: ['t'] },
    ]);
    const html = vm.getActionDescriptions(teams('b', 't'));
    assert.ok(html.includes('channel b'));
    assert.ok(html.includes('template t'));
    assert.deepEqual(vm.superCalls, []);
});
test('known and deleted ids are not requested again', async () => {
    const vm = create(teams('a', 'gone'), {
        search: (entity, { ids }) => Promise.resolve(entity === 'mail_template' ? [] : ids.map(NAMES[entity])),
    });
    await flush();
    vm.change(teams('a', 'gone'));
    await flush();

    assert.equal(vm.calls.length, 2);
    assert.ok(vm.getActionDescriptions(teams('a', 'gone')).includes('muwa-teams-flow.description.missing'));
});
test('a new object with the same ids does not start a second request', async () => {
    const vm = create(teams('a', 't'));
    vm.change(teams('a', 't'));
    await flush();

    assert.equal(vm.calls.length, 2);
    assert.ok(vm.getActionDescriptions(teams('a', 't')).includes('channel a'));
});
test('results of an outdated sequence are ignored', async () => {
    const resolvers = [];
    const vm = create(teams('a', null), {
        search: () => new Promise((resolve) => { resolvers.push(resolve); }),
    });
    vm.change(teams('b', null));
    resolvers[0]([{ id: 'a', name: 'late' }]);
    await flush();
    assert.deepEqual(vm.muwaTeamsNames.channels, {});
    assert.ok(vm.getActionDescriptions(teams('b', null)).includes('muwa-teams-flow.description.loading'));

    resolvers[1]([{ id: 'b', name: 'current' }]);
    await flush();
    assert.deepEqual(vm.muwaTeamsNames.channels, { b: 'current' });
});
test('results after unmount are ignored', async () => {
    const vm = create(teams('a', 't'));
    component.beforeUnmount.call(vm);
    await flush();

    assert.deepEqual(vm.muwaTeamsNames, { channels: {}, templates: {} });
});
test('a failing request leaves the other names intact', async () => {
    const vm = create(teams('a', 't'), {
        search: (entity, { ids }) => (entity === 'mail_template'
            ? Promise.reject(new Error('failed'))
            : Promise.resolve(ids.map(NAMES[entity]))),
    });
    await flush();

    const html = vm.getActionDescriptions(teams('a', 't'));
    assert.ok(html.includes('channel a'));
    assert.ok(html.includes('muwa-teams-flow.description.missing'));
});
test('ids of a failed request are requested again after the next change', async () => {
    let isFailing = true;
    const vm = create(teams('a', 't'), {
        search: (entity, { ids }) => (isFailing && entity === 'mail_template'
            ? Promise.reject(new Error('failed'))
            : Promise.resolve(ids.map(NAMES[entity]))),
    });
    await flush();
    assert.equal(vm.calls.length, 2);

    isFailing = false;
    vm.change(teams('a', 't'));
    await flush();

    assert.deepEqual(vm.calls.slice(2), [{ entity: 'mail_template', ids: ['t'] }]);
    assert.ok(vm.getActionDescriptions(teams('a', 't')).includes('template t'));
});
test('without the privilege nothing is requested', async () => {
    const vm = create(teams('a', 't'), { can: (privilege) => privilege !== 'muwa_teams_channel:read' });
    await flush();

    assert.deepEqual(vm.calls.map(({ entity }) => entity), ['mail_template']);
    assert.ok(vm.getActionDescriptions(teams('a', 't')).includes('muwa-teams-flow.description.missing'));
});
