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
namespace MuckiTeamsPlugin\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Result of the last delivery attempt per channel, written by the plugin, shown in the channel list.
 */
final class Migration1798200000AddDeliveryStatus extends MigrationStep
{
    private const COLUMNS = [
        'last_delivery_status' => 'VARCHAR(16) NULL',
        'last_delivery_reason' => 'VARCHAR(32) NULL',
        'last_delivery_http_status' => 'INT NULL',
        'last_delivery_at' => 'DATETIME(3) NULL',
        'last_success_at' => 'DATETIME(3) NULL',
    ];

    public function getCreationTimestamp(): int
    {
        return 1798200000;
    }

    public function update(Connection $connection): void
    {
        foreach (self::COLUMNS as $column => $type) {
            if ($this->hasColumn($connection, $column)) {
                continue;
            }

            $connection->executeStatement(
                sprintf('ALTER TABLE `muwa_teams_channel` ADD COLUMN `%s` %s', $column, $type)
            );
        }
    }

    private function hasColumn(Connection $connection, string $column): bool
    {
        return (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column',
            ['table' => 'muwa_teams_channel', 'column' => $column]
        ) > 0;
    }
}
