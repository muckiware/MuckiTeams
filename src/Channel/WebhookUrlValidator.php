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
namespace MuckiTeamsPlugin\Channel;

use Symfony\Component\HttpFoundation\IpUtils;

use MuckiTeamsPlugin\Delivery\TeamsHttpClientFactory;
use MuckiTeamsPlugin\Exception\InvalidChannelException;

/**
 * Accepts only HTTPS URLs without credentials which do not point to a local, private or reserved address.
 * Host names are not resolved.
 */
final class WebhookUrlValidator
{
    private const MAX_LENGTH = 2048;

    private const BLOCKED_SUFFIXES = ['.localhost', '.local', '.internal'];

    /**
     * @throws InvalidChannelException
     */
    public function normalize(#[\SensitiveParameter] string $url): string
    {
        $url = trim($url);
        $parts = filter_var($url, FILTER_VALIDATE_URL) === false ? false : parse_url($url);

        if (\strlen($url) > self::MAX_LENGTH
            || $parts === false
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user'])
            || isset($parts['pass'])
            || !$this->isPublicHost($parts['host'] ?? '')
        ) {
            throw new InvalidChannelException('URL_INVALID');
        }

        return $url;
    }

    private function isPublicHost(string $host): bool
    {
        $host = rtrim(strtolower(trim($host, '[]')), '.');
        if ($host === '' || $host === 'localhost') {
            return false;
        }

        foreach (self::BLOCKED_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return false;
            }
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            // Not filter_var: its ranges differ between PHP versions. IpUtils compares the packed address.
            return !IpUtils::checkIp($host, TeamsHttpClientFactory::blockedSubnets());
        }

        // A numeric last label is an IP address in another notation, e.g. 127.1 or 0x7f000001.
        return preg_match('/(^|\.)(\d+|0x[0-9a-f]*)$/', $host) !== 1;
    }
}
