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

use Doctrine\DBAL\Driver\Exception as DriverExceptionInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Uuid\Uuid;

use MuckiTeamsPlugin\Channel\ChannelStore;
use MuckiTeamsPlugin\Channel\WebhookUrlCipher;
use MuckiTeamsPlugin\Channel\WebhookUrlValidator;
use MuckiTeamsPlugin\Core\Content\TeamsChannel\TeamsChannelCollection;
use MuckiTeamsPlugin\Core\Content\TeamsChannel\TeamsChannelEntity;
use MuckiTeamsPlugin\Exception\InvalidChannelException;

/**
 * Real cipher and validator, faked repository.
 */
final class ChannelStoreTest extends TestCase
{
    private const URL = 'https://example.com/hook?sig=abc';

    private EntityRepository&MockObject $repository;

    private WebhookUrlCipher $cipher;

    private Context $context;

    /** @var list<TeamsChannelEntity> */
    private array $channels = [];

    /** @var list<array{method: string, payload: array<string, mixed>, scope: string}> */
    private array $writes = [];

    /** @var (\Closure(): \Throwable)|null */
    private ?\Closure $writeError = null;

    protected function setUp(): void
    {
        $this->cipher = new WebhookUrlCipher('secret-a');
        $this->context = Context::createDefaultContext();
        $this->repository = $this->createMock(EntityRepository::class);
        $this->repository->method('search')->willReturnCallback($this->search(...));
        $this->repository->method('searchIds')->willReturnCallback($this->searchIds(...));
        foreach (['create', 'update'] as $method) {
            $this->repository->method($method)->willReturnCallback(function (array $data, Context $context) use ($method) {
                if ($this->writeError !== null) {
                    throw ($this->writeError)();
                }
                $this->writes[] = ['method' => $method, 'payload' => $data[0], 'scope' => $context->getScope()];

                return $this->createStub(EntityWrittenContainerEvent::class);
            });
        }
    }

    public function testNewChannelNeedsAUrl(): void
    {
        $this->assertRejected('URL_REQUIRED', null, 'Ops', null);
        $this->assertRejected('URL_REQUIRED', null, 'Ops', "  \n");
    }

    public function testBlankNameIsRejected(): void
    {
        $this->assertRejected('NAME_REQUIRED', null, '   ', self::URL);
    }

    public function testInvalidUrlIsNotWritten(): void
    {
        $this->assertRejected('URL_INVALID', null, 'Ops', 'http://example.com/hook');
    }

    public function testUnknownIdIsRejected(): void
    {
        $this->assertRejected('CHANNEL_NOT_FOUND', Uuid::randomHex(), 'Ops', self::URL);
        $this->assertRejected('CHANNEL_NOT_FOUND', 'no-uuid', 'Ops', self::URL);
    }

    public function testNameOfAnotherChannelIsTaken(): void
    {
        $this->addChannel('Ops');
        $other = $this->addChannel('Sales');

        $this->assertRejected('NAME_TAKEN', null, ' Ops ', self::URL);
        $this->assertRejected('NAME_TAKEN', $other->getId(), 'Ops', null);
    }

    public function testChannelKeepsItsOwnName(): void
    {
        $channel = $this->addChannel('Ops');

        self::assertSame($channel->getId(), $this->store()->save($channel->getId(), 'Ops', null, $this->context));
    }

    public function testExistingUrlIsKeptWithoutANewOne(): void
    {
        $channel = $this->addChannel('Ops');

        $this->store()->save($channel->getId(), 'Ops', null, $this->context);
        $this->store()->save($channel->getId(), 'Ops 2', '', $this->context);

        self::assertSame(['update', 'update'], array_column($this->writes, 'method'));
        self::assertSame(['id' => $channel->getId(), 'name' => 'Ops'], $this->writes[0]['payload']);
        self::assertSame(['id' => $channel->getId(), 'name' => 'Ops 2'], $this->writes[1]['payload']);
    }

    public function testNewChannelIsWrittenEncryptedInSystemScope(): void
    {
        $id = $this->store()->save(null, ' Ops ', ' ' . self::URL . ' ', $this->context);

        self::assertTrue(Uuid::isValid($id));
        self::assertSame('create', $this->writes[0]['method']);
        self::assertSame(Context::SYSTEM_SCOPE, $this->writes[0]['scope']);
        self::assertSame($id, $this->writes[0]['payload']['id']);
        self::assertSame('Ops', $this->writes[0]['payload']['name']);
        self::assertStringStartsWith('v1:', $this->writes[0]['payload']['webhookUrl']);
        self::assertSame(self::URL, $this->cipher->decrypt($this->writes[0]['payload']['webhookUrl']));
    }

    /**
     * The DAL error quotes the input, so only the error code may be left of it.
     */
    public function testDalErrorBecomesNameInvalid(): void
    {
        $this->writeError = static fn () => (new WriteException())->add(new \RuntimeException('raw ' . self::URL));

        try {
            $this->store()->save(null, 'Ops', self::URL, $this->context);
            self::fail('Expected NAME_INVALID');
        } catch (InvalidChannelException $exception) {
            self::assertSame('NAME_INVALID', $exception->errorCode);
            self::assertNull($exception->getPrevious());
            self::assertStringNotContainsString('raw', $exception->getMessage());
        }
    }

    public function testUniqueKeyViolationBecomesNameTaken(): void
    {
        $violation = $this->uniqueViolation();

        $this->writeError = static fn () => $violation;
        $this->assertRejected('NAME_TAKEN', null, 'Ops', self::URL);

        $this->writeError = static fn () => (new WriteException())->add($violation);
        $this->assertRejected('NAME_TAKEN', null, 'Ops', self::URL);
    }

    public function testChannelDeletedDuringSaveIsNotCreatedAgain(): void
    {
        $channel = $this->addChannel('Ops');
        $this->writeError = function (): \Throwable {
            $this->channels = [];

            return new \LogicException('expected an update, got an insert');
        };

        $this->assertRejected('CHANNEL_NOT_FOUND', $channel->getId(), 'Ops', self::URL);
    }

    public function testOtherErrorsArePassedOn(): void
    {
        $this->writeError = static fn () => new \LogicException('unrelated');

        $this->expectException(\LogicException::class);
        $this->store()->save(null, 'Ops', self::URL, $this->context);
    }

    public function testGetReturnsTheChannelOrNull(): void
    {
        $channel = $this->addChannel('Ops');

        self::assertSame($channel, $this->store()->get($channel->getId(), $this->context));
        self::assertNull($this->store()->get(Uuid::randomHex(), $this->context));
        self::assertNull($this->store()->get('no-uuid', $this->context));
    }

    public function testDecryptsTheUrlOfAChannel(): void
    {
        self::assertSame(self::URL, $this->store()->getWebhookUrl($this->addChannel('Ops')));
    }

    public function testStatusesMarkUnreadableUrls(): void
    {
        $readable = $this->addChannel('Ops');
        $unreadable = $this->addChannel('Sales', (new WebhookUrlCipher('secret-b'))->encrypt(self::URL));

        self::assertSame(
            [$readable->getId() => 'ok', $unreadable->getId() => 'unreadable'],
            $this->store()->getStatuses($this->context)
        );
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

    private function store(): ChannelStore
    {
        return new ChannelStore($this->repository, $this->cipher, new WebhookUrlValidator());
    }

    private function assertRejected(string $errorCode, ?string $id, string $name, ?string $url): void
    {
        try {
            $this->store()->save($id, $name, $url, $this->context);
            self::fail('Expected ' . $errorCode);
        } catch (InvalidChannelException $exception) {
            self::assertSame($errorCode, $exception->errorCode);
        }

        self::assertSame([], $this->writes);
    }

    private function addChannel(string $name, ?string $stored = null): TeamsChannelEntity
    {
        $channel = new TeamsChannelEntity();
        $channel->setId(Uuid::randomHex());
        $channel->setName($name);
        $channel->setWebhookUrl($stored ?? $this->cipher->encrypt(self::URL));

        return $this->channels[] = $channel;
    }

    private function search(Criteria $criteria, Context $context): EntitySearchResult
    {
        $ids = $criteria->getIds();
        $found = array_values(array_filter(
            $this->channels,
            static fn (TeamsChannelEntity $channel) => $ids === [] || \in_array($channel->getId(), $ids, true)
        ));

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
     * Understands the name filter and the exclusion of the own ID.
     */
    private function searchIds(Criteria $criteria, Context $context): IdSearchResult
    {
        [$name, $excludedId] = [null, null];
        foreach ($criteria->getFilters() as $filter) {
            if ($filter instanceof EqualsFilter && $filter->getField() === 'name') {
                $name = $filter->getValue();
            }
            if ($filter instanceof NotFilter && $filter->getQueries()[0] instanceof EqualsFilter) {
                $excludedId = $filter->getQueries()[0]->getValue();
            }
        }

        $data = [];
        foreach ($this->channels as $channel) {
            if ($channel->getName() === $name && $channel->getId() !== $excludedId) {
                $data[] = ['primaryKey' => $channel->getId(), 'data' => []];
            }
        }

        return new IdSearchResult(\count($data), $data, $criteria, $context);
    }
}
