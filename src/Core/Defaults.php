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
namespace MuckiTeamsPlugin\Core;

final class Defaults
{
    /**
     * Context of every log call; MuckiLogPlugin writes it to var/log/teams.muwa.log.
     */
    public const DEFAULT_LOGGER_CONFIG = ['muwa', 'teams'];
}
