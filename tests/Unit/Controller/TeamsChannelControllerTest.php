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
namespace MuckiTeamsPlugin\tests\Unit\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverExceptionInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\Language\LanguageLoaderInterface;
use Shopware\Core\System\Locale\LanguageLocaleCodeProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

use MuckiTeamsPlugin\Channel\ChannelStore;
use MuckiTeamsPlugin\Channel\DeliveryRecorder;
use MuckiTeamsPlugin\Channel\WebhookUrlCipher;
use MuckiTeamsPlugin\Channel\WebhookUrlValidator;
use MuckiTeamsPlugin\Controller\TeamsChannelController;
use MuckiTeamsPlugin\Core\Content\TeamsChannel\TeamsChannelCollection;
use MuckiTeamsPlugin\Core\Content\TeamsChannel\TeamsChannelEntity;
use MuckiTeamsPlugin\Delivery\TeamsClient;
use MuckiTeamsPlugin\Message\AdaptiveCardBuilder;

/**
 * Real channel store, client and locale provider; faked repository, transport and logger.
 */
final class TeamsChannelControllerTest extends TestCase
{
    private const URL = 'https://example.com/hook?sig=top-secret';

    private WebhookUrlCipher $cipher;

    private ?TeamsChannelEntity $stored = null;

    private bool $nameTaken = false;

    private ?\Throwable $writeError = null;

    /** @var list<array<string, mixed>> */
    private array $writes = [];

    private int $httpStatus = 200;

    private string $httpBody = '';

    private string $locale = 'en-GB';

    /** @var list<string> */
    private array $sentBodies = [];

    /** @var list<array<string, mixed>> */
    private array $recorded = [];

    /** @var AbstractLogger&object{entries: list<array{level: mixed, message: string, context: array<mixed>}>} */
    private AbstractLogger $logger;

    protected function setUp(): void
    {
        $this->cipher = new WebhookUrlCipher('secret');
        $this->logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
            public array $entries = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->entries[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };
    }

    #[DataProvider('routes')]
    public function testRoutesAreProtected(string $method, string $path, string $httpMethod, string $privilege): void
    {
        $class = new \ReflectionClass(TeamsChannelController::class);
        $route = $class->getMethod($method)->getAttributes(Route::class)[0]->getArguments();

        self::assertSame($path, $route['path']);
        self::assertSame([$httpMethod], $route['methods']);
        self::assertSame(['_acl' => [$privilege]], $route['defaults']);
        self::assertSame(
            ['_routeScope' => ['api']],
            $class->getAttributes(Route::class)[0]->getArguments()['defaults']
        );
    }

    /**
     * @return list<array{string, string, string, string}>
     */
    public static function routes(): array
    {
        return [
            ['save', '/api/_action/muwa/teams-channel/save', 'POST', 'muwa_teams_channel:update'],
            ['test', '/api/_action/muwa/teams-channel/test', 'POST', 'muwa_teams_channel:update'],
            ['status', '/api/_action/muwa/teams-channel/status', 'GET', 'muwa_teams_channel:read'],
        ];
    }

    public function testNewChannelNeedsTheCreatePrivilege(): void
    {
        $response = $this->save(['name' => 'Ops', 'webhookUrl' => self::URL], ['muwa_teams_channel:update']);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame([], $this->writes);
    }

    public function testNewChannelIsSaved(): void
    {
        $response = $this->save(['name' => 'Ops', 'webhookUrl' => self::URL]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['success' => true, 'id' => $this->writes[0]['id']], $this->decode($response));
    }

    public function testExistingChannelIsSavedWithoutTheCreatePrivilege(): void
    {
        $this->stored = $this->channel();

        $response = $this->save(
            ['id' => $this->stored->getId(), 'name' => 'Ops 2'],
            ['muwa_teams_channel:update']
        );

        self::assertSame(['success' => true, 'id' => $this->stored->getId()], $this->decode($response));
        self::assertSame([['id' => $this->stored->getId(), 'name' => 'Ops 2']], $this->writes);
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('invalidInput')]
    public function testInvalidInputIsRejected(array $input, string $code): void
    {
        $this->assertRejected($code, $this->save($input));
        self::assertSame([], $this->writes);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidInput(): iterable
    {
        yield 'no name' => [['webhookUrl' => self::URL], 'NAME_REQUIRED'];
        yield 'blank name' => [['name' => ' ', 'webhookUrl' => self::URL], 'NAME_REQUIRED'];
        yield 'numeric name' => [['name' => 1, 'webhookUrl' => self::URL], 'NAME_INVALID'];
        yield 'name as list' => [['name' => ['Ops'], 'webhookUrl' => self::URL], 'NAME_INVALID'];
        yield 'no URL' => [['name' => 'Ops'], 'URL_REQUIRED'];
        yield 'plain HTTP' => [['name' => 'Ops', 'webhookUrl' => 'http://example.com/hook?sig=top-secret'], 'URL_INVALID'];
        yield 'URL as list' => [['name' => 'Ops', 'webhookUrl' => [self::URL]], 'URL_INVALID'];
        yield 'unknown ID' => [
            ['id' => '0123456789abcdef0123456789abcdef', 'name' => 'Ops', 'webhookUrl' => self::URL],
            'CHANNEL_NOT_FOUND',
        ];
        yield 'empty ID' => [['id' => '', 'name' => 'Ops', 'webhookUrl' => self::URL], 'CHANNEL_NOT_FOUND'];
        yield 'ID as list' => [['id' => ['x'], 'name' => 'Ops', 'webhookUrl' => self::URL], 'CHANNEL_NOT_FOUND'];
    }

    public function testTakenNameIsRejected(): void
    {
        $this->nameTaken = true;

        $this->assertRejected('NAME_TAKEN', $this->save(['name' => 'Ops', 'webhookUrl' => self::URL]));
    }

    public function testWriteErrorsAreRejectedWithoutTheirText(): void
    {
        $this->writeError = (new WriteException())->add(new \RuntimeException('raw text ' . self::URL));

        $this->assertRejected('NAME_INVALID', $this->save(['name' => 'Ops', 'webhookUrl' => self::URL]));
    }

    public function testNameTakenByARaceIsRejected(): void
    {
        $this->writeError = $this->uniqueViolation();

        $this->assertRejected('NAME_TAKEN', $this->save(['name' => 'Ops', 'webhookUrl' => self::URL]));
    }

    #[DataProvider('messageTexts')]
    public function testTestMessageIsSent(string $locale, string $text): void
    {
        $this->stored = $this->channel();
        $this->locale = $locale;

        $response = $this->sendTest($this->stored->getId());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['success' => true, 'reason' => 'ok', 'httpStatus' => 200], $this->decode($response));
        self::assertStringContainsString('MuckiTeams', $this->sentBodies[0]);
        self::assertStringContainsString($text, $this->sentBodies[0]);
        self::assertSame([], $this->logger->entries);
    }

    /**
     * @return list<array{string, string}>
     */
    public static function messageTexts(): array
    {
        return [
            ['de-DE', 'Testnachricht: Der Kanal ist richtig verbunden.'],
            ['de-AT', 'Testnachricht: Der Kanal ist richtig verbunden.'],
            ['en-GB', 'Test message: The channel is connected correctly.'],
            ['fr-FR', 'Test message: The channel is connected correctly.'],
        ];
    }

    #[DataProvider('failures')]
    public function testFailedTestIsReportedAndLogged(int $httpStatus, string $body, string $status, string $reason): void
    {
        $this->stored = $this->channel("Ops\r\nfake\nentry");
        $this->httpStatus = $httpStatus;
        $this->httpBody = $body;

        $response = $this->sendTest($this->stored->getId());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['success' => false, 'reason' => $reason, 'httpStatus' => $httpStatus],
            $this->decode($response)
        );
        $this->assertErrorLog(sprintf(
            'Teams test message failed: channel "Ops fake entry", status %s, HTTP %d, reason %s',
            $status,
            $httpStatus,
            $reason
        ));
    }

    /**
     * @return iterable<string, array{int, string, string, string}>
     */
    public static function failures(): iterable
    {
        yield 'failed' => [404, '', 'failed', 'http_error'];
        yield 'retry' => [503, '', 'retry', 'http_error'];
        yield 'throttled' => [200, 'Microsoft Teams endpoint returned HTTP error 429', 'retry', 'throttled'];
    }

    public function testUnreadableUrlIsReportedAndLogged(): void
    {
        $this->stored = $this->channel('Ops', new WebhookUrlCipher('old-secret'));

        $response = $this->sendTest($this->stored->getId());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['success' => false, 'reason' => 'url_unreadable', 'httpStatus' => null],
            $this->decode($response)
        );
        self::assertSame([], $this->sentBodies);
        $this->assertErrorLog('Teams test message failed: channel "Ops", status failed, HTTP -, reason url_unreadable');
    }

    public function testTestResultIsRecordedAtTheChannel(): void
    {
        $this->stored = $this->channel();
        $this->httpStatus = 404;

        $this->sendTest($this->stored->getId());

        self::assertCount(1, $this->recorded);
        self::assertSame('failed', $this->recorded[0]['status']);
        self::assertSame(404, $this->recorded[0]['httpStatus']);
    }

    public function testExistingChannelWithNewUrlForgetsTheLastDelivery(): void
    {
        $this->stored = $this->channel();

        $this->save(['id' => $this->stored->getId(), 'name' => 'Ops', 'webhookUrl' => self::URL]);

        self::assertNull($this->writes[0]['lastDeliveryStatus']);
        self::assertNull($this->writes[0]['lastSuccessAt']);
        self::assertArrayHasKey('lastDeliveryAt', $this->writes[0]);
    }

    public function testUnknownChannelCannotBeTested(): void
    {
        $this->assertRejected('CHANNEL_NOT_FOUND', $this->sendTest(Uuid::randomHex()));
        $this->assertRejected('CHANNEL_NOT_FOUND', $this->sendTest(null));
        $this->assertRejected('CHANNEL_NOT_FOUND', $this->sendTest(['x']));
    }

    public function testStatusListsTheChannels(): void
    {
        $this->stored = $this->channel('Ops', new WebhookUrlCipher('old-secret'));

        $response = $this->controller()->status($this->context());

        self::assertSame(['statuses' => [$this->stored->getId() => 'unreadable']], $this->decode($response));
    }

    public function testStatusWithoutChannelsIsAnObject(): void
    {
        self::assertSame('{"statuses":{}}', $this->controller()->status($this->context())->getContent());
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string> $privileges
     */
    private function save(
        array $input,
        array $privileges = ['muwa_teams_channel:update', 'muwa_teams_channel:create']
    ): JsonResponse {
        return $this->controller()->save(new RequestDataBag($input), $this->context($privileges));
    }

    private function sendTest(mixed $id): JsonResponse
    {
        return $this->controller()->test(new RequestDataBag(['id' => $id]), $this->context());
    }

    private function controller(): TeamsChannelController
    {
        $languages = $this->createStub(LanguageLoaderInterface::class);
        $languages->method('loadLanguages')->willReturn([
            Context::createDefaultContext()->getLanguageId() => ['code' => $this->locale, 'parentId' => null],
        ]);
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->sentBodies[] = json_encode(json_decode($options['body'], true), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

            return new MockResponse($this->httpBody, ['http_code' => $this->httpStatus]);
        });

        return new TeamsChannelController(
            new ChannelStore($this->repository(), $this->cipher, new WebhookUrlValidator()),
            new TeamsClient($http, new AdaptiveCardBuilder()),
            new DeliveryRecorder($this->connection()),
            new LanguageLocaleCodeProvider($languages),
            $this->logger
        );
    }

    private function connection(): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $params): int {
            $this->recorded[] = $params;

            return 1;
        });

        return $connection;
    }

    private function repository(): EntityRepository
    {
        $write = function (array $data): EntityWrittenContainerEvent {
            if ($this->writeError !== null) {
                throw $this->writeError;
            }
            $this->writes[] = $data[0];

            return $this->createStub(EntityWrittenContainerEvent::class);
        };

        $repository = $this->createStub(EntityRepository::class);
        $repository->method('create')->willReturnCallback($write);
        $repository->method('update')->willReturnCallback($write);
        $repository->method('search')->willReturnCallback($this->search(...));
        $repository->method('searchIds')->willReturnCallback(fn (Criteria $criteria, Context $context) => new IdSearchResult(
            $this->nameTaken ? 1 : 0,
            $this->nameTaken ? [['primaryKey' => Uuid::randomHex(), 'data' => []]] : [],
            $criteria,
            $context
        ));

        return $repository;
    }

    private function search(Criteria $criteria, Context $context): EntitySearchResult
    {
        $ids = $criteria->getIds();
        $found = $this->stored !== null && ($ids === [] || $ids === [$this->stored->getId()]) ? [$this->stored] : [];

        return new EntitySearchResult(
            // Without the DAL hydrator an entity has no entity name, but the result checks it.
            $found === [] ? 'muwa_teams_channel' : $found[0]->getApiAlias(),
            \count($found),
            new TeamsChannelCollection($found),
            null,
            $criteria,
            $context
        );
    }

    /**
     * @param list<string> $privileges
     */
    private function context(array $privileges = []): Context
    {
        $source = new AdminApiSource(Uuid::randomHex());
        $source->setPermissions($privileges);

        return new Context($source);
    }

    private function channel(string $name = 'Ops', ?WebhookUrlCipher $cipher = null): TeamsChannelEntity
    {
        $channel = new TeamsChannelEntity();
        $channel->setId(Uuid::randomHex());
        $channel->setName($name);
        $channel->setWebhookUrl(($cipher ?? $this->cipher)->encrypt(self::URL));

        return $channel;
    }

    private function uniqueViolation(): UniqueConstraintViolationException
    {
        $driverException = new class('Duplicate entry') extends \Exception implements DriverExceptionInterface {
            public function getSQLState(): string
            {
                return '23000';
            }
        };

        return new UniqueConstraintViolationException($driverException, null);
    }

    private function assertRejected(string $code, JsonResponse $response): void
    {
        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['errors' => [['code' => 'MUWA_TEAMS_' . $code]]], $this->decode($response));
    }

    private function assertErrorLog(string $message): void
    {
        self::assertSame(
            [['level' => 'error', 'message' => $message, 'context' => ['muwa', 'teams']]],
            $this->logger->entries
        );
    }

    /**
     * Every response passes through here, so none of them may contain the URL or its stored form.
     *
     * @return array<string, mixed>
     */
    private function decode(JsonResponse $response): array
    {
        $content = (string) $response->getContent();
        self::assertStringNotContainsString('example.com', $content);
        self::assertStringNotContainsString('top-secret', $content);
        self::assertStringNotContainsString('v1:', $content);

        return json_decode($content, true, 512, JSON_THROW_ON_ERROR);
    }
}
