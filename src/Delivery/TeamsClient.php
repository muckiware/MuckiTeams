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
namespace MuckiTeamsPlugin\Delivery;

use MuckiTeamsPlugin\Message\AdaptiveCardBuilder;
use MuckiTeamsPlugin\Message\MessageText;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Posts a message to a Teams webhook. It does not log: the caller reports the result.
 */
final readonly class TeamsClient
{
    private const TIMEOUT_SECONDS = 10;

    /**
     * Teams workflows answer with a success status and report the throttling only in the body.
     */
    private const THROTTLE_HINT = 'Microsoft Teams endpoint returned HTTP error 429';

    public function __construct(
        private HttpClientInterface $client,
        private AdaptiveCardBuilder $cards
    )
    {}

    public function send(#[\SensitiveParameter] string $webhookUrl, MessageText $message): DeliveryResult
    {
        try {
            // Unescaped unicode keeps emojis small enough for the size limit of Teams
            $body = json_encode($this->cards->build($message), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } catch (\JsonException) {
            return new DeliveryResult(DeliveryStatus::Failed, null, DeliveryResult::REASON_HTTP_ERROR);
        }

        try {
            return $this->post($webhookUrl, $body);
        } catch (\Throwable) {
            // The exception contains the webhook URL, so it must not be kept
            return new DeliveryResult(DeliveryStatus::Retry, null, DeliveryResult::REASON_NETWORK_ERROR);
        }
    }

    private function post(#[\SensitiveParameter] string $webhookUrl, string $body): DeliveryResult
    {
        $response = $this->client->request('POST', $webhookUrl, [
            'headers' => ['Content-Type' => 'application/json'],
            'body' => $body,
            'max_redirects' => 0,
            'timeout' => self::TIMEOUT_SECONDS,
            'max_duration' => self::TIMEOUT_SECONDS,
        ]);
        $status = $response->getStatusCode();

        if ($status < 200 || $status >= 300) {
            return $this->mapError($status);
        }

        if (str_contains($response->getContent(false), self::THROTTLE_HINT)) {
            return new DeliveryResult(DeliveryStatus::Retry, $status, DeliveryResult::REASON_THROTTLED);
        }

        return new DeliveryResult(DeliveryStatus::Accepted, $status, DeliveryResult::REASON_OK);
    }

    private function mapError(int $status): DeliveryResult
    {
        if ($status === 429) {
            return new DeliveryResult(DeliveryStatus::Retry, $status, DeliveryResult::REASON_THROTTLED);
        }

        $delivery = $status === 408 || $status >= 500 ? DeliveryStatus::Retry : DeliveryStatus::Failed;

        return new DeliveryResult($delivery, $status, DeliveryResult::REASON_HTTP_ERROR);
    }
}
