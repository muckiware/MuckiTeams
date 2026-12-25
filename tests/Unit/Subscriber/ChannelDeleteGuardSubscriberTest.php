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
namespace MuckiTeamsPlugin\tests\Unit\Subscriber;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\DeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\Uuid\Uuid;

use MuckiTeamsPlugin\Channel\ChannelUsageFinder;
use MuckiTeamsPlugin\Subscriber\ChannelDeleteGuardSubscriber;

final class ChannelDeleteGuardSubscriberTest extends TestCase
{
    /** @var array<string, list<string>> flow names by channel ID */
    private array $usages = [];

    public function testListensToEveryWrite(): void
    {
        self::assertSame(
            [PreWriteValidationEvent::class => 'onPreWriteValidation'],
            ChannelDeleteGuardSubscriber::getSubscribedEvents()
        );
    }

    public function testUsedChannelsAreReportedWithTheirFlows(): void
    {
        [$first, $free, $second] = [Uuid::randomHex(), Uuid::randomHex(), Uuid::randomHex()];
        $this->usages = [$first => ['Backup failed', 'Order placed'], $second => ['New customer']];

        $errors = $this->errorsFor($this->delete($first), $this->delete($free), $this->delete($second));

        self::assertSame(['MUWA_TEAMS_CHANNEL_IN_USE', 'MUWA_TEAMS_CHANNEL_IN_USE'], array_column($errors, 'code'));
        self::assertStringContainsString('"Backup failed", "Order placed"', $errors[0]['detail']);
        self::assertStringContainsString('"New customer"', $errors[1]['detail']);
        self::assertSame(['400', '400'], array_column($errors, 'status'));
        self::assertSame($first, $errors[0]['meta']['parameters']['{{ channelId }}']);
        self::assertSame($second, $errors[1]['meta']['parameters']['{{ channelId }}']);
    }

    public function testUnusedChannelCanBeDeleted(): void
    {
        self::assertSame([], $this->errorsFor($this->delete(Uuid::randomHex())));
    }

    public function testOnlyDeletedChannelsAreChecked(): void
    {
        $id = Uuid::randomHex();
        $this->usages = [$id => ['Backup failed']];

        self::assertSame([], $this->errorsFor(
            $this->command(UpdateCommand::class, 'muwa_teams_channel', $id),
            $this->command(DeleteCommand::class, 'flow', $id)
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function errorsFor(WriteCommand ...$commands): array
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(
            fn (string $sql, array $params): array => $this->usages[$params['channelId']] ?? []
        );
        $event = new PreWriteValidationEvent(
            WriteContext::createFromContext(Context::createDefaultContext()),
            array_values($commands)
        );

        (new ChannelDeleteGuardSubscriber(new ChannelUsageFinder($connection)))->onPreWriteValidation($event);

        return iterator_to_array($event->getExceptions()->getErrors(), false);
    }

    private function delete(string $id): WriteCommand
    {
        return $this->command(DeleteCommand::class, 'muwa_teams_channel', $id);
    }

    /**
     * @param class-string<WriteCommand> $class
     */
    private function command(string $class, string $entity, string $id): WriteCommand
    {
        $command = $this->createStub($class);
        $command->method('getEntityName')->willReturn($entity);
        $command->method('getPrimaryKey')->willReturn(['id' => Uuid::fromHexToBytes($id)]);

        return $command;
    }
}
