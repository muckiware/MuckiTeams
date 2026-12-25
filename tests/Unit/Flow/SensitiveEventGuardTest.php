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
namespace MuckiTeamsPlugin\tests\Unit\Flow;

use MuckiTeamsPlugin\Flow\SensitiveEventGuard;
use MuckiTeamsPlugin\tests\Unit\Flow\Fixture\ChildOfMarkedEvent;
use MuckiTeamsPlugin\tests\Unit\Flow\Fixture\MarkedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Flow\Dispatching\StorableFlow;
use Shopware\Core\Framework\Context;

#[CoversClass(SensitiveEventGuard::class)]
final class SensitiveEventGuardTest extends TestCase
{
    #[DataProvider('blockedNames')]
    public function testBlockedNames(string $name): void
    {
        self::assertTrue((new SensitiveEventGuard())->isSensitiveName($name));
    }

    public static function blockedNames(): array
    {
        return [
            ['user.recovery.request'], ['customer.recovery.request'],
            ['checkout.customer.double_opt_in_registration'], ['checkout.customer.double_opt_in_guest_order'],
            ['newsletter.register'],
        ];
    }

    public function testOtherNameIsNotBlocked(): void
    {
        self::assertFalse((new SensitiveEventGuard())->isSensitiveName('checkout.order.placed'));
    }

    public function testFlowWithSensitiveDataIsSensitive(): void
    {
        $flow = $this->flow('checkout.order.placed');
        $flow->setData('sensitive', true);

        self::assertTrue((new SensitiveEventGuard())->isSensitiveFlow($flow));
    }

    public function testFlowWithSensitiveDataAsNumberIsSensitive(): void
    {
        $flow = $this->flow('checkout.order.placed');
        $flow->setData('sensitive', 1);

        self::assertTrue((new SensitiveEventGuard())->isSensitiveFlow($flow));
    }

    public function testFlowWithBlockedNameIsSensitive(): void
    {
        self::assertTrue((new SensitiveEventGuard())->isSensitiveFlow($this->flow('user.recovery.request')));
    }

    public function testOtherFlowIsNotSensitive(): void
    {
        $flow = $this->flow('checkout.order.placed');
        self::assertFalse((new SensitiveEventGuard())->isSensitiveFlow($flow));

        $flow->setData('sensitive', false);
        self::assertFalse((new SensitiveEventGuard())->isSensitiveFlow($flow));
    }

    public function testAttributeIsFoundOnClassAndParent(): void
    {
        if (!class_exists('Shopware\Core\Framework\Event\SensitiveMail')) {
            self::markTestSkipped('SensitiveMail does not exist in this Shopware version.');
        }

        $guard = new SensitiveEventGuard();

        self::assertTrue($guard->isSensitiveClass(MarkedEvent::class));
        self::assertTrue($guard->isSensitiveClass(ChildOfMarkedEvent::class));
    }

    public function testUnmarkedClassIsNotSensitive(): void
    {
        self::assertFalse((new SensitiveEventGuard())->isSensitiveClass(\stdClass::class));
    }

    public function testUnknownClassCountsAsSensitive(): void
    {
        self::assertTrue((new SensitiveEventGuard())->isSensitiveClass('Acme\MissingEvent'));
    }

    private function flow(string $name): StorableFlow
    {
        return new StorableFlow($name, Context::createDefaultContext());
    }
}
