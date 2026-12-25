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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use MuckiTeamsPlugin\Channel\WebhookUrlValidator;
use MuckiTeamsPlugin\Exception\InvalidChannelException;

final class WebhookUrlValidatorTest extends TestCase
{
    public function testTrimsPastedUrl(): void
    {
        self::assertSame(
            'https://example.com/hook?sig=a%2Fb',
            (new WebhookUrlValidator())->normalize("  https://example.com/hook?sig=a%2Fb\n")
        );
    }

    #[DataProvider('validUrls')]
    public function testAccepts(string $url): void
    {
        self::assertSame($url, (new WebhookUrlValidator())->normalize($url));
    }

    public static function validUrls(): array
    {
        return [
            ['https://prod-12.westeurope.logic.azure.com:443/workflows/abc/invoke?api-version=2016-06-01&sig=x_y-z'],
            ['https://93.184.215.14/hook'],
            ['https://8.8.8.8/hook'],
            ['https://100.63.255.255/hook'],
            ['https://[2620:1ec:bdf::67]/hook'],
            ['https://[2606:2800:21f:cb07:6820:80da:af6b:8b2c]/hook'],
            ['https://localhost.example.com/hook'],
        ];
    }

    public function testLengthIsLimitedAfterTrimming(): void
    {
        $longest = str_pad('https://example.com/', 2048, 'a');
        self::assertSame($longest, (new WebhookUrlValidator())->normalize('  ' . $longest . "\n"));

        $this->expectExceptionObject(new InvalidChannelException('URL_INVALID'));
        (new WebhookUrlValidator())->normalize($longest . 'a');
    }

    #[DataProvider('invalidUrls')]
    public function testRejects(string $url): void
    {
        $this->expectExceptionObject(new InvalidChannelException('URL_INVALID'));
        (new WebhookUrlValidator())->normalize($url);
    }

    public static function invalidUrls(): array
    {
        return [
            ['http://example.com/hook'], ['https://user:pw@example.com/hook'], ['https://localhost/hook'],
            ['https://foo.local/hook'], ['https://foo.internal/hook'], ['https://127.0.0.1/hook'],
            ['https://10.0.0.5/hook'], ['https://[::1]/hook'], ['https://169.254.169.254/x'], ['not a url'],
            [''], ['https://user@example.com/hook'], ['https://LOCALHOST./hook'], ['https://foo.localhost/hook'],
            ['https://192.168.1.1/hook'], ['https://[fd00::1]/hook'], ['https://[::ffff:127.0.0.1]/hook'],
            // IPv4-mapped IPv6 in other notations, also with a public address inside
            ['https://[::ffff:7f00:1]/hook'], ['https://[0:0:0:0:0:ffff:7f00:1]/hook'],
            ['https://[::FFFF:7F00:1]/hook'], ['https://[::ffff:10.0.0.5]/hook'], ['https://[::ffff:93.184.215.14]/hook'],
            // Ranges the HTTP client blocks, but filter_var does not in every PHP version
            ['https://100.64.0.1/hook'], ['https://192.0.2.1/hook'], ['https://198.18.0.1/hook'],
            ['https://198.51.100.1/hook'], ['https://203.0.113.1/hook'], ['https://[2001:db8::1]/hook'],
            ['https://[2001:10::1]/hook'], ['https://[2002:7f00:1::1]/hook'], ['https://[64:ff9b::7f00:1]/hook'],
            ['https://[fec0::1]/hook'], ['https://[::127.0.0.1]/hook'], ['https://[::]/hook'],
            // Multicast
            ['https://224.0.0.1/hook'], ['https://239.255.255.250/hook'], ['https://[ff02::1]/hook'],
            // Short, decimal and hex notations which HTTP clients resolve to 127.0.0.1
            ['https://127.1/hook'], ['https://2130706433/hook'], ['https://0x7f000001/hook'],
        ];
    }
}
