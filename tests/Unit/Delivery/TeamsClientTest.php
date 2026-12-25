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
namespace MuckiTeamsPlugin\tests\Unit\Delivery;

use MuckiTeamsPlugin\Delivery\DeliveryStatus;
use MuckiTeamsPlugin\Delivery\TeamsClient;
use MuckiTeamsPlugin\Delivery\TeamsHttpClientFactory;
use MuckiTeamsPlugin\Message\AdaptiveCardBuilder;
use MuckiTeamsPlugin\Message\MessageText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class TeamsClientTest extends TestCase
{
    private const URL = 'https://example.com/hook?sig=abc';

    private const THROTTLE_BODY = 'Webhook message delivery failed with error: Microsoft Teams endpoint returned HTTP error 429';

    #[DataProvider('responses')]
    public function testMapsResponse(int $code, string $body, DeliveryStatus $status, string $reason): void
    {
        $client = $this->createClient(new MockHttpClient(new MockResponse($body, ['http_code' => $code])));

        $result = $client->send(self::URL, new MessageText('t', ''));

        self::assertSame([$status, $code, $reason], [$result->status, $result->httpStatus, $result->reason]);
    }

    /**
     * @return list<array{int, string, DeliveryStatus, string}>
     */
    public static function responses(): array
    {
        return [
            [200, '1', DeliveryStatus::Accepted, 'ok'],
            [202, '', DeliveryStatus::Accepted, 'ok'],
            [200, self::THROTTLE_BODY, DeliveryStatus::Retry, 'throttled'],
            [202, self::THROTTLE_BODY, DeliveryStatus::Retry, 'throttled'],
            [429, '', DeliveryStatus::Retry, 'throttled'],
            [408, '', DeliveryStatus::Retry, 'http_error'],
            [500, '', DeliveryStatus::Retry, 'http_error'],
            [503, '', DeliveryStatus::Retry, 'http_error'],
            [302, '', DeliveryStatus::Failed, 'http_error'],
            [400, '', DeliveryStatus::Failed, 'http_error'],
            [404, '', DeliveryStatus::Failed, 'http_error'],
        ];
    }

    public function testMapsTransportErrorWithoutKeepingTheUrl(): void
    {
        $client = $this->createClient(new MockHttpClient(new MockResponse('', ['error' => 'x ' . self::URL])));

        $result = $client->send(self::URL, new MessageText('t', ''));

        self::assertSame(
            [DeliveryStatus::Retry, null, 'network_error'],
            [$result->status, $result->httpStatus, $result->reason]
        );
        self::assertStringNotContainsString('sig=abc', serialize($result));
    }

    public function testDoesNotSendMessageThatCannotBeEncoded(): void
    {
        $inner = new MockHttpClient();

        $result = $this->createClient($inner)->send(self::URL, new MessageText("\xB1", ''));

        self::assertSame(
            [DeliveryStatus::Failed, null, 'http_error'],
            [$result->status, $result->httpStatus, $result->reason]
        );
        self::assertSame(0, $inner->getRequestsCount());
    }

    public function testSendsJsonCardWithLimits(): void
    {
        $response = new MockResponse('1');
        $client = $this->createClient(new MockHttpClient($response));

        $client->send(self::URL, new MessageText('Backup 🚀', ''));

        $options = $response->getRequestOptions();
        self::assertSame('POST', $response->getRequestMethod());
        self::assertSame(self::URL, $response->getRequestUrl());
        self::assertSame(0, $options['max_redirects']);
        self::assertEquals(10, $options['timeout']);
        self::assertEquals(10, $options['max_duration']);
        self::assertContains('Content-Type: application/json', $options['headers']);
        self::assertStringContainsString('Backup 🚀', $options['body']);
        self::assertSame(
            (new AdaptiveCardBuilder())->build(new MessageText('Backup 🚀', '')),
            json_decode($options['body'], true, 512, JSON_THROW_ON_ERROR)
        );
    }

    #[DataProvider('blockedUrls')]
    public function testGuardedClientBlocksPrivateAddresses(string $url): void
    {
        $inner = new MockHttpClient();
        $guarded = (new TeamsHttpClientFactory($inner))->create();

        try {
            $guarded->request('POST', $url)->getStatusCode();
            self::fail('The request was not blocked.');
        } catch (TransportExceptionInterface $exception) {
            self::assertStringContainsString('is blocked', $exception->getMessage());
        }

        self::assertSame(0, $inner->getRequestsCount());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blockedUrls(): iterable
    {
        yield 'loopback' => ['https://127.0.0.1/hook'];
        yield 'loopback range' => ['https://127.255.255.254/hook'];
        yield 'private 10/8' => ['https://10.1.2.3/hook'];
        yield 'link local' => ['https://169.254.169.254/hook'];
        yield 'shared address space' => ['https://100.64.0.1/hook'];
        yield 'NAT64' => ['https://[64:ff9b::7f00:1]/hook'];
        yield '6to4' => ['https://[2002:7f00:1::]/hook'];
        yield 'multicast' => ['https://224.0.0.1/hook'];
        yield 'multicast IPv6' => ['https://[ff02::1]/hook'];
    }

    #[DataProvider('requiredSubnets')]
    public function testOwnSubnetListDoesNotDependOnSymfonyDefaults(string $subnet): void
    {
        self::assertContains($subnet, TeamsHttpClientFactory::BLOCKED_SUBNETS);
    }

    /**
     * @return list<array{string}>
     */
    public static function requiredSubnets(): array
    {
        return [['127.0.0.0/8'], ['10.0.0.0/8'], ['169.254.0.0/16'], ['100.64.0.0/10'], ['64:ff9b::/96'], ['2002::/16'], ['224.0.0.0/4'], ['ff00::/8']];
    }

    public function testGuardedClientLetsPublicAddressPass(): void
    {
        $inner = new MockHttpClient(new MockResponse('1'));
        $client = $this->createClient((new TeamsHttpClientFactory($inner))->create());

        $result = $client->send('https://93.184.215.14/hook', new MessageText('t', ''));

        self::assertSame(DeliveryStatus::Accepted, $result->status);
        self::assertSame(1, $inner->getRequestsCount());
    }

    public function testGuardedClientDoesNotFollowRedirects(): void
    {
        $redirect = new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: https://10.0.0.1/']]);
        $inner = new MockHttpClient($redirect);
        $client = $this->createClient((new TeamsHttpClientFactory($inner))->create());

        $result = $client->send('https://93.184.215.14/hook', new MessageText('t', ''));

        self::assertSame([DeliveryStatus::Failed, 302], [$result->status, $result->httpStatus]);
        self::assertSame(1, $inner->getRequestsCount());
    }

    public function testReportsBlockedAddressAsNetworkError(): void
    {
        $client = $this->createClient((new TeamsHttpClientFactory(new MockHttpClient()))->create());

        $result = $client->send('https://127.0.0.1/hook?sig=abc', new MessageText('t', ''));

        self::assertSame([DeliveryStatus::Retry, 'network_error'], [$result->status, $result->reason]);
    }

    private function createClient(HttpClientInterface $http): TeamsClient
    {
        return new TeamsClient($http, new AdaptiveCardBuilder());
    }
}
