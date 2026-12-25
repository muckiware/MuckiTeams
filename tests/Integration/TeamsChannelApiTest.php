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
namespace MuckiTeamsPlugin\tests\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use MuckiTeamsPlugin\Channel\DeliveryRecorder;
use MuckiTeamsPlugin\Delivery\DeliveryResult;
use MuckiTeamsPlugin\Delivery\DeliveryStatus;
use MuckiTeamsPlugin\Setup\FlowRolePrivileges;

/**
 * Runs against the real API, DAL and database. No test sends a message.
 *
 * The requests go straight to the kernel, because the test browser of the core needs symfony/browser-kit,
 * which a Shopware project does not install.
 */
final class TeamsChannelApiTest extends TestCase
{
    use IntegrationTestBehaviour;

    private const URL = 'https://example.com/hook?sig=top-secret';

    private ?string $accessToken = null;

    public function testApiNeverReturnsTheUrl(): void
    {
        $id = $this->createChannel('Ops');

        foreach ([['GET', '/api/muwa-teams-channel'], ['POST', '/api/search/muwa-teams-channel']] as [$method, $path]) {
            $content = (string) $this->request($method, $path)->getContent();

            self::assertStringContainsString($id, $content);
            self::assertStringContainsString('Ops', $content);
            $this->assertNoSecret($content);
        }
    }

    /**
     * Matches and buckets would reveal the encrypted URL without returning the field.
     *
     * @param array<string, mixed> $criteria
     */
    #[DataProvider('criteriaOnTheUrl')]
    public function testUrlCannotBeUsedInACriteria(string $path, array $criteria): void
    {
        $this->createChannel('Ops');

        $response = $this->request('POST', $path, $criteria);
        $content = (string) $response->getContent();

        // Not the HTTP status: the core exception has its own one only in some supported versions
        self::assertStringContainsString('FRAMEWORK__ACCESSOR_NOT_ALLOWED', $content);
        self::assertStringNotContainsString('v1:', $content);
        self::assertStringNotContainsString('Ops', $content);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function criteriaOnTheUrl(): iterable
    {
        // The value has no cipher prefix, because an error may quote it
        $filter = ['filter' => [['type' => 'contains', 'field' => 'webhookUrl', 'value' => ':']]];
        $aggregation = ['aggregations' => [['type' => 'terms', 'name' => 'urls', 'field' => 'webhookUrl']]];

        foreach (['/api/search/muwa-teams-channel', '/api/search-ids/muwa-teams-channel'] as $path) {
            yield 'filter, ' . $path => [$path, $filter];
        }
        yield 'terms aggregation' => ['/api/search/muwa-teams-channel', $aggregation];
    }

    public function testStatusOfAReadableChannel(): void
    {
        $id = $this->createChannel('Ops');

        $response = $this->request('GET', '/api/_action/muwa/teams-channel/status');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('ok', $this->decode($response)['statuses'][$id]);
    }

    public function testLastDeliveryIsReadableButNoChange(): void
    {
        $id = $this->createChannel('Ops');
        $recorder = new DeliveryRecorder($this->connection());

        self::assertTrue($recorder->record($id, new DeliveryResult(DeliveryStatus::Accepted, 202, 'ok')));
        self::assertTrue($recorder->record($id, new DeliveryResult(DeliveryStatus::Failed, 404, 'http_error')));

        $channel = $this->decode($this->request('GET', '/api/muwa-teams-channel/' . $id))['data'];
        $attributes = $channel['attributes'] ?? $channel;
        self::assertSame('failed', $attributes['lastDeliveryStatus']);
        self::assertSame('http_error', $attributes['lastDeliveryReason']);
        self::assertSame(404, $attributes['lastDeliveryHttpStatus']);
        self::assertNotNull($attributes['lastDeliveryAt']);
        self::assertNotNull($attributes['lastSuccessAt']);
        self::assertNull($attributes['updatedAt']);
    }

    public function testNewUrlForgetsTheLastDelivery(): void
    {
        $id = $this->createChannel('Ops');
        (new DeliveryRecorder($this->connection()))->record($id, new DeliveryResult(DeliveryStatus::Failed, 404, 'http_error'));

        $this->saveChannel(['id' => $id, 'name' => 'Ops', 'webhookUrl' => 'https://example.com/hook?sig=new-secret']);

        self::assertNull($this->connection()->fetchOne(
            'SELECT last_delivery_status FROM muwa_teams_channel WHERE id = :id',
            ['id' => Uuid::fromHexToBytes($id)]
        ));
    }

    public function testDeliveryCannotBePatched(): void
    {
        $id = $this->createChannel('Ops');

        $this->request('PATCH', '/api/muwa-teams-channel/' . $id, ['lastDeliveryStatus' => 'accepted']);

        self::assertNull($this->connection()->fetchOne(
            'SELECT last_delivery_status FROM muwa_teams_channel WHERE id = :id',
            ['id' => Uuid::fromHexToBytes($id)]
        ));
    }

    public function testUrlCannotBePatched(): void
    {
        $id = $this->createChannel('Ops');
        $before = $this->storedUrl($id);

        $response = $this->request('PATCH', '/api/muwa-teams-channel/' . $id, ['webhookUrl' => 'https://example.com/other']);

        self::assertContains($response->getStatusCode(), [400, 403]);
        self::assertSame($before, $this->storedUrl($id));
    }

    public function testChannelIsUpdatedWithoutANewUrl(): void
    {
        $id = $this->createChannel('Ops');
        $before = $this->storedUrl($id);

        $response = $this->saveChannel(['id' => $id, 'name' => 'Ops 2']);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame($before, $this->storedUrl($id));
        self::assertSame('Ops 2', $this->connection()->fetchOne(
            'SELECT `name` FROM `muwa_teams_channel` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes($id)]
        ));
    }

    public function testUnknownIdDoesNotCreateAChannel(): void
    {
        $id = Uuid::randomHex();

        $this->assertRejected(
            'MUWA_TEAMS_CHANNEL_NOT_FOUND',
            $this->saveChannel(['id' => $id, 'name' => 'Ops', 'webhookUrl' => self::URL])
        );
        self::assertFalse($this->exists($id));
    }

    public function testTooLongNameIsRejected(): void
    {
        $this->assertRejected(
            'MUWA_TEAMS_NAME_INVALID',
            $this->saveChannel(['name' => str_repeat('a', 256), 'webhookUrl' => self::URL])
        );
    }

    /**
     * The DAL strips the tag after the name check of the plugin, so the unique key rejects the name, like in a race.
     */
    public function testUniqueKeyViolationIsRejected(): void
    {
        $this->createChannel('Ops');

        $this->assertRejected(
            'MUWA_TEAMS_NAME_TAKEN',
            $this->saveChannel(['name' => 'Ops<br>', 'webhookUrl' => self::URL])
        );
    }

    public function testCreateNeedsItsOwnPrivilege(): void
    {
        $this->login(['muwa_teams_channel:update']);

        self::assertSame(403, $this->saveChannel(['name' => 'Ops', 'webhookUrl' => self::URL])->getStatusCode());
    }

    public function testRoutesNeedPrivileges(): void
    {
        $this->login(['language:read']);

        self::assertSame(403, $this->saveChannel(['name' => 'Ops', 'webhookUrl' => self::URL])->getStatusCode());
        self::assertSame(403, $this->request('POST', '/api/_action/muwa/teams-channel/test', ['id' => 'x'])->getStatusCode());
        self::assertSame(403, $this->request('GET', '/api/_action/muwa/teams-channel/status')->getStatusCode());
    }

    /**
     * The API reads the stored privileges of a role directly, so enrichPrivileges() alone is not enough.
     */
    public function testStoredFlowViewerRoleCanReadButNotSave(): void
    {
        $id = $this->createChannel('Ops');
        $this->login(['flow.viewer', 'flow:read']);
        self::assertSame(403, $this->request('GET', '/api/muwa-teams-channel')->getStatusCode());

        (new FlowRolePrivileges($this->connection()))->grantChannelRead();

        $list = $this->request('GET', '/api/muwa-teams-channel');
        self::assertSame(200, $list->getStatusCode(), (string) $list->getContent());
        self::assertStringContainsString($id, (string) $list->getContent());
        $this->assertNoSecret((string) $list->getContent());

        $status = $this->request('GET', '/api/_action/muwa/teams-channel/status');
        self::assertSame(200, $status->getStatusCode(), (string) $status->getContent());
        self::assertSame('ok', $this->decode($status)['statuses'][$id]);

        self::assertSame(403, $this->saveChannel(['id' => $id, 'name' => 'Ops 2'])->getStatusCode());
    }

    public function testTooLongUrlIsRejected(): void
    {
        $this->assertRejected(
            'MUWA_TEAMS_URL_INVALID',
            $this->saveChannel(['name' => 'Ops', 'webhookUrl' => str_pad(self::URL, 60000, 'a')])
        );
    }

    public function testChannelUsedByAnInactiveFlowIsKept(): void
    {
        $id = $this->createChannel('Ops');
        $this->createFlow('Inactive flow', 'action.teams.send', ['teamsChannelId' => $id]);

        $response = $this->request('DELETE', '/api/muwa-teams-channel/' . $id);

        $this->assertInUse(['Inactive flow'], $response);
        self::assertTrue($this->exists($id));
    }

    public function testUnusedChannelIsDeleted(): void
    {
        $id = $this->createChannel('Ops');
        $this->createFlow('Other channel', 'action.teams.send', ['teamsChannelId' => Uuid::randomHex()]);
        $this->createFlow('Other action', 'action.other.send', ['teamsChannelId' => $id]);
        $this->createFlow('Without config', 'action.teams.send', null);
        $this->createFlow('Config is no object', 'action.teams.send', 'text');

        $response = $this->request('DELETE', '/api/muwa-teams-channel/' . $id);

        self::assertSame(204, $response->getStatusCode(), (string) $response->getContent());
        self::assertFalse($this->exists($id));
    }

    public function testSyncKeepsAllChannelsIfSomeAreUsed(): void
    {
        $ids = [$this->createChannel('Ops'), $this->createChannel('Free'), $this->createChannel('Sales')];
        $this->createFlow('Ops flow', 'action.teams.send', ['teamsChannelId' => $ids[0]]);
        $this->createFlow('Sales flow', 'action.teams.send', ['teamsChannelId' => $ids[2]]);

        $response = $this->request('POST', '/api/_action/sync', [[
            'key' => 'delete-channels',
            'entity' => 'muwa_teams_channel',
            'action' => 'delete',
            'payload' => array_map(static fn (string $id): array => ['id' => $id], $ids),
        ]]);

        $this->assertInUse(['Ops flow', 'Sales flow'], $response);
        self::assertSame([true, true, true], array_map($this->exists(...), $ids));
    }

    private function createChannel(string $name): string
    {
        $response = $this->saveChannel(['name' => $name, 'webhookUrl' => self::URL]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return $this->decode($response)['id'];
    }

    /**
     * @param array<string, mixed> $input
     */
    private function saveChannel(array $input): Response
    {
        return $this->request('POST', '/api/_action/muwa/teams-channel/save', $input);
    }

    private function createFlow(string $name, string $actionName, mixed $config): void
    {
        $flowId = Uuid::randomBytes();
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s.v');

        $this->connection()->insert('flow', [
            'id' => $flowId,
            'name' => $name,
            'event_name' => 'checkout.order.placed',
            'active' => 0,
            'created_at' => $now,
        ]);
        $this->connection()->insert('flow_sequence', [
            'id' => Uuid::randomBytes(),
            'flow_id' => $flowId,
            'action_name' => $actionName,
            'config' => $config === null ? null : json_encode($config, JSON_THROW_ON_ERROR),
            'created_at' => $now,
        ]);
    }

    /**
     * @param array<mixed> $body
     */
    private function request(string $method, string $path, array $body = []): Response
    {
        if ($this->accessToken === null) {
            $this->login();
        }

        return $this->handle($method, $path, $body);
    }

    /**
     * @param array<mixed> $body
     */
    private function handle(string $method, string $path, array $body): Response
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if ($this->accessToken !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->accessToken;
        }

        return static::getKernel()->handle(
            Request::create($path, $method, [], [], [], $server, json_encode($body, JSON_THROW_ON_ERROR))
        );
    }

    /**
     * Logs a new user in: an administrator, or a user who only has the given privileges.
     *
     * @param list<string>|null $privileges
     */
    private function login(?array $privileges = null): void
    {
        $username = $this->createUser($privileges);

        $response = $this->handle('POST', '/api/oauth/token', [
            'grant_type' => 'password',
            'client_id' => 'administration',
            'username' => $username,
            'password' => 'shopware',
        ]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->accessToken = $this->decode($response)['access_token'];
    }

    /**
     * @param list<string>|null $privileges
     */
    private function createUser(?array $privileges): string
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s.v');
        $username = Uuid::randomHex();
        $userId = Uuid::randomBytes();

        $this->connection()->insert('user', [
            'id' => $userId,
            'first_name' => $username,
            'last_name' => '',
            'username' => $username,
            'email' => $username . '@example.com',
            // Hash of "shopware"
            'password' => TestDefaults::HASHED_PASSWORD,
            'locale_id' => $this->connection()->fetchOne('SELECT `id` FROM `locale` WHERE `code` = \'en-GB\''),
            'active' => 1,
            'admin' => $privileges === null ? 1 : 0,
            'created_at' => $now,
        ]);

        if ($privileges !== null) {
            $roleId = Uuid::randomBytes();
            $this->connection()->insert('acl_role', [
                'id' => $roleId,
                'name' => 'MuckiTeams test',
                'privileges' => json_encode($privileges, JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ]);
            $this->connection()->insert('acl_user_role', [
                'user_id' => $userId,
                'acl_role_id' => $roleId,
                'created_at' => $now,
            ]);
        }

        return $username;
    }

    private function assertRejected(string $code, Response $response): void
    {
        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['errors' => [['code' => $code]]], $this->decode($response));
    }

    /**
     * @param list<string> $flowNames one per expected error
     */
    private function assertInUse(array $flowNames, Response $response): void
    {
        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());

        $errors = $this->decode($response)['errors'];
        self::assertCount(\count($flowNames), $errors);
        foreach ($flowNames as $index => $flowName) {
            self::assertSame('MUWA_TEAMS_CHANNEL_IN_USE', $errors[$index]['code']);
            self::assertStringContainsString($flowName, $errors[$index]['detail']);
        }
    }

    private function assertNoSecret(string $content): void
    {
        self::assertStringNotContainsString('webhookUrl', $content);
        self::assertStringNotContainsString('v1:', $content);
        self::assertStringNotContainsString('example.com/hook', str_replace('\/', '/', $content));
        self::assertStringNotContainsString('top-secret', $content);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        $content = (string) $response->getContent();
        $this->assertNoSecret($content);

        return json_decode($content, true, 512, JSON_THROW_ON_ERROR);
    }

    private function storedUrl(string $id): string
    {
        return (string) $this->connection()->fetchOne(
            'SELECT `webhook_url` FROM `muwa_teams_channel` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes($id)]
        );
    }

    private function exists(string $id): bool
    {
        return $this->storedUrl($id) !== '';
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }
}
