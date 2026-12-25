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
namespace MuckiTeamsPlugin\Controller;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\Locale\LanguageLocaleCodeProvider;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

use MuckiTeamsPlugin\Channel\ChannelStore;
use MuckiTeamsPlugin\Channel\DeliveryRecorder;
use MuckiTeamsPlugin\Core\Content\TeamsChannel\TeamsChannelEntity;
use MuckiTeamsPlugin\Core\Defaults as PluginDefaults;
use MuckiTeamsPlugin\Core\LogText;
use MuckiTeamsPlugin\Delivery\DeliveryResult;
use MuckiTeamsPlugin\Delivery\DeliveryStatus;
use MuckiTeamsPlugin\Delivery\TeamsClient;
use MuckiTeamsPlugin\Exception\InvalidChannelException;
use MuckiTeamsPlugin\Exception\WebhookUrlUnreadableException;
use MuckiTeamsPlugin\Message\MessageText;

/**
 * Save, test and check Teams channels. The webhook URL is never part of a response or a log entry.
 */
#[Route(defaults: ['_routeScope' => ['api']])]
final class TeamsChannelController
{
    private const ERROR_PREFIX = 'MUWA_TEAMS_';

    private const REASON_URL_UNREADABLE = 'url_unreadable';

    private const TEST_TITLE = 'MuckiTeams';

    private const TEST_TEXT_DE = 'Testnachricht: Der Kanal ist richtig verbunden.';

    private const TEST_TEXT_EN = 'Test message: The channel is connected correctly.';

    /**
     * @internal
     */
    public function __construct(
        private readonly ChannelStore $channels,
        private readonly TeamsClient $client,
        private readonly DeliveryRecorder $recorder,
        private readonly LanguageLocaleCodeProvider $locales,
        protected LoggerInterface $logger
    )
    {}

    /**
     * Name and URL are write protected in the generic entity API, hence an own route. Without "id" a new
     * channel is created, which needs the create privilege on top of the update privilege of the route.
     */
    #[Route(
        path: '/api/_action/muwa/teams-channel/save',
        name: 'api.action.muwa.teams_channel.save',
        defaults: ['_acl' => ['muwa_teams_channel:update']],
        methods: ['POST']
    )]
    public function save(RequestDataBag $data, Context $context): JsonResponse
    {
        try {
            $id = $this->stringOrNull($data, 'id', 'CHANNEL_NOT_FOUND');
            $name = $this->stringOrNull($data, 'name', 'NAME_INVALID') ?? '';
            $webhookUrl = $this->stringOrNull($data, 'webhookUrl', 'URL_INVALID');

            if ($id === null && !$context->isAllowed('muwa_teams_channel:create')) {
                return $this->missingCreatePrivilege();
            }

            $id = $this->channels->save($id, $name, $webhookUrl, $context);
        } catch (InvalidChannelException $exception) {

            $this->logger->error(self::ERROR_PREFIX . $exception->getMessage(), PluginDefaults::DEFAULT_LOGGER_CONFIG);
            return $this->invalidInput($exception);
        }

        return new JsonResponse(['success' => true, 'id' => $id]);
    }

    /**
     * Sends a fixed message to a stored channel. A failed delivery is a regular result: HTTP 200 with success=false.
     * The result is stored as the last delivery of the channel.
     */
    #[Route(
        path: '/api/_action/muwa/teams-channel/test',
        name: 'api.action.muwa.teams_channel.test',
        defaults: ['_acl' => ['muwa_teams_channel:update']],
        methods: ['POST']
    )]
    public function test(RequestDataBag $data, Context $context): JsonResponse
    {
        try {
            $id = $this->stringOrNull($data, 'id', 'CHANNEL_NOT_FOUND') ?? '';
            $channel = $this->channels->get($id, $context) ?? throw new InvalidChannelException('CHANNEL_NOT_FOUND');
        } catch (InvalidChannelException $exception) {
            return $this->invalidInput($exception);
        }

        $result = $this->sendTestMessage($channel, $context);
        $accepted = $result->status === DeliveryStatus::Accepted;
        if (!$accepted) {
            $this->logFailure($channel, $result);
        }

        if (!$this->recorder->record($channel->getId(), $result)) {
            $this->logger->warning(
                sprintf('Teams delivery status not stored: channel "%s"', LogText::singleLine($channel->getName())),
                PluginDefaults::DEFAULT_LOGGER_CONFIG
            );
        }

        return new JsonResponse([
            'success' => $accepted,
            'reason' => $result->reason,
            'httpStatus' => $result->httpStatus,
        ]);
    }

    /**
     * Tells which stored URLs can still be decrypted.
     */
    #[Route(
        path: '/api/_action/muwa/teams-channel/status',
        name: 'api.action.muwa.teams_channel.status',
        defaults: ['_acl' => ['muwa_teams_channel:read']],
        methods: ['GET']
    )]
    public function status(Context $context): JsonResponse
    {
        // The cast keeps an empty result a JSON object
        return new JsonResponse(['statuses' => (object) $this->channels->getStatuses($context)]);
    }

    /**
     * @throws InvalidChannelException if the value is set, but no string
     */
    private function stringOrNull(RequestDataBag $data, string $key, string $errorCode): ?string
    {
        $value = $data->get($key);
        if ($value !== null && !\is_string($value)) {
            throw new InvalidChannelException($errorCode);
        }

        return $value;
    }

    private function sendTestMessage(TeamsChannelEntity $channel, Context $context): DeliveryResult
    {
        try {
            $webhookUrl = $this->channels->getWebhookUrl($channel);
        } catch (WebhookUrlUnreadableException) {
            return new DeliveryResult(DeliveryStatus::Failed, null, self::REASON_URL_UNREADABLE);
        }

        $locale = $this->locales->getLocaleForLanguageId($context->getLanguageId());
        $text = str_starts_with($locale, 'de-') ? self::TEST_TEXT_DE : self::TEST_TEXT_EN;

        return $this->client->send($webhookUrl, new MessageText(self::TEST_TITLE, $text));
    }

    private function logFailure(TeamsChannelEntity $channel, DeliveryResult $result): void
    {
        $this->logger->error(
            sprintf(
                'Teams test message failed: channel "%s", status %s, HTTP %s, reason %s',
                LogText::singleLine($channel->getName()),
                $result->status->value,
                $result->httpStatus ?? '-',
                $result->reason
            ),
            PluginDefaults::DEFAULT_LOGGER_CONFIG
        );
    }

    private function invalidInput(InvalidChannelException $exception): JsonResponse
    {
        return new JsonResponse(
            ['errors' => [['code' => self::ERROR_PREFIX . $exception->errorCode]]],
            JsonResponse::HTTP_BAD_REQUEST
        );
    }

    private function missingCreatePrivilege(): JsonResponse
    {
        return new JsonResponse(
            ['errors' => [[
                'code' => 'MUWA_MISSING_PRIVILEGE',
                'detail' => 'Missing privilege muwa_teams_channel:create',
            ]]],
            JsonResponse::HTTP_FORBIDDEN
        );
    }
}
