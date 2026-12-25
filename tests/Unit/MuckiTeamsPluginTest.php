<?php declare(strict_types=1);
/**
 * MuckiTeamsPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiTeams
 * @copyright  Copyright (c) 2026 by Muckiware
 * @license    MIT
 * @author     Muckiware
 *
 */
namespace MuckiTeamsPlugin\tests\Unit;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Acl\Role\AclRoleDefinition;
use Shopware\Core\Framework\Api\Acl\Role\AclRoleEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityLoadedEvent;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;
use Shopware\Core\Framework\Plugin\KernelPluginCollection;
use Shopware\Core\Framework\Plugin\Subscriber\PluginAclPrivilegesSubscriber;
use Symfony\Component\DependencyInjection\Container;

use MuckiTeamsPlugin\MuckiTeamsPlugin;

final class MuckiTeamsPluginTest extends TestCase
{
    public function testFlowViewersCanReadChannels(): void
    {
        self::assertSame(
            ['flow.viewer' => ['muwa_teams_channel' => 'muwa_teams_channel:read']],
            (new MuckiTeamsPlugin(true, ''))->enrichPrivileges()
        );
    }

    /**
     * The core merges the privileges of all plugins by key, so a numeric key would replace the one of another plugin.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testPrivilegesOfOtherPluginsAreKept(bool $otherPluginFirst): void
    {
        $plugins = [$this->otherPlugin(), new MuckiTeamsPlugin(true, '')];
        $role = new AclRoleEntity();
        $role->setUniqueIdentifier('role');
        $role->setPrivileges(['flow.viewer']);

        (new PluginAclPrivilegesSubscriber(new KernelPluginCollection($otherPluginFirst ? $plugins : array_reverse($plugins))))
            ->onAclRoleLoaded(new EntityLoadedEvent(new AclRoleDefinition(), [$role], Context::createDefaultContext()));

        $privileges = $role->getPrivileges();
        // The API and JSON need a list
        self::assertTrue(array_is_list($privileges));
        self::assertEqualsCanonicalizing(['flow.viewer', 'x:read', 'muwa_teams_channel:read'], $privileges);
    }

    public function testActivationExtendsStoredRoles(): void
    {
        $this->pluginExpectingOneRoleUpdate()->activate($this->createStub(ActivateContext::class));
    }

    public function testUpdateExtendsStoredRoles(): void
    {
        $this->pluginExpectingOneRoleUpdate()->update($this->createStub(UpdateContext::class));
    }

    private function otherPlugin(): Plugin
    {
        return new class(true, '') extends Plugin {
            public function enrichPrivileges(): array
            {
                return ['flow.viewer' => ['x:read']];
            }
        };
    }

    private function pluginExpectingOneRoleUpdate(): MuckiTeamsPlugin
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([['id' => 'role', 'privileges' => '["flow.viewer"]']]);
        $connection->expects(self::once())->method('update')->with('acl_role', self::anything(), ['id' => 'role']);

        $container = new Container();
        $container->set(Connection::class, $connection);
        $plugin = new MuckiTeamsPlugin(true, '');
        $plugin->setContainer($container);

        return $plugin;
    }
}
