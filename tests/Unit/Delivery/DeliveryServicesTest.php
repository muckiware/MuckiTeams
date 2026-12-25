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
namespace MuckiTeamsPlugin\tests\Unit\Delivery;

use Doctrine\DBAL\Connection;
use MuckiTeamsPlugin\Channel\ChannelStore;
use MuckiTeamsPlugin\Channel\DeliveryRecorder;
use MuckiTeamsPlugin\Channel\ChannelUsageFinder;
use MuckiTeamsPlugin\Controller\TeamsChannelController;
use MuckiTeamsPlugin\Delivery\TeamsClient;
use MuckiTeamsPlugin\Flow\SendTeamsMessageAction;
use MuckiTeamsPlugin\Flow\SensitiveEventGuard;
use MuckiTeamsPlugin\Flow\TemplateRenderer;
use MuckiTeamsPlugin\Message\MessageTextBuilder;
use MuckiTeamsPlugin\MessageQueue\SendTeamsMessageHandler;
use MuckiTeamsPlugin\Subscriber\ChannelDeleteGuardSubscriber;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Adapter\Twig\StringTemplateRenderer;
use Shopware\Core\System\Locale\LanguageLocaleCodeProvider;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\XmlFileLoader;
use Symfony\Component\HttpKernel\DependencyInjection\ResettableServicePass;
use Symfony\Component\HttpKernel\DependencyInjection\ServicesResetter;

final class DeliveryServicesTest extends TestCase
{
    public function testTeamsClientUsesTheGuardedClient(): void
    {
        $argument = $this->loadServices()->getDefinition(TeamsClient::class)->getArgument(0);

        self::assertSame('muwa_teams.http_client', (string) $argument);
    }

    /**
     * The guarded client caches resolved addresses, so long running workers have to reset it.
     */
    public function testGuardedClientIsResetBetweenMessages(): void
    {
        $container = $this->loadServices();
        $container->register('services_resetter', ServicesResetter::class)->setArguments([null, []]);

        (new ResettableServicePass())->process($container);

        $methods = $container->getDefinition('services_resetter')->getArgument(1);
        self::assertTrue($container->getDefinition('muwa_teams.http_client')->hasTag('kernel.reset'));
        self::assertSame(['?reset'], $methods['muwa_teams.http_client']);
    }

    /**
     * No autowiring: the logger has to be listed, so MuckiLogPlugin can decorate it.
     */
    public function testHandlerIsRegisteredWithBusAndLogger(): void
    {
        $definition = $this->loadServices()->getDefinition(SendTeamsMessageHandler::class);

        self::assertTrue($definition->hasTag('messenger.message_handler'));
        self::assertFalse($definition->isAutowired());
        self::assertSame(
            [ChannelStore::class, TeamsClient::class, DeliveryRecorder::class, 'messenger.default_bus', LoggerInterface::class],
            array_map(strval(...), $definition->getArguments())
        );
    }

    public function testFlowActionIsRegisteredForTheFlowBuilder(): void
    {
        $definition = $this->loadServices()->getDefinition(SendTeamsMessageAction::class);

        self::assertFalse($definition->isAutowired());
        self::assertSame([['priority' => 450, 'key' => 'action.teams.send']], $definition->getTag('flow.action'));
        self::assertSame(
            [
                TemplateRenderer::class, SensitiveEventGuard::class, 'mail_template.repository',
                'messenger.default_bus', LoggerInterface::class,
            ],
            array_map(strval(...), $definition->getArguments())
        );
    }

    public function testTemplateRendererIsWired(): void
    {
        $definition = $this->loadServices()->getDefinition(TemplateRenderer::class);

        self::assertSame(
            [
                StringTemplateRenderer::class, MessageTextBuilder::class, LanguageLocaleCodeProvider::class,
                'sales_channel.repository', 'event_dispatcher',
            ],
            array_map(strval(...), $definition->getArguments())
        );
    }

    public function testControllerIsPublicAndWired(): void
    {
        $definition = $this->loadServices()->getDefinition(TeamsChannelController::class);

        self::assertTrue($definition->isPublic());
        self::assertFalse($definition->isAutowired());
        self::assertSame(
            [
                ChannelStore::class, TeamsClient::class, DeliveryRecorder::class,
                LanguageLocaleCodeProvider::class, LoggerInterface::class,
            ],
            array_map(strval(...), $definition->getArguments())
        );
    }

    public function testDeleteGuardIsWired(): void
    {
        $container = $this->loadServices();
        $guard = $container->getDefinition(ChannelDeleteGuardSubscriber::class);
        $finder = $container->getDefinition(ChannelUsageFinder::class);

        self::assertTrue($guard->hasTag('kernel.event_subscriber'));
        self::assertSame([ChannelUsageFinder::class], array_map(strval(...), $guard->getArguments()));
        self::assertSame([Connection::class], array_map(strval(...), $finder->getArguments()));
    }

    private function loadServices(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $loader = new XmlFileLoader($container, new FileLocator(\dirname(__DIR__, 3) . '/src/Resources/config'));
        $loader->load('services.xml');

        return $container;
    }
}
