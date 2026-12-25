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
namespace MuckiTeamsPlugin\tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\WriteProtected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\LongTextField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

use MuckiTeamsPlugin\Core\Content\TeamsChannel\TeamsChannelDefinition;
use MuckiTeamsPlugin\Core\Defaults as PluginDefaults;

/**
 * Guards the protection flags of the Teams channel.
 * defineFields() is invoked via reflection, no Shopware bootstrap.
 */
final class TeamsChannelDefinitionTest extends TestCase
{
    private FieldCollection $fields;

    protected function setUp(): void
    {
        $reflectionMethod = new \ReflectionMethod(TeamsChannelDefinition::class, 'defineFields');

        $this->fields = $reflectionMethod->invoke(new TeamsChannelDefinition());
    }

    public function testEntityName(): void
    {
        self::assertSame('muwa_teams_channel', TeamsChannelDefinition::ENTITY_NAME);
    }

    public function testLoggerContext(): void
    {
        self::assertSame(['muwa', 'teams'], PluginDefaults::DEFAULT_LOGGER_CONFIG);
    }

    public function testNameAndUrlAreOnlyWritableInSystemScope(): void
    {
        foreach (['name', 'webhookUrl'] as $property) {
            $flag = $this->getField($property)->getFlag(WriteProtected::class);
            self::assertInstanceOf(WriteProtected::class, $flag);
            self::assertTrue($flag->isAllowed(Context::SYSTEM_SCOPE));
            self::assertFalse($flag->isAllowed(Context::CRUD_API_SCOPE));
            self::assertTrue($this->getField($property)->is(Required::class));
        }
    }

    public function testDeliveryFieldsAreOnlyWritableInSystemScope(): void
    {
        foreach (['lastDeliveryStatus', 'lastDeliveryReason', 'lastDeliveryHttpStatus', 'lastDeliveryAt', 'lastSuccessAt'] as $property) {
            $flag = $this->getField($property)->getFlag(WriteProtected::class);
            self::assertInstanceOf(WriteProtected::class, $flag, $property);
            self::assertTrue($flag->isAllowed(Context::SYSTEM_SCOPE));
            self::assertFalse($flag->isAllowed(Context::CRUD_API_SCOPE));
            self::assertFalse($this->getField($property)->is(Required::class));
        }
    }

    public function testUrlIsNotReadableThroughTheApi(): void
    {
        self::assertFalse($this->getField('webhookUrl')->is(ApiAware::class));
        self::assertTrue($this->getField('name')->is(ApiAware::class));
    }

    public function testUrlIsStoredAsLongText(): void
    {
        self::assertInstanceOf(LongTextField::class, $this->getField('webhookUrl'));
    }

    private function getField(string $propertyName): Field
    {
        /** @var Field $field */
        foreach ($this->fields as $field) {
            if ($field->getPropertyName() === $propertyName) {
                return $field;
            }
        }

        self::fail('Missing field: ' . $propertyName);
    }
}
