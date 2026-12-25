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
 * The stored webhook URL cannot be decrypted, e.g. after a change of APP_SECRET.
 * Carries neither the URL nor the cipher text.
 */
final class WebhookUrlUnreadableException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The stored webhook URL cannot be decrypted. Enter the URL of the channel again.');
    }
}
