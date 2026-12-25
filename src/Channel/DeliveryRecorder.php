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
namespace MuckiTeamsPlugin\Channel;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

use MuckiTeamsPlugin\Core\Content\TeamsChannel\TeamsChannelDefinition;
use MuckiTeamsPlugin\Delivery\DeliveryResult;
use MuckiTeamsPlugin\Delivery\DeliveryStatus;

/**
 * Stores the result of the last delivery attempt at the channel. Plain SQL on purpose: the DAL would touch
 * updated_at, which the list shows as the date of the last change by a user.
 */
final readonly class DeliveryRecorder
{
    public function __construct(
        private Connection $connection
    )
    {}

    /**
     * @return bool false if the result could not be stored; the caller reports it
     */
    public function record(string $channelId, DeliveryResult $result, ?\DateTimeImmutable $now = null): bool
    {
        if (!Uuid::isValid($channelId)) {
            return false;
        }

        $now = ($now ?? new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $successAt = $result->status === DeliveryStatus::Accepted ? ':now' : '`last_success_at`';

        try {
            $this->connection->executeStatement(
                'UPDATE `' . TeamsChannelDefinition::ENTITY_NAME . '`
                 SET `last_delivery_status` = :status, `last_delivery_reason` = :reason,
                     `last_delivery_http_status` = :httpStatus, `last_delivery_at` = :now,
                     `last_success_at` = ' . $successAt . '
                 WHERE `id` = :id',
                [
                    'status' => $result->status->value,
                    'reason' => $result->reason,
                    'httpStatus' => $result->httpStatus,
                    'now' => $now,
                    'id' => Uuid::fromHexToBytes($channelId),
                ]
            );
        } catch (\Throwable) {
            return false;
        }

        return true;
    }
}
