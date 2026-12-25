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
namespace MuckiTeamsPlugin\MessageQueue;

use Shopware\Core\Framework\MessageQueue\AsyncMessageInterface;

/**
 * One delivery attempt. It holds only the channel ID, because the webhook URL must not reach the queue.
 */
final readonly class SendTeamsMessage implements AsyncMessageInterface
{
    public function __construct(
        public string $channelId,
        public string $title,
        public string $text,
        public string $eventName,
        public int $attempt = 1
    )
    {}
}
