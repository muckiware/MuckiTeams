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
namespace MuckiTeamsPlugin\tests\Unit\Channel;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Uuid\Uuid;

use MuckiTeamsPlugin\Channel\DeliveryRecorder;
use MuckiTeamsPlugin\Delivery\DeliveryResult;
use MuckiTeamsPlugin\Delivery\DeliveryStatus;

final class DeliveryRecorderTest extends TestCase
{
    private const NOW = '2026-12-25 10:30:00.000';

    /** @var list<array{sql: string, params: array<string, mixed>}> */
    private array $statements = [];

    private ?\Throwable $error = null;

    public function testAcceptedDeliveryIsAlsoTheLastSuccess(): void
    {
        $id = Uuid::randomHex();

        self::assertTrue($this->record($id, new DeliveryResult(DeliveryStatus::Accepted, 202, DeliveryResult::REASON_OK)));

        self::assertCount(1, $this->statements);
        self::assertSame([
            'status' => 'accepted',
            'reason' => 'ok',
            'httpStatus' => 202,
            'now' => self::NOW,
            'id' => Uuid::fromHexToBytes($id),
        ], $this->statements[0]['params']);
        self::assertStringContainsString('`last_success_at` = :now', $this->statements[0]['sql']);
        self::assertStringNotContainsString('updated_at', $this->statements[0]['sql']);
    }

    public function testFailedDeliveryKeepsTheLastSuccess(): void
    {
        $this->record(Uuid::randomHex(), new DeliveryResult(DeliveryStatus::Failed, 404, DeliveryResult::REASON_HTTP_ERROR));

        self::assertSame('failed', $this->statements[0]['params']['status']);
        self::assertSame(404, $this->statements[0]['params']['httpStatus']);
        self::assertStringContainsString('`last_success_at` = `last_success_at`', $this->statements[0]['sql']);
    }

    public function testInvalidIdIsNotWritten(): void
    {
        self::assertFalse($this->record('not-an-id', new DeliveryResult(DeliveryStatus::Accepted, 200, 'ok')));
        self::assertSame([], $this->statements);
    }

    public function testDatabaseErrorIsReportedAsFalse(): void
    {
        $this->error = new \RuntimeException('database gone');

        self::assertFalse($this->record(Uuid::randomHex(), new DeliveryResult(DeliveryStatus::Accepted, 200, 'ok')));
    }

    private function record(string $id, DeliveryResult $result): bool
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $params): int {
            if ($this->error !== null) {
                throw $this->error;
            }
            $this->statements[] = ['sql' => $sql, 'params' => $params];

            return 1;
        });

        return (new DeliveryRecorder($connection))->record($id, $result, new \DateTimeImmutable(self::NOW));
    }
}
