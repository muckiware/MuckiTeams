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

enum DeliveryStatus: string
{
    case Accepted = 'accepted';
    case Retry = 'retry';
    case Failed = 'failed';
}
