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

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CreatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\WriteProtected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\LongTextField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\UpdatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

final class TeamsChannelDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'muwa_teams_channel';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    public function getEntityClass(): string
    {
        return TeamsChannelEntity::class;
    }

    public function getCollectionClass(): string
    {
        return TeamsChannelCollection::class;
    }

    /**
     * Name and webhook URL are only writable in system scope: writes run through the plugin's own
     * routes, which validate the input and encrypt the URL. The URL is never exposed by the API.
     * The fields of the last delivery are written by DeliveryRecorder and reset by ChannelStore.
     */
    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new Required(), new PrimaryKey()),
            (new StringField('name', 'name'))->addFlags(new Required(), new WriteProtected(Context::SYSTEM_SCOPE)),
            (new LongTextField('webhook_url', 'webhookUrl'))
                ->removeFlag(ApiAware::class)
                ->addFlags(new Required(), new WriteProtected(Context::SYSTEM_SCOPE)),
            (new StringField('last_delivery_status', 'lastDeliveryStatus', 16))
                ->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new StringField('last_delivery_reason', 'lastDeliveryReason', 32))
                ->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new IntField('last_delivery_http_status', 'lastDeliveryHttpStatus'))
                ->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new DateTimeField('last_delivery_at', 'lastDeliveryAt'))
                ->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new DateTimeField('last_success_at', 'lastSuccessAt'))
                ->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            new CreatedAtField(),
            new UpdatedAtField(),
        ]);
    }
}
