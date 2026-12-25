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

use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

use MuckiTeamsPlugin\Channel\ChannelUsageFinder;
use MuckiTeamsPlugin\Core\Content\TeamsChannel\TeamsChannelDefinition;

/**
 * Refuses to delete channels which are used by a flow. Every DAL write passes this event, so the entity API,
 * the sync API and repository calls are all covered.
 */
final class ChannelDeleteGuardSubscriber implements EventSubscriberInterface
{
    public const ERROR_CODE = 'MUWA_TEAMS_CHANNEL_IN_USE';

    private const MESSAGE = 'The Teams channel cannot be deleted, because these flows use it: {{ flows }}.';

    public function __construct(
        private readonly ChannelUsageFinder $usageFinder
    )
    {}

    public static function getSubscribedEvents(): array
    {
        return [PreWriteValidationEvent::class => 'onPreWriteValidation'];
    }

    public function onPreWriteValidation(PreWriteValidationEvent $event): void
    {
        $violations = new ConstraintViolationList();

        foreach ($event->getDeletedPrimaryKeys(TeamsChannelDefinition::ENTITY_NAME) as $primaryKey) {
            $channelId = Uuid::fromBytesToHex($primaryKey['id']);
            $flowNames = $this->usageFinder->findFlowNames($channelId);

            if ($flowNames !== []) {
                $violations->add($this->violation($channelId, $flowNames));
            }
        }

        if ($violations->count() > 0) {
            // The DAL throws the collected exceptions and rolls the whole write back
            $event->getExceptions()->add(new WriteConstraintViolationException($violations));
        }
    }

    /**
     * @param list<string> $flowNames
     */
    private function violation(string $channelId, array $flowNames): ConstraintViolation
    {
        $flows = '"' . implode('", "', $flowNames) . '"';

        return new ConstraintViolation(
            str_replace('{{ flows }}', $flows, self::MESSAGE),
            self::MESSAGE,
            ['{{ flows }}' => $flows, '{{ channelId }}' => $channelId],
            null,
            '/' . $channelId,
            $channelId,
            null,
            self::ERROR_CODE
        );
    }
}
