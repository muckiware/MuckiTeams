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

use MuckiTeamsPlugin\Flow\SendTeamsMessageAction;

/**
 * Finds the flows which send to a Teams channel. The channel ID only exists in the JSON config of the
 * flow action, so no foreign key protects it.
 */
final readonly class ChannelUsageFinder
{
    public function __construct(private Connection $connection)
    {}

    /**
     * @return list<string> Names of active and inactive flows
     */
    public function findFlowNames(string $channelId): array
    {
        // JSON_EXTRACT fails for invalid JSON, so CASE has to check it first
        return $this->connection->fetchFirstColumn(
            'SELECT DISTINCT `flow`.`name`
            FROM `flow_sequence`
            INNER JOIN `flow` ON `flow`.`id` = `flow_sequence`.`flow_id`
            WHERE `flow_sequence`.`action_name` = :actionName
                AND CASE WHEN JSON_VALID(`flow_sequence`.`config`)
                    THEN JSON_UNQUOTE(JSON_EXTRACT(`flow_sequence`.`config`, \'$.teamsChannelId\'))
                END = :channelId
            ORDER BY `flow`.`name`',
            ['actionName' => SendTeamsMessageAction::ACTION_NAME, 'channelId' => $channelId]
        );
    }
}
