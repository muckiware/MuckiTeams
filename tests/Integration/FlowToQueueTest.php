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
namespace MuckiTeamsPlugin\tests\Integration;

use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Flow\Dispatching\BufferedFlowExecutor;
use Shopware\Core\Content\MailTemplate\Service\Event\MailBeforeValidateEvent;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\QueueTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

use MuckiTeamsPlugin\Core\Defaults as PluginDefaults;
use MuckiTeamsPlugin\MessageQueue\SendTeamsMessage;
use MuckiTeamsPlugin\tests\Integration\Fixture\ServerAlertEvent;

/**
 * From the trigger through a stored flow to the stored queue message, and once through the worker.
 * Nothing is sent: the channel does not exist, and mails are stopped before they are built.
 */
final class FlowToQueueTest extends TestCase
{
    use IntegrationTestBehaviour;
    use QueueTestBehaviour;

    private const CHANNEL_ID = '0197f3c2a1b27c3d8e4f5a6b7c8d9e0f';

    private TestHandler $logs;

    /** @var list<string> subjects of the mails the core wanted to send */
    private array $mails = [];

    private \Closure $mailListener;

    #[Before]
    public function observeLogsAndMails(): void
    {
        $this->logs = new TestHandler();
        $this->logger()->pushHandler($this->logs);

        $this->mailListener = function (MailBeforeValidateEvent $event): void {
            $this->mails[] = $event->getData()['subject'];
            $event->stopPropagation();
        };
        static::getContainer()->get('event_dispatcher')->addListener(MailBeforeValidateEvent::class, $this->mailListener);
    }

    #[After]
    public function stopObserving(): void
    {
        $this->logger()->popHandler();
        static::getContainer()->get('event_dispatcher')->removeListener(MailBeforeValidateEvent::class, $this->mailListener);
    }

    /**
     * The event has no sales channel, order or customer, and Muckidrive runs this without the checkout bundle.
     */
    public function testTriggerQueuesTheRenderedTemplate(): void
    {
        $templateId = $this->createTemplate('Alert on {{ serverName }}', 'Disk of {{ serverName }} is full & slow.');
        $this->createFlow([['action.teams.send', $this->teamsConfig($templateId)]]);

        $this->trigger(new ServerAlertEvent(['serverName' => 'web-01']));

        self::assertSame([[
            'channelId' => self::CHANNEL_ID,
            'title' => 'Alert on web-01',
            'text' => 'Disk of web-01 is full & slow.',
            'eventName' => ServerAlertEvent::NAME,
            'attempt' => 1,
        ]], $this->queuedMessages());
        self::assertSame([], $this->pluginLogs());
    }

    public function testWorkerHandlesTheStoredMessage(): void
    {
        // Without the channel there is no URL, so the handler cannot send a request
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM `muwa_teams_channel`'));
        $this->createFlow([['action.teams.send', $this->teamsConfig($this->createTemplate('Alert', 'Text'))]]);
        $this->trigger(new ServerAlertEvent([]));
        self::assertCount(1, $this->queuedMessages());

        $this->runWorker();

        self::assertSame([[
            Level::Error,
            sprintf(
                'Teams message failed: channel "%s", event "%s", HTTP -, attempt 1, reason channel_missing',
                self::CHANNEL_ID,
                ServerAlertEvent::NAME
            ),
        ]], $this->pluginLogs());
        self::assertSame([], $this->queuedMessages());
    }

    public function testActionsAfterAFailingTeamsActionStillRun(): void
    {
        $templateId = $this->createTemplate('Alert on {{ serverName }}', 'Text');
        $this->createFlow([
            ['action.teams.send', $this->teamsConfig(Uuid::randomHex())],
            ['action.mail.send', ['mailTemplateId' => $templateId, 'recipient' => ['type' => 'default', 'data' => []]]],
            ['action.teams.send', $this->teamsConfig($templateId)],
        ]);

        $this->trigger(new ServerAlertEvent(['serverName' => 'web-01']));

        $logs = $this->pluginLogs();
        self::assertCount(1, $logs);
        self::assertSame(Level::Error, $logs[0][0]);
        self::assertStringContainsString('not found', $logs[0][1]);
        self::assertCount(1, $this->mails);
        self::assertSame(['Alert on web-01'], array_column($this->queuedMessages(), 'title'));
    }

    /**
     * The administration does not offer the action for this trigger, but the API or SQL can still store it.
     */
    public function testSensitiveTriggerQueuesNothing(): void
    {
        $templateId = $this->createTemplate('Reset {{ resetUrl }}', '{{ resetUrl }}');
        $this->createFlow([['action.teams.send', $this->teamsConfig($templateId)]], 'user.recovery.request');

        $this->trigger(new ServerAlertEvent(['resetUrl' => 'https://example.com/secret-hash'], 'user.recovery.request'));

        self::assertSame([], $this->queuedMessages());
        // The log proves that the action ran and refused the event
        self::assertSame(
            [[Level::Warning, 'Teams message not queued: event "user.recovery.request" is sensitive']],
            $this->pluginLogs()
        );
    }

    public function testVariableTheEventDoesNotProvideIsLogged(): void
    {
        $templateId = $this->createTemplate('Order {{ orderNumber }}', 'Text');
        $this->createFlow([['action.teams.send', $this->teamsConfig($templateId)]]);

        $this->trigger(new ServerAlertEvent(['serverName' => 'web-01']));

        self::assertSame([], $this->queuedMessages());
        $logs = $this->pluginLogs();
        self::assertCount(1, $logs);
        self::assertSame(Level::Error, $logs[0][0]);
        self::assertStringContainsString($templateId, $logs[0][1]);
        self::assertStringContainsString('Variable "orderNumber" does not exist', $logs[0][1]);
    }

    private function trigger(ServerAlertEvent $event): void
    {
        static::getContainer()->get('event_dispatcher')->dispatch($event, $event->getName());

        // Shopware 6.7 can buffer flows until the request ends (default in 6.8)
        if (class_exists(BufferedFlowExecutor::class)) {
            static::getContainer()->get(BufferedFlowExecutor::class)->executeBufferedFlows();
        }
    }

    private function createTemplate(string $subject, string $text): string
    {
        $id = Uuid::randomHex();
        static::getContainer()->get('mail_template.repository')->create([[
            'id' => $id,
            'mailTemplateTypeId' => Uuid::fromBytesToHex(
                $this->connection()->fetchOne('SELECT `id` FROM `mail_template_type` LIMIT 1')
            ),
            'senderName' => 'Test',
            'subject' => $subject,
            'contentPlain' => $text,
            'contentHtml' => $text,
        ]], Context::createDefaultContext());

        return $id;
    }

    /**
     * @return array<string, string>
     */
    private function teamsConfig(string $templateId): array
    {
        return [
            'teamsChannelId' => self::CHANNEL_ID,
            'mailTemplateId' => $templateId,
            'messageContent' => 'subject_and_text',
        ];
    }

    /**
     * @param list<array{string, array<string, mixed>}> $actions name and config
     */
    private function createFlow(array $actions, string $eventName = ServerAlertEvent::NAME): void
    {
        $flowId = Uuid::randomBytes();
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s.v');

        $this->connection()->insert('flow', [
            'id' => $flowId,
            'name' => 'MuckiTeams test',
            'event_name' => $eventName,
            'active' => 1,
            'created_at' => $now,
        ]);
        foreach ($actions as $index => [$name, $config]) {
            $this->connection()->insert('flow_sequence', [
                'id' => Uuid::randomBytes(),
                'flow_id' => $flowId,
                'action_name' => $name,
                'config' => json_encode($config, JSON_THROW_ON_ERROR),
                'position' => $index + 1,
                'created_at' => $now,
            ]);
        }

        static::getContainer()->get(EntityIndexerRegistry::class)->index(false, [], ['flow.indexer']);
    }

    /**
     * @return list<array<string, mixed>> bodies of the stored Teams messages
     */
    private function queuedMessages(): array
    {
        $bodies = [];
        foreach ($this->connection()->fetchAllAssociative('SELECT `headers`, `body` FROM `messenger_messages`') as $row) {
            $type = json_decode($row['headers'], true, 512, JSON_THROW_ON_ERROR)['type'] ?? null;
            if ($type === SendTeamsMessage::class) {
                $bodies[] = json_decode($row['body'], true, 512, JSON_THROW_ON_ERROR);
            }
        }

        return $bodies;
    }

    /**
     * @return list<array{Level, string}> level and message
     */
    private function pluginLogs(): array
    {
        $logs = [];
        foreach ($this->logs->getRecords() as $record) {
            if ($record->context === PluginDefaults::DEFAULT_LOGGER_CONFIG) {
                $logs[] = [$record->level, $record->message];
            }
        }

        return $logs;
    }

    private function logger(): Logger
    {
        $logger = static::getContainer()->get('logger');
        self::assertInstanceOf(Logger::class, $logger);

        return $logger;
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }
}
