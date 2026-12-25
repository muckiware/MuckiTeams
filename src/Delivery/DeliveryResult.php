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

/**
 * Outcome of one delivery attempt. It never holds the webhook URL or an exception message.
 */
final readonly class DeliveryResult
{
    public const REASON_OK = 'ok';
    public const REASON_THROTTLED = 'throttled';
    public const REASON_HTTP_ERROR = 'http_error';
    public const REASON_NETWORK_ERROR = 'network_error';

    public function __construct(
        public DeliveryStatus $status,
        public ?int $httpStatus,
        public string $reason
    )
    {}
}
