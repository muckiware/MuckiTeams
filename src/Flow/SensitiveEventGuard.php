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

use Shopware\Core\Content\Flow\Dispatching\StorableFlow;

/**
 * Keeps secret links (password reset, sign-up confirmation) out of Teams channels.
 */
final class SensitiveEventGuard
{
    /**
     * Events whose data contains a secret link; needed where SensitiveMail is missing.
     */
    private const BLOCKED_EVENTS = [
        'user.recovery.request',
        'customer.recovery.request',
        'checkout.customer.double_opt_in_registration',
        'checkout.customer.double_opt_in_guest_order',
        'newsletter.register',
    ];

    /**
     * A string, because the class is missing in some supported Shopware versions.
     */
    private const SENSITIVE_ATTRIBUTE = 'Shopware\Core\Framework\Event\SensitiveMail';

    /**
     * An unknown class counts as sensitive, because it cannot be checked.
     */
    public function isSensitiveClass(string $class): bool
    {
        if (!class_exists($class)) {
            return true;
        }

        $reflection = new \ReflectionClass($class);
        do {
            if ($reflection->getAttributes(self::SENSITIVE_ATTRIBUTE) !== []) {
                return true;
            }
        } while ($reflection = $reflection->getParentClass());

        return false;
    }

    public function isSensitiveName(string $eventName): bool
    {
        return \in_array($eventName, self::BLOCKED_EVENTS, true);
    }

    public function isSensitiveFlow(StorableFlow $flow): bool
    {
        return $flow->getData('sensitive') || $this->isSensitiveName($flow->getName());
    }
}
