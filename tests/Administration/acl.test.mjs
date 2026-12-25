import test from 'node:test';
import assert from 'node:assert/strict';

const ACL = '../../src/Resources/app/administration/src/module/muwa-teams-channel/acl/index.js';
const entries = [];

globalThis.Shopware = {
    Service: () => ({ addPrivilegeMappingEntry: (entry) => entries.push(entry) }),
};
await import(ACL);

const byKey = (key) => entries.filter((entry) => entry.key === key);

test('channel roles', () => {
    const [mapping] = byKey('muwa_teams_channel');

    assert.equal(mapping.category, 'permissions');
    assert.deepEqual(Object.keys(mapping.roles), ['viewer', 'editor', 'creator', 'deleter']);
    assert.deepEqual(mapping.roles.viewer.privileges, ['muwa_teams_channel:read']);
    assert.deepEqual(mapping.roles.editor.privileges, ['muwa_teams_channel:update']);
    assert.deepEqual(mapping.roles.creator.privileges, ['muwa_teams_channel:create']);
    assert.deepEqual(mapping.roles.deleter.privileges, ['muwa_teams_channel:delete']);
});

test('creating includes the update privilege which the save route needs', () => {
    const [mapping] = byKey('muwa_teams_channel');

    assert.deepEqual(mapping.roles.creator.dependencies, ['muwa_teams_channel.viewer', 'muwa_teams_channel.editor']);
});

// The privileges service merges by category and key: only the additional privilege may be registered here.
test('flow viewers get read access to channels in addition to the core mapping', () => {
    assert.deepEqual(byKey('flow'), [{
        category: 'permissions',
        parent: 'settings',
        key: 'flow',
        roles: { viewer: { privileges: ['muwa_teams_channel:read'], dependencies: [] } },
    }]);
});
