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
namespace MuckiTeamsPlugin\tests\Unit\MessageQueue;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

use MuckiTeamsPlugin\Channel\ChannelStore;
use MuckiTeamsPlugin\Channel\DeliveryRecorder;
use MuckiTeamsPlugin\Channel\WebhookUrlCipher;
use MuckiTeamsPlugin\Channel\WebhookUrlValidator;
use MuckiTeamsPlugin\Core\Content\TeamsChannel\TeamsChannelCollection;
use MuckiTeamsPlugin\Core\Content\TeamsChannel\TeamsChannelEntity;
use MuckiTeamsPlugin\Delivery\TeamsClient;
use MuckiTeamsPlugin\Message\AdaptiveCardBuilder;
use MuckiTeamsPlugin\MessageQueue\SendTeamsMessage;
use MuckiTeamsPlugin\MessageQueue\SendTeamsMessageHandler;

/**
 * Real channel store, client and recorder; faked repository, transport, database, bus and logger.
 */
final class SendTeamsMessageHandlerTest extends TestCase
{
    private const URL = 'https://example.com/hook?sig=top-secret';

    private const TITLE = 'Confidential title';

    private const TEXT = 'Confidential text';

    private string $channelId;

    private ?TeamsChannelEntity $channel = null;

    private int $httpStatus = 200;

    private ?\Throwable $dispatchError = null;

    private bool $recordFails = false;

    /** @var list<array<string, mixed>> */
    private array $recorded = [];

    private MockHttpClient $http;

    /** @var list<Envelope> */
    private array $dispatched = [];

    /** @var AbstractLogger&object{entries: list<array{level: mixed, message: string, context: array<mixed>}>} */
    private AbstractLogger $logger;

    protected function setUp(): void
    {
        $this->channelId = Uuid::randomHex();
        $this->channel = $this->channel('Ops', (new WebhookUrlCipher('secret'))->encrypt(self::URL));
        $this->http = new MockHttpClient(fn () => new MockResponse('', ['http_code' => $this->httpStatus]));
    }

    public function testAcceptedMessageIsLoggedAsInfo(): void
    {
        $this->handle();

        self::assertSame(1, $this->http->getRequestsCount());
        self::assertSame([], $this->dispatched);
        $this->assertLog('info', 'Teams message accepted: channel "Ops", event "backup.failed", HTTP 200, attempt 1, reason ok');
    }

    #[DataProvider('retries')]
    public function testRetryIsDispatchedWithDelay(int $attempt, int $delay): void
    {
        $this->httpStatus = 503;

        $this->handle($attempt);

        self::assertCount(1, $this->dispatched);
        self::assertEquals(
            new SendTeamsMessage($this->channelId, self::TITLE, self::TEXT, 'backup.failed', $attempt + 1),
            $this->dispatched[0]->getMessage()
        );
        self::assertSame($delay, $this->dispatched[0]->last(DelayStamp::class)?->getDelay());
        $this->assertLog(
            'warning',
            'Teams message will be retried: channel "Ops", event "backup.failed", HTTP 503, attempt ' . $attempt . ', reason http_error'
        );
    }

    /**
     * @return list<array{int, int}>
     */
    public static function retries(): array
    {
        return [[1, 60000], [2, 300000], [3, 900000], [4, 3600000]];
    }

    public function testFifthAttemptIsTheLastOne(): void
    {
        $this->httpStatus = 503;

        $this->handle(5);

        self::assertSame([], $this->dispatched);
        $this->assertLog('error', 'Teams message failed: channel "Ops", event "backup.failed", HTTP 503, attempt 5, reason http_error');
    }

    public function testFailedDeliveryIsNotRetried(): void
    {
        $this->httpStatus = 404;

        $this->handle();

        self::assertSame([], $this->dispatched);
        $this->assertLog('error', 'Teams message failed: channel "Ops", event "backup.failed", HTTP 404, attempt 1, reason http_error');
    }

    public function testMissingChannelIsNamedByItsId(): void
    {
        $this->channel = null;

        $this->handle();

        self::assertSame(0, $this->http->getRequestsCount());
        self::assertSame([], $this->dispatched);
        $this->assertLog(
            'error',
            'Teams message failed: channel "' . $this->channelId . '", event "backup.failed", HTTP -, attempt 1, reason channel_missing'
        );
    }

    public function testUnreadableUrlIsNotSent(): void
    {
        $this->channel = $this->channel('Ops', (new WebhookUrlCipher('other-secret'))->encrypt(self::URL));

        $this->handle();

        self::assertSame(0, $this->http->getRequestsCount());
        self::assertSame([], $this->dispatched);
        $this->assertLog('error', 'Teams message failed: channel "Ops", event "backup.failed", HTTP -, attempt 1, reason url_unreadable');
    }

    public function testFailedRetryDispatchIsLoggedWithoutRethrowing(): void
    {
        $this->httpStatus = 503;
        $this->dispatchError = new TransportException('Connection to ' . self::URL . ' lost');

        $this->handle();

        $this->assertLog(
            'error',
            'Teams message failed: retry dispatch threw ' . TransportException::class
            . ', channel "Ops", event "backup.failed", HTTP 503, attempt 1, reason http_error'
        );
    }

    public function testLineBreaksInNamesCannotForgeLogLines(): void
    {
        $this->channel = $this->channel("Ops\r\nforged\u{2028}line", (new WebhookUrlCipher('secret'))->encrypt(self::URL));

        $this->handle(1, "backup\nfailed\r");

        $this->assertLog('info', 'Teams message accepted: channel "Ops forged line", event "backup failed ", HTTP 200, attempt 1, reason ok');
    }

    public function testEveryAttemptIsRecordedAtTheChannel(): void
    {
        $this->handle();
        $this->httpStatus = 503;
        $this->handle();
        $this->httpStatus = 404;
        $this->handle();

        self::assertSame(
            [['accepted', 'ok', 200], ['retry', 'http_error', 503], ['failed', 'http_error', 404]],
            array_map(fn (array $params) => [$params['status'], $params['reason'], $params['httpStatus']], $this->recorded)
        );
    }

    public function testMissingChannelIsNotRecorded(): void
    {
        $this->channel = null;

        $this->handle();

        self::assertSame([], $this->recorded);
    }

    public function testUnreadableUrlIsRecorded(): void
    {
        $this->channel = $this->channel('Ops', (new WebhookUrlCipher('other-secret'))->encrypt(self::URL));

        $this->handle();

        self::assertSame('url_unreadable', $this->recorded[0]['reason']);
    }

    public function testRecordingErrorIsLoggedAndDeliveryGoesOn(): void
    {
        $this->recordFails = true;

        $this->handle();

        self::assertSame(1, $this->http->getRequestsCount());
        self::assertSame(['warning', 'info'], array_column($this->logger->entries, 'level'));
        self::assertSame(
            'Teams delivery status not stored: channel "Ops", event "backup.failed", HTTP 200, attempt 1, reason ok',
            $this->logger->entries[0]['message']
        );
    }

    private function handle(int $attempt = 1, string $eventName = 'backup.failed'): void
    {
        $handler = new SendTeamsMessageHandler($this->store(), $this->client(), $this->recorder(), $this->bus(), $this->logger());

        $handler(new SendTeamsMessage($this->channelId, self::TITLE, self::TEXT, $eventName, $attempt));
    }

    /**
     * Exactly one log entry with the fixed context, and none of the secret or private values.
     */
    private function assertLog(string $level, string $message): void
    {
        self::assertSame([['level' => $level, 'message' => $message, 'context' => ['muwa', 'teams']]], $this->logger->entries);
        foreach ([self::URL, 'top-secret', self::TITLE, self::TEXT] as $hidden) {
            self::assertStringNotContainsString($hidden, $this->logger->entries[0]['message']);
        }
    }

    private function channel(string $name, string $storedUrl): TeamsChannelEntity
    {
        $channel = new TeamsChannelEntity();
        $channel->setId($this->channelId);
        $channel->setName($name);
        $channel->setWebhookUrl($storedUrl);

        return $channel;
    }

    private function store(): ChannelStore
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(fn (Criteria $criteria, Context $context) => new EntitySearchResult(
            // Without the DAL hydrator an entity has no entity name, but the result checks it.
            $this->channel?->getApiAlias() ?? 'muwa_teams_channel',
            $this->channel === null ? 0 : 1,
            new TeamsChannelCollection($this->channel === null ? [] : [$this->channel]),
            null,
            $criteria,
            $context
        ));

        return new ChannelStore($repository, new WebhookUrlCipher('secret'), new WebhookUrlValidator());
    }

    private function client(): TeamsClient
    {
        return new TeamsClient($this->http, new AdaptiveCardBuilder());
    }

    private function recorder(): DeliveryRecorder
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $params): int {
            if ($this->recordFails) {
                throw new \RuntimeException('database gone');
            }
            $this->recorded[] = $params;

            return 1;
        });

        return new DeliveryRecorder($connection);
    }

    private function bus(): MessageBusInterface
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message, array $stamps = []) {
            if ($this->dispatchError !== null) {
                throw $this->dispatchError;
            }

            return $this->dispatched[] = new Envelope($message, $stamps);
        });

        return $bus;
    }

    private function logger(): LoggerInterface
    {
        $logger = new class () extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
            public array $entries = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->entries[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };
        $this->logger = $logger;

        return $logger;
    }
}
