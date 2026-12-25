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
namespace MuckiTeamsPlugin\tests\Unit\Subscriber;

use MuckiTeamsPlugin\Flow\SensitiveEventGuard;
use MuckiTeamsPlugin\Flow\TeamsAware;
use MuckiTeamsPlugin\Subscriber\TeamsAwareSubscriber;
use MuckiTeamsPlugin\tests\Unit\Flow\Fixture\MarkedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Event\BusinessEventCollectorEvent;
use Shopware\Core\Framework\Event\BusinessEventCollectorResponse;
use Shopware\Core\Framework\Event\BusinessEventDefinition;

#[CoversClass(TeamsAwareSubscriber::class)]
final class TeamsAwareSubscriberTest extends TestCase
{
    public function testMailAwareTriggerBecomesTeamsAware(): void
    {
        $definition = $this->collect('checkout.order.placed', ['mailAware']);

        // 'teamsAware' is what FlowActionCollector derives from the requirement TeamsAware::class
        self::assertTrue($definition->getAware('teamsAware'));
        self::assertTrue($definition->getAware(TeamsAware::class));
    }

    public function testEntriesAreNotDuplicated(): void
    {
        $definition = $this->collect('checkout.order.placed', ['mailAware', 'teamsAware', TeamsAware::class]);

        self::assertSame(['mailAware', 'teamsAware', TeamsAware::class], $definition->getVars()['aware']);
    }

    public function testTriggerWithoutMailAwareStaysUnchanged(): void
    {
        self::assertFalse($this->collect('checkout.order.placed', ['orderAware'])->getAware('teamsAware'));
    }

    public function testBlockedNameStaysUnchanged(): void
    {
        $definition = $this->collect('user.recovery.request', ['mailAware']);

        self::assertFalse($definition->getAware('teamsAware'));
        self::assertFalse($definition->getAware(TeamsAware::class));
    }

    public function testMissingClassStaysUnchanged(): void
    {
        $definition = $this->collect('acme.missing', ['mailAware'], 'Acme\MissingEvent');

        self::assertFalse($definition->getAware('teamsAware'));
    }

    public function testClassMarkedAsSensitiveMailStaysUnchanged(): void
    {
        if (!class_exists('Shopware\Core\Framework\Event\SensitiveMail')) {
            self::markTestSkipped('SensitiveMail does not exist in this Shopware version.');
        }

        $definition = $this->collect('acme.marked', ['mailAware'], MarkedEvent::class);

        self::assertFalse($definition->getAware('teamsAware'));
        self::assertFalse($definition->getAware(TeamsAware::class));
    }

    public function testRunsAfterOtherSubscribers(): void
    {
        self::assertSame(
            [BusinessEventCollectorEvent::NAME => ['onCollect', -1000]],
            TeamsAwareSubscriber::getSubscribedEvents()
        );
    }

    /**
     * @param list<string> $aware
     */
    private function collect(string $name, array $aware, string $class = \stdClass::class): BusinessEventDefinition
    {
        $definition = new BusinessEventDefinition($name, $class, [], $aware);
        $response = new BusinessEventCollectorResponse();
        $response->set($name, $definition);

        $subscriber = new TeamsAwareSubscriber(new SensitiveEventGuard());
        $subscriber->onCollect(new BusinessEventCollectorEvent($response, Context::createDefaultContext()));

        return $definition;
    }
}
