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
namespace MuckiTeamsPlugin\Flow;

/**
 * Requirement of the Teams flow action; the core derives the name "teamsAware" from it.
 *
 * Deliberately without #[IsFlowEventAware]; TeamsAwareSubscriber adds the flag after asking SensitiveEventGuard.
 * This only filters what is offered: app events bring their own aware list and could name it themselves,
 * so the runtime check in SendTeamsMessageAction is the safety net.
 */
interface TeamsAware
{
}
