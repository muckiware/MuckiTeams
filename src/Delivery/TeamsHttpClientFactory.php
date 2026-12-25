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

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Creates the HTTP client for webhook calls. It refuses private networks and has no logger,
 * because the request URL is a secret.
 */
final readonly class TeamsHttpClientFactory
{
    /**
     * Own list, because older Symfony versions have fewer default subnets.
     */
    public const BLOCKED_SUBNETS = [
        '127.0.0.0/8',
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
        '169.254.0.0/16',
        '100.64.0.0/10',
        '0.0.0.0/8',
        '192.0.2.0/24',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
        '::/128',
        '::1/128',
        '::/96',
        '::ffff:0:0/96',
        'fc00::/7',
        'fe80::/10',
        'fec0::/10',
        'ff00::/8',
        '2001::/32',
        '2001:2::/48',
        '2001:10::/28',
        '2001:db8::/32',
        '2002::/16',
        '64:ff9b::/96',
        '64:ff9b:1::/48',
    ];

    /**
     * @param HttpClientInterface|null $transport replaces the real transport in tests
     */
    public function __construct(private ?HttpClientInterface $transport = null)
    {}

    /**
     * All ranges a webhook must not point to; WebhookUrlValidator uses the same list.
     *
     * @return list<string>
     */
    public static function blockedSubnets(): array
    {
        return array_values(array_unique([...IpUtils::PRIVATE_SUBNETS, ...self::BLOCKED_SUBNETS]));
    }

    public function create(): HttpClientInterface
    {
        return new NoPrivateNetworkHttpClient($this->transport ?? HttpClient::create(), self::blockedSubnets());
    }
}
