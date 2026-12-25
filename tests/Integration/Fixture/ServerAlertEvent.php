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
namespace MuckiTeamsPlugin\tests\Integration\Fixture;

use Shopware\Core\Content\Flow\Dispatching\Aware\ScalarValuesAware;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Event\EventData\EventDataCollection;
use Shopware\Core\Framework\Event\EventData\MailRecipientStruct;
use Shopware\Core\Framework\Event\FlowEventAware;
use Shopware\Core\Framework\Event\MailAware;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Trigger of a service without a shop: no sales channel, no order, no customer.
 */
final class ServerAlertEvent extends Event implements FlowEventAware, MailAware, ScalarValuesAware
{
    public const NAME = 'muwa_teams_test.server.alert';

    /**
     * @param array<string, scalar> $values
     */
    public function __construct(
        private readonly array $values,
        private readonly string $name = self::NAME
    )
    {}

    public function getName(): string
    {
        return $this->name;
    }

    public function getContext(): Context
    {
        return Context::createDefaultContext();
    }

    public static function getAvailableData(): EventDataCollection
    {
        return new EventDataCollection();
    }

    public function getMailStruct(): MailRecipientStruct
    {
        return new MailRecipientStruct(['ops@example.com' => 'Ops']);
    }

    public function getSalesChannelId(): ?string
    {
        return null;
    }

    /**
     * @return array<string, scalar>
     */
    public function getValues(): array
    {
        return $this->values;
    }
}
