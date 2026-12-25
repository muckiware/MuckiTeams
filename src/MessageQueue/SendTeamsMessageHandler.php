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

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

use MuckiTeamsPlugin\Channel\ChannelStore;
use MuckiTeamsPlugin\Channel\DeliveryRecorder;
use MuckiTeamsPlugin\Core\Content\TeamsChannel\TeamsChannelEntity;
use MuckiTeamsPlugin\Core\Defaults as PluginDefaults;
use MuckiTeamsPlugin\Core\LogText;
use MuckiTeamsPlugin\Delivery\DeliveryResult;
use MuckiTeamsPlugin\Delivery\DeliveryStatus;
use MuckiTeamsPlugin\Delivery\TeamsClient;
use MuckiTeamsPlugin\Exception\WebhookUrlUnreadableException;
use MuckiTeamsPlugin\Message\MessageText;

/**
 * Sends a queued message and schedules the retries itself, so Messenger must not see delivery failures.
 */
final class SendTeamsMessageHandler
{
    /**
     * Delay after the first, second, ... attempt. There is no further attempt after the last entry.
     */
    public const RETRY_DELAYS_SECONDS = [60, 300, 900, 3600];

    private const REASON_CHANNEL_MISSING = 'channel_missing';

    private const REASON_URL_UNREADABLE = 'url_unreadable';

    public function __construct(
        private readonly ChannelStore $channels,
        private readonly TeamsClient $client,
        private readonly DeliveryRecorder $recorder,
        private readonly MessageBusInterface $bus,
        protected LoggerInterface $logger
    )
    {}

    public function __invoke(SendTeamsMessage $message): void
    {
        $channel = $this->channels->get($message->channelId, Context::createDefaultContext());
        $result = $this->deliver($channel, $message);
        $details = $this->describe($channel, $message, $result);
        if ($channel !== null && !$this->recorder->record($channel->getId(), $result)) {
            $this->logger->warning('Teams delivery status not stored: ' . $details, PluginDefaults::DEFAULT_LOGGER_CONFIG);
        }

        if ($result->status === DeliveryStatus::Accepted) {
            $this->logger->info('Teams message accepted: ' . $details, PluginDefaults::DEFAULT_LOGGER_CONFIG);

            return;
        }

        $delay = self::RETRY_DELAYS_SECONDS[$message->attempt - 1] ?? null;
        if ($result->status === DeliveryStatus::Retry && $delay !== null) {
            $this->retry($message, $delay, $details);

            return;
        }

        $this->logger->error('Teams message failed: ' . $details, PluginDefaults::DEFAULT_LOGGER_CONFIG);
    }

    private function deliver(?TeamsChannelEntity $channel, SendTeamsMessage $message): DeliveryResult
    {
        if ($channel === null) {
            return new DeliveryResult(DeliveryStatus::Failed, null, self::REASON_CHANNEL_MISSING);
        }

        try {
            $webhookUrl = $this->channels->getWebhookUrl($channel);
        } catch (WebhookUrlUnreadableException) {
            return new DeliveryResult(DeliveryStatus::Failed, null, self::REASON_URL_UNREADABLE);
        }

        return $this->client->send($webhookUrl, new MessageText($message->title, $message->text));
    }

    private function retry(SendTeamsMessage $message, int $delaySeconds, string $details): void
    {
        $next = new SendTeamsMessage(
            $message->channelId,
            $message->title,
            $message->text,
            $message->eventName,
            $message->attempt + 1
        );

        try {
            $this->bus->dispatch($next, [new DelayStamp($delaySeconds * 1000)]);
        } catch (\Throwable $exception) {
            // Not rethrown: Messenger would send the already attempted message again right away
            $this->logger->error(
                'Teams message failed: retry dispatch threw ' . $exception::class . ', ' . $details,
                PluginDefaults::DEFAULT_LOGGER_CONFIG
            );

            return;
        }

        $this->logger->warning('Teams message will be retried: ' . $details, PluginDefaults::DEFAULT_LOGGER_CONFIG);
    }

    private function describe(?TeamsChannelEntity $channel, SendTeamsMessage $message, DeliveryResult $result): string
    {
        return sprintf(
            'channel "%s", event "%s", HTTP %s, attempt %d, reason %s',
            LogText::singleLine($channel?->getName() ?? $message->channelId),
            LogText::singleLine($message->eventName),
            $result->httpStatus ?? '-',
            $message->attempt,
            $result->reason
        );
    }
}
