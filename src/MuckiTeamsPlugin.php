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
namespace MuckiTeamsPlugin;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;

use MuckiTeamsPlugin\Core\Content\TeamsChannel\TeamsChannelDefinition;
use MuckiTeamsPlugin\Flow\SendTeamsMessageAction;
use MuckiTeamsPlugin\Setup\FlowRolePrivileges;

final class MuckiTeamsPlugin extends Plugin
{
    public function activate(ActivateContext $activateContext): void
    {
        parent::activate($activateContext);

        $this->extendStoredFlowRoles();
    }

    public function update(UpdateContext $updateContext): void
    {
        parent::update($updateContext);

        $this->extendStoredFlowRoles();
    }

    public function uninstall(UninstallContext $uninstallContext): void
    {
        parent::uninstall($uninstallContext);

        if ($uninstallContext->keepUserData()) {
            return;
        }

        $connection = $this->connection();

        // Only the action itself: flows stay, and the other actions of a block are its siblings, not its children
        $connection->delete('flow_sequence', ['action_name' => SendTeamsMessageAction::ACTION_NAME]);
        (new FlowRolePrivileges($connection))->removeAll();
        $connection->executeStatement('DROP TABLE IF EXISTS `' . TeamsChannelDefinition::ENTITY_NAME . '`');

        $this->rebuildFlowPayloads();
    }

    /**
     * The flow builder lists the channels, so everyone who may see flows needs to read them.
     *
     * The core merges the privileges of all plugins with array_replace_recursive() before it turns them into a
     * list. The string key keeps this one from replacing a privilege of another plugin.
     *
     * @return array<string, array<string, string>>
     */
    // @phpstan-ignore method.childReturnType (the core only documents lists, but accepts every key)
    public function enrichPrivileges(): array
    {
        return [FlowRolePrivileges::FLOW_VIEWER => [TeamsChannelDefinition::ENTITY_NAME => FlowRolePrivileges::CHANNEL_READ]];
    }

    private function extendStoredFlowRoles(): void
    {
        (new FlowRolePrivileges($this->connection()))->grantChannelRead();
    }

    /**
     * Flows run from a serialized copy of their actions, which a change by SQL does not update.
     */
    private function rebuildFlowPayloads(): void
    {
        /** @var EntityIndexerRegistry $indexerRegistry */
        $indexerRegistry = $this->container->get(EntityIndexerRegistry::class);
        $indexerRegistry->sendIndexingMessage(['flow.indexer']);
    }

    /**
     * The plugin is inactive when it is uninstalled, so only public core services are available there.
     */
    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = $this->container->get(Connection::class);

        return $connection;
    }
}
