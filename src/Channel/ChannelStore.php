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
namespace MuckiTeamsPlugin\Channel;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Uuid\Uuid;

use MuckiTeamsPlugin\Core\Content\TeamsChannel\TeamsChannelCollection;
use MuckiTeamsPlugin\Core\Content\TeamsChannel\TeamsChannelEntity;
use MuckiTeamsPlugin\Exception\InvalidChannelException;
use MuckiTeamsPlugin\Exception\WebhookUrlUnreadableException;

/**
 * The only place which writes Teams channels: it validates the input and encrypts the webhook URL.
 */
final class ChannelStore
{
    private const NO_DELIVERY = [
        'lastDeliveryStatus' => null,
        'lastDeliveryReason' => null,
        'lastDeliveryHttpStatus' => null,
        'lastDeliveryAt' => null,
        'lastSuccessAt' => null,
    ];

    /**
     * @param EntityRepository<TeamsChannelCollection> $channelRepository
     */
    public function __construct(
        private readonly EntityRepository $channelRepository,
        private readonly WebhookUrlCipher $cipher,
        private readonly WebhookUrlValidator $validator
    )
    {}

    /**
     * Creates a channel without $id. An empty URL keeps the stored one of an existing channel.
     *
     * @throws InvalidChannelException
     */
    public function save(
        ?string $id,
        string $name,
        #[\SensitiveParameter] ?string $webhookUrl,
        Context $context
    ): string
    {
        $name = trim($name);
        $this->assertSavable($id, $name, $context);

        $payload = ['id' => $id ?? Uuid::randomHex(), 'name' => $name];
        if (trim($webhookUrl ?? '') !== '') {
            $payload['webhookUrl'] = $this->cipher->encrypt($this->validator->normalize($webhookUrl));
            // The last delivery belongs to the old URL
            $payload += $id === null ? [] : self::NO_DELIVERY;
        } elseif ($id === null) {
            throw new InvalidChannelException('URL_REQUIRED');
        }

        try {
            $this->write($payload, $id === null, $context);
        } catch (\Throwable $exception) {
            throw $this->mapWriteError($exception, $id, $context);
        }

        return $payload['id'];
    }

    public function get(string $id, Context $context): ?TeamsChannelEntity
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        return $this->channelRepository->search(new Criteria([$id]), $context)->getEntities()->first();
    }

    /**
     * @throws WebhookUrlUnreadableException
     */
    public function getWebhookUrl(TeamsChannelEntity $channel): string
    {
        return $this->cipher->decrypt($channel->getWebhookUrl());
    }

    /**
     * @return array<string, 'ok'|'unreadable'> Keyed by channel ID
     */
    public function getStatuses(Context $context): array
    {
        $statuses = [];
        foreach ($this->channelRepository->search(new Criteria(), $context)->getEntities() as $channel) {
            try {
                $this->getWebhookUrl($channel);
                $statuses[$channel->getId()] = 'ok';
            } catch (WebhookUrlUnreadableException) {
                $statuses[$channel->getId()] = 'unreadable';
            }
        }

        return $statuses;
    }

    /**
     * @throws InvalidChannelException
     */
    private function assertSavable(?string $id, string $name, Context $context): void
    {
        if ($name === '') {
            throw new InvalidChannelException('NAME_REQUIRED');
        }

        if ($id !== null && $this->get($id, $context) === null) {
            throw new InvalidChannelException('CHANNEL_NOT_FOUND');
        }

        if ($this->isNameTaken($name, $id, $context)) {
            throw new InvalidChannelException('NAME_TAKEN');
        }
    }

    /**
     * @param array<string, ?string> $payload
     */
    private function write(array $payload, bool $isNew, Context $context): void
    {
        // Name and URL are write protected outside of the system scope.
        $context->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($payload, $isNew): void {
            // No upsert: it would create a channel again which was deleted in the meantime.
            $isNew
                ? $this->channelRepository->create([$payload], $context)
                : $this->channelRepository->update([$payload], $context);
        });
    }

    /**
     * Drops the original exception of input errors, because it can quote the input.
     */
    private function mapWriteError(\Throwable $exception, ?string $id, Context $context): \Throwable
    {
        if ($this->isUniqueViolation($exception)) {
            return new InvalidChannelException('NAME_TAKEN');
        }

        if ($id !== null && $this->get($id, $context) === null) {
            return new InvalidChannelException('CHANNEL_NOT_FOUND');
        }

        // The name is the only input the DAL checks: the URL is already validated and encrypted.
        return $exception instanceof WriteException ? new InvalidChannelException('NAME_INVALID') : $exception;
    }

    private function isUniqueViolation(\Throwable $exception): bool
    {
        if ($exception instanceof WriteException) {
            foreach ($exception->getExceptions() as $inner) {
                if ($this->isUniqueViolation($inner)) {
                    return true;
                }
            }
        }

        return $exception instanceof UniqueConstraintViolationException;
    }

    private function isNameTaken(string $name, ?string $ownId, Context $context): bool
    {
        $criteria = (new Criteria())->addFilter(new EqualsFilter('name', $name))->setLimit(1);
        if ($ownId !== null) {
            $criteria->addFilter(new NotFilter(NotFilter::CONNECTION_AND, [new EqualsFilter('id', $ownId)]));
        }

        return $this->channelRepository->searchIds($criteria, $context)->firstId() !== null;
    }
}
