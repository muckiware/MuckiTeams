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
namespace MuckiTeamsPlugin\Core\Content\TeamsChannel;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;

/**
 * @extends EntityCollection<TeamsChannelEntity>
 */
final class TeamsChannelCollection extends EntityCollection
{
    protected function getExpectedClass(): string
    {
        return TeamsChannelEntity::class;
    }
}
