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
namespace MuckiTeamsPlugin\Exception;

/**
 * The message only carries the error code, never the input: it may contain the webhook URL.
 */
final class InvalidChannelException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode
    )
    {
        parent::__construct('Invalid Teams channel: ' . $errorCode);
    }
}
