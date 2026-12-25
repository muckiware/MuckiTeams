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
namespace MuckiTeamsPlugin\tests\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\MessageQueue\IterateEntityIndexerMessage;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\QueueTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Messenger\TraceableMessageBus;

use MuckiTeamsPlugin\Migration\Migration1798182000CreateTeamsChannel;
use MuckiTeamsPlugin\Migration\Migration1798200000AddDeliveryStatus;
use MuckiTeamsPlugin\MuckiTeamsPlugin;

/**
 * Without a transaction, because DROP TABLE commits it. Every test removes its rows and restores the table.
 */
final class UninstallTest extends TestCase
{
    use KernelTestBehaviour;
    use QueueTestBehaviour;

    private const TEAMS = 'action.teams.send';

    private const OTHER = 'action.other.send';

    private const NAME = 'MuckiTeams uninstall test';

    private const PRIVILEGES = ['flow.viewer', 'muwa_teams_channel:read', 'muwa_teams_channel.viewer', 'flow:read'];

    /** @var list<array<string, mixed>> */
    private array $storedChannels = [];

    #[Before]
    public function createData(): void
    {
        $this->storedChannels = $this->connection()->fetchAllAssociative('SELECT * FROM `muwa_teams_channel`');

        $this->connection()->insert('muwa_teams_channel', [
            'id' => Uuid::randomBytes(),
            'name' => self::NAME,
            'webhook_url' => 'v1:test',
            'created_at' => $this->now(),
        ]);
        $this->connection()->insert('acl_role', [
            'id' => Uuid::randomBytes(),
            'name' => self::NAME,
            'privileges' => json_encode(self::PRIVILEGES, JSON_THROW_ON_ERROR),
            'created_at' => $this->now(),
        ]);
    }

    #[After]
    public function restoreData(): void
    {
        $this->connection()->delete('flow', ['name' => self::NAME]);
        $this->connection()->delete('acl_role', ['name' => self::NAME]);

        (new Migration1798182000CreateTeamsChannel())->update($this->connection());
        (new Migration1798200000AddDeliveryStatus())->update($this->connection());
        $this->connection()->executeStatement('DELETE FROM `muwa_teams_channel`');
        foreach ($this->storedChannels as $channel) {
            $this->connection()->insert('muwa_teams_channel', $channel);
        }
    }

    public function testKeepUserDataChangesNothing(): void
    {
        $flowId = $this->createFlow();
        $this->addAction($flowId, self::TEAMS, 1);
        $this->index();

        $this->uninstall(true);

        self::assertTrue($this->tableExists());
        self::assertSame(1, (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM `muwa_teams_channel` WHERE `name` = :name',
            ['name' => self::NAME]
        ));
        self::assertSame([self::TEAMS], $this->actions($flowId));
        self::assertSame(self::PRIVILEGES, $this->privileges());
        self::assertSame(0, $this->dispatchedIndexerMessages());
    }

    public function testTableAndPrivilegesAreRemoved(): void
    {
        $this->uninstall(false);

        self::assertFalse($this->tableExists());
        self::assertSame(['flow.viewer', 'flow:read'], $this->privileges());
    }

    /**
     * Actions of the same block are siblings, so the ones after a removed action stay, like in the administration.
     */
    public function testOtherActionsOfTheFlowStay(): void
    {
        $flowId = $this->createFlow();
        $this->addAction($flowId, self::TEAMS, 1);
        $this->addAction($flowId, self::OTHER, 2);
        $conditionId = $this->addCondition($flowId);
        $this->addAction($flowId, self::OTHER, 1, $conditionId);
        $this->addAction($flowId, self::TEAMS, 2, $conditionId);
        $this->addAction($flowId, self::OTHER, 3, $conditionId);
        $this->index();
        self::assertStringContainsString(self::TEAMS, $this->payload($flowId));

        $this->uninstall(false);
        $this->runWorker();

        self::assertSame([self::OTHER, self::OTHER, self::OTHER], $this->actions($flowId));
        self::assertStringNotContainsString(self::TEAMS, $this->payload($flowId));
        self::assertSame(3, substr_count($this->payload($flowId), self::OTHER));
    }

    public function testFlowWithOnlyATeamsActionStays(): void
    {
        $flowId = $this->createFlow();
        $this->addAction($flowId, self::TEAMS, 1);
        $this->index();
        self::assertStringContainsString(self::TEAMS, $this->payload($flowId));

        $this->uninstall(false);
        $this->runWorker();

        self::assertSame([], $this->actions($flowId));
        self::assertStringNotContainsString(self::TEAMS, $this->payload($flowId));
        self::assertSame(['active' => 1, 'invalid' => 0], array_map(intval(...), $this->connection()->fetchAssociative(
            'SELECT `active`, `invalid` FROM `flow` WHERE `id` = :id',
            ['id' => $flowId]
        ) ?: []));
    }

    /**
     * Like the core calls it: with the public services only, and without the ones of the plugin, because
     * a plugin is inactive when it is uninstalled.
     */
    private function uninstall(bool $keepUserData): void
    {
        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturnCallback(static function (string $id): object {
            self::assertStringNotContainsStringIgnoringCase('muwa', $id);
            self::assertStringNotContainsString('MuckiTeamsPlugin', $id);

            return static::getKernel()->getContainer()->get($id);
        });
        $context = $this->createStub(UninstallContext::class);
        $context->method('keepUserData')->willReturn($keepUserData);

        $plugin = new MuckiTeamsPlugin(false, '');
        $plugin->setContainer($container);
        $plugin->uninstall($context);
    }

    private function createFlow(): string
    {
        $id = Uuid::randomBytes();
        $this->connection()->insert('flow', [
            'id' => $id,
            'name' => self::NAME,
            'event_name' => 'muwa_teams_test.uninstall',
            'active' => 1,
            'created_at' => $this->now(),
        ]);

        return $id;
    }

    private function addCondition(string $flowId): string
    {
        $id = Uuid::randomBytes();
        $this->connection()->insert('flow_sequence', [
            'id' => $id,
            'flow_id' => $flowId,
            'rule_id' => $this->connection()->fetchOne('SELECT `id` FROM `rule` LIMIT 1'),
            'display_group' => 2,
            'created_at' => $this->now(),
        ]);

        return $id;
    }

    private function addAction(string $flowId, string $name, int $position, ?string $parentId = null): void
    {
        $this->connection()->insert('flow_sequence', [
            'id' => Uuid::randomBytes(),
            'flow_id' => $flowId,
            'parent_id' => $parentId,
            'action_name' => $name,
            'config' => '{}',
            'position' => $position,
            'display_group' => $parentId === null ? 1 : 2,
            'true_case' => $parentId === null ? 0 : 1,
            'created_at' => $this->now(),
        ]);
    }

    /**
     * QueueTestBehaviour::getDispatchedMessageCount() only exists from Shopware 6.7 on.
     */
    private function dispatchedIndexerMessages(): int
    {
        $bus = static::getContainer()->get('messenger.bus.test_shopware');
        self::assertInstanceOf(TraceableMessageBus::class, $bus);

        $messages = array_filter(
            $bus->getDispatchedMessages(),
            static fn (array $dispatched): bool => $dispatched['message'] instanceof IterateEntityIndexerMessage
        );

        return \count($messages);
    }

    private function index(): void
    {
        static::getContainer()->get(EntityIndexerRegistry::class)->index(false, [], ['flow.indexer']);
    }

    /**
     * @return list<string>
     */
    private function actions(string $flowId): array
    {
        return $this->connection()->fetchFirstColumn(
            'SELECT `action_name` FROM `flow_sequence` WHERE `flow_id` = :id AND `action_name` IS NOT NULL',
            ['id' => $flowId]
        );
    }

    private function payload(string $flowId): string
    {
        return (string) $this->connection()->fetchOne('SELECT `payload` FROM `flow` WHERE `id` = :id', ['id' => $flowId]);
    }

    /**
     * @return array<mixed>
     */
    private function privileges(): array
    {
        return json_decode((string) $this->connection()->fetchOne(
            'SELECT `privileges` FROM `acl_role` WHERE `name` = :name',
            ['name' => self::NAME]
        ), true, 512, JSON_THROW_ON_ERROR);
    }

    private function tableExists(): bool
    {
        return $this->connection()->fetchOne('SHOW TABLES LIKE \'muwa_teams_channel\'') !== false;
    }

    private function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s.v');
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }
}
