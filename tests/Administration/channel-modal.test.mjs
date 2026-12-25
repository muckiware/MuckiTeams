import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { registerHooks } from 'node:module';

registerHooks({
    // The administration build resolves imports without a file extension, Node does not
    resolve: (specifier, context, nextResolve) => nextResolve(
        specifier.endsWith('/channel-form') ? `${specifier}.js` : specifier,
        context,
    ),
    load: (url, context, nextLoad) => (url.endsWith('.twig')
        ? { format: 'module', source: 'export default "";', shortCircuit: true }
        : nextLoad(url, context)),
});

globalThis.Shopware = { Feature: { isActive: () => true } };

const MODULE = '../../src/Resources/app/administration/src/module/muwa-teams-channel/';
const { default: component } = await import(`${MODULE}component/muwa-teams-channel-modal/index.js`);

const LOCALES = ['de-DE', 'en-GB'];
const snippets = Object.fromEntries(LOCALES.map((locale) => [
    locale,
    JSON.parse(readFileSync(new URL(`${MODULE}snippet/${locale}.json`, import.meta.url), 'utf8')),
]));

function open(channel, locale = 'en-GB') {
    const vm = {
        channel,
        saved: [],
        emitted: [],
        muwaTeamsChannelApiService: { save: async (payload) => vm.saved.push(payload) },
        $tc: (key) => key.split('.').reduce((node, part) => node?.[part], snippets[locale]) ?? key,
        $emit: (name) => vm.emitted.push(name),
    };
    Object.assign(vm, component.data.call(vm));
    Object.entries(component.methods).forEach(([name, method]) => {
        vm[name] = method.bind(vm);
    });
    Object.entries(component.computed).forEach(([name, getter]) => {
        Object.defineProperty(vm, name, { get: () => getter.call(vm) });
    });

    return vm;
}

const existing = (status) => ({ id: 'a', name: 'Ops', status });

const TEXTS = {
    'de-DE': {
        stored: 'hinterlegt',
        keep: /gespeicherte URL zu behalten/,
        again: /nicht mehr gelesen werden.*neu ein/,
        unknown: /nicht geprüft werden/,
    },
    'en-GB': {
        stored: 'stored',
        keep: /keep the stored URL/,
        again: /can no longer be read.*again/,
        unknown: /could not be checked/,
    },
};

LOCALES.forEach((locale) => {
    const texts = TEXTS[locale];

    test(`new channel (${locale})`, () => {
        const vm = open(null, locale);

        assert.equal(vm.urlPlaceholder, '');
        assert.equal(vm.urlHint, snippets[locale]['muwa-teams-channel'].modal.urlHintCreate);
        assert.equal(vm.urlRequired, true);
    });
    test(`readable url can be kept (${locale})`, () => {
        const vm = open(existing('ok'), locale);

        assert.equal(vm.urlPlaceholder, texts.stored);
        assert.match(vm.urlHint, texts.keep);
        assert.equal(vm.urlRequired, false);
    });
    test(`unreadable url has to be entered again (${locale})`, () => {
        const vm = open(existing('unreadable'), locale);

        assert.equal(vm.urlPlaceholder, snippets[locale]['muwa-teams-channel'].status.unreadable);
        assert.match(vm.urlHint, texts.again);
        assert.doesNotMatch(vm.urlHint, texts.keep);
        assert.equal(vm.urlRequired, true);
    });
    [undefined, 'something_new'].forEach((status) => {
        test(`status ${status} does not claim a stored url (${locale})`, () => {
            const vm = open(existing(status), locale);

            assert.equal(vm.urlPlaceholder, '');
            assert.match(vm.urlHint, texts.unknown);
            assert.doesNotMatch(vm.urlHint, texts.keep);
            assert.equal(vm.urlRequired, false);
        });
    });
});

test('an unreadable channel is not saved without a new url', async () => {
    const vm = open(existing('unreadable'));
    vm.form.name = 'Ops 2';
    vm.form.webhookUrl = '  ';

    await vm.onSave();

    assert.deepEqual(vm.errorKeys, ['muwa-teams-channel.errors.urlRequired']);
    assert.deepEqual(vm.saved, []);
    assert.deepEqual(vm.emitted, []);
});
test('an unreadable channel is saved with a new url', async () => {
    const vm = open(existing('unreadable'));
    vm.form.webhookUrl = 'https://example.com/hook';

    await vm.onSave();

    assert.deepEqual(vm.saved, [{ id: 'a', name: 'Ops', webhookUrl: 'https://example.com/hook' }]);
    assert.deepEqual(vm.emitted, ['channel-saved']);
});
['ok', undefined].forEach((status) => {
    test(`a channel with status ${status} can be renamed without a url`, async () => {
        const vm = open(existing(status));
        vm.form.name = 'Ops 2';

        await vm.onSave();

        assert.deepEqual(vm.saved, [{ id: 'a', name: 'Ops 2' }]);
        assert.deepEqual(vm.emitted, ['channel-saved']);
    });
});
