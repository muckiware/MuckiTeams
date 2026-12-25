import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { registerHooks } from 'node:module';

registerHooks({
    load: (url, context, nextLoad) => (url.endsWith('.twig')
        ? { format: 'module', source: 'export default "";', shortCircuit: true }
        : nextLoad(url, context)),
});

class Criteria {
    constructor(page, limit) {
        Object.assign(this, { page, limit, ids: [] });
    }

    static sort(...args) {
        return args;
    }

    setIds(ids) {
        this.ids = ids;
    }

    addAssociation() {}

    addSorting() {}
}
class ShopwareError {
    constructor({ code }) {
        this.code = code;
    }
}

globalThis.Shopware = { Data: { Criteria }, Context: { api: {} }, Classes: { ShopwareError } };

const { default: component } = await import(
    '../../src/Resources/app/administration/src/module/sw-flow/component/sw-flow-teams-send-modal/index.js'
);

/** @param existing entity name => existing ids, or an error */
async function open(sequence, existing, can = () => true) {
    const vm = {
        sequence,
        emitted: [],
        requests: [],
        acl: { can },
        $emit(...args) {
            this.emitted.push(args);
        },
        repositoryFactory: {
            create: (entity) => ({
                searchIds: async ({ ids }) => {
                    vm.requests.push(entity);
                    if (existing[entity] instanceof Error) {
                        throw existing[entity];
                    }

                    return { data: existing[entity].filter((id) => ids.length === 0 || ids.includes(id)) };
                },
            }),
        },
        ...component.methods,
    };
    Object.assign(vm, component.data.call(vm));
    Object.entries(component.computed).forEach(([name, get]) => {
        Object.defineProperty(vm, name, { get });
    });
    await component.created.call(vm);

    return vm;
}

const EXISTING = { muwa_teams_channel: ['a', 'b'], mail_template: ['t'] };
const stored = () => ({
    id: 'seq', config: { teamsChannelId: 'a', mailTemplateId: 't', messageContent: 'subject_and_text', other: 1 },
});

test('stored values are shown and cancelling leaves the config unchanged', async () => {
    const sequence = stored();
    const vm = await open(sequence, EXISTING);
    assert.deepEqual(vm.form, { teamsChannelId: 'a', mailTemplateId: 't', messageContent: 'subject_and_text' });
    assert.equal(vm.isLoading, false);

    vm.form.teamsChannelId = 'b';
    vm.onClose();
    assert.deepEqual(sequence, stored());
    assert.deepEqual(vm.emitted, [['modal-close']]);
});
test('a new action is only saved with channel and template', async () => {
    const vm = await open({}, EXISTING);
    assert.equal(vm.channelError, null);

    vm.onSave();
    assert.deepEqual(vm.emitted, []);
    assert.ok(vm.channelError instanceof ShopwareError);
    assert.ok(vm.templateError instanceof ShopwareError);

    vm.form.teamsChannelId = 'a';
    vm.onFieldChange('teamsChannelId');
    assert.equal(vm.channelError, null);
    assert.ok(vm.templateError);

    vm.form.mailTemplateId = 't';
    vm.onSave();
    assert.deepEqual(vm.emitted, [['process-finish', {
        config: { teamsChannelId: 'a', mailTemplateId: 't', messageContent: 'subject' },
    }]]);
});
test('deleted channel and template become empty marked fields', async () => {
    const sequence = stored();
    const vm = await open(sequence, { muwa_teams_channel: ['b'], mail_template: [] });

    assert.equal(vm.form.teamsChannelId, null);
    assert.equal(vm.form.mailTemplateId, null);
    assert.ok(vm.channelError);
    assert.ok(vm.templateError);
    assert.equal(vm.showNoChannels, false);
    assert.deepEqual(sequence, stored());
});
test('failed checks keep the stored values', async () => {
    const vm = await open(stored(), { muwa_teams_channel: new Error('x'), mail_template: new Error('x') });

    assert.equal(vm.form.teamsChannelId, 'a');
    assert.equal(vm.form.mailTemplateId, 't');
    assert.equal(vm.showNoChannels, false);
    assert.equal(vm.isLoading, false);
});
test('entities that may not be read are not requested and keep their values', async () => {
    const vm = await open(stored(), { muwa_teams_channel: [], mail_template: [] }, () => false);

    assert.deepEqual(vm.requests, []);
    assert.equal(vm.form.teamsChannelId, 'a');
    assert.equal(vm.form.mailTemplateId, 't');
    assert.equal((await open({}, EXISTING, () => false)).showNoChannels, false);
});
test('names are never rendered as raw html', () => {
    const template = readFileSync(new URL(
        '../../src/Resources/app/administration/src/module/sw-flow/component/sw-flow-teams-send-modal/'
            + 'sw-flow-teams-send-modal.html.twig',
        import.meta.url,
    ), 'utf8');
    const selects = template.match(/<sw-entity-single-select[\s\S]*?<\/sw-entity-single-select>/g) ?? [];

    // The default result slot of the core uses sw-highlight-text, which sets innerHTML
    assert.equal((template.match(/<sw-entity-single-select/g) ?? []).length, 2);
    assert.equal(selects.length, 2);
    selects.forEach((select) => assert.ok(select.includes('#result-label-property=')));
    assert.doesNotMatch(template, /<sw-highlight-text|v-html/);
});
test('missing channels are pointed out', async () => {
    const vm = await open({}, { muwa_teams_channel: [], mail_template: ['t'] });
    assert.equal(vm.showNoChannels, true);

    // created in another tab and selected here
    vm.form.teamsChannelId = 'a';
    assert.equal(vm.showNoChannels, false);
});
test('saving waits for the checks', () => {
    const vm = { ...component.methods, isLoading: true, emitted: 0, $emit() { this.emitted += 1; } };
    vm.onSave();
    assert.equal(vm.emitted, 0);
});
