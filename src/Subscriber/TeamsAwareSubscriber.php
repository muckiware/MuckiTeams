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
namespace MuckiTeamsPlugin\Subscriber;

use MuckiTeamsPlugin\Flow\SensitiveEventGuard;
use MuckiTeamsPlugin\Flow\TeamsAware;
use Shopware\Core\Framework\Event\BusinessEventCollectorEvent;
use Shopware\Core\Framework\Event\BusinessEventDefinition;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Offers the Teams flow action for every mail trigger that carries no secret.
 */
final class TeamsAwareSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly SensitiveEventGuard $guard
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Late, so that the triggers of other plugins are already in the list
        return [BusinessEventCollectorEvent::NAME => ['onCollect', -1000]];
    }

    public function onCollect(BusinessEventCollectorEvent $event): void
    {
        foreach ($event->getCollection() as $definition) {
            if ($this->isAllowed($definition)) {
                $this->addTeamsAware($definition);
            }
        }
    }

    private function isAllowed(BusinessEventDefinition $definition): bool
    {
        return $definition->getAware('mailAware')
            && !$this->guard->isSensitiveName($definition->getName())
            && !$this->guard->isSensitiveClass($definition->getClass());
    }

    private function addTeamsAware(BusinessEventDefinition $definition): void
    {
        // Short name and class name, the same two forms BusinessEventCollector stores
        foreach (['teamsAware', TeamsAware::class] as $aware) {
            if (!$definition->getAware($aware)) {
                $definition->addAware($aware);
            }
        }
    }
}
