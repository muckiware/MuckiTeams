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

use MuckiTeamsPlugin\Channel\ChannelUsageFinder;

/**
 * The query itself runs in the integration test.
 */
final class ChannelUsageFinderTest extends TestCase
{
    public function testValuesAreBoundAsParameters(): void
    {
        $channelId = Uuid::randomHex();
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('fetchFirstColumn')
            ->with(
                self::logicalNot(self::stringContains($channelId)),
                ['actionName' => 'action.teams.send', 'channelId' => $channelId]
            )
            ->willReturn(['Backup failed', 'Order placed']);

        self::assertSame(
            ['Backup failed', 'Order placed'],
            (new ChannelUsageFinder($connection))->findFlowNames($channelId)
        );
    }
}
