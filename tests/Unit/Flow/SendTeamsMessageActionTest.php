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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Shopware\Core\Content\Flow\Dispatching\DelayableAction;
use Shopware\Core\Content\Flow\Dispatching\StorableFlow;
use Shopware\Core\Content\MailTemplate\MailTemplateEntity;
use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Adapter\Twig\StringTemplateRenderer;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;

use MuckiTeamsPlugin\Flow\SendTeamsMessageAction;
use MuckiTeamsPlugin\Flow\SensitiveEventGuard;
use MuckiTeamsPlugin\Flow\TeamsAware;
use MuckiTeamsPlugin\MessageQueue\SendTeamsMessage;
use MuckiTeamsPlugin\tests\Unit\Flow\Fixture\RendererFactory;

/**
 * Real renderer and guard, faked repositories, bus and logger.
 */
#[CoversClass(SendTeamsMessageAction::class)]
final class SendTeamsMessageActionTest extends TestCase
{
    use RendererFactory;

    private string $channelId;

    private string $templateId;

    private ?MailTemplateEntity $template = null;

    private ?\Throwable $dispatchError = null;

    /** @var \ArrayObject<int, \Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria> */
    private \ArrayObject $templateSearches;

    /** @var list<object> */
    private array $dispatched = [];

    /** @var AbstractLogger&object{entries: list<array{level: mixed, message: string, context: array<mixed>}>} */
    private AbstractLogger $logger;

    protected function setUp(): void
    {
        $this->channelId = Uuid::randomHex();
        $this->template = $this->mailTemplate('Order {{ orderNumber }}', 'Body {{ orderNumber }}');
        $this->templateId = $this->template->getId();
        $this->templateSearches = new \ArrayObject();
        $this->logger = new class () extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
            public array $entries = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->entries[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };
    }

    public function testFlowActionContract(): void
    {
        $action = $this->action();

        self::assertInstanceOf(DelayableAction::class, $action);
        self::assertSame('action.teams.send', SendTeamsMessageAction::getName());
        self::assertSame([TeamsAware::class], $action->requirements());
    }

    public function testMessageIsQueuedOnce(): void
    {
        $this->action()->handleFlow($this->flow(['messageContent' => 'subject_and_text']));

        self::assertEquals(
            [new SendTeamsMessage($this->channelId, 'Order 10001', 'Body 10001', 'checkout.order.placed', 1)],
            $this->dispatched
        );
        self::assertSame([], $this->logger->entries);
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('subjectOnlyConfigs')]
    public function testTextIsOnlySentWhenConfigured(array $config): void
    {
        $this->action()->handleFlow($this->flow($config));

        self::assertCount(1, $this->dispatched);
        self::assertInstanceOf(SendTeamsMessage::class, $this->dispatched[0]);
        self::assertSame('', $this->dispatched[0]->text);
    }

    public static function subjectOnlyConfigs(): array
    {
        return [
            'missing' => [[]],
            'subject' => [['messageContent' => 'subject']],
            'unknown' => [['messageContent' => 'everything']],
        ];
    }

    public function testSensitiveFlowIsNeitherLoadedNorSent(): void
    {
        $flow = $this->flow([], 'user.recovery.request');

        $this->action()->handleFlow($flow);

        self::assertCount(0, $this->templateSearches);
        self::assertSame([], $this->dispatched);
        $this->assertLog('warning', 'Teams message not queued: event "user.recovery.request" is sensitive');
    }

    public function testFlowWithSensitiveDataIsNotSent(): void
    {
        $flow = $this->flow();
        $flow->setData('sensitive', true);

        $this->action()->handleFlow($flow);

        self::assertSame([], $this->dispatched);
        $this->assertLog('warning', 'Teams message not queued: event "checkout.order.placed" is sensitive');
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('incompleteConfigs')]
    public function testIncompleteConfigIsLogged(array $config): void
    {
        $this->action()->handleFlow($this->flow($config));

        self::assertCount(0, $this->templateSearches);
        self::assertSame([], $this->dispatched);
        $this->assertLog('error', 'Teams message not queued: event "checkout.order.placed", channel or mail template is not configured');
    }

    public static function incompleteConfigs(): array
    {
        return [
            'no channel' => [['teamsChannelId' => null]],
            'empty channel' => [['teamsChannelId' => '']],
            'no template' => [['mailTemplateId' => null]],
            'template is no ID' => [['mailTemplateId' => ['x']]],
        ];
    }

    public function testDeletedTemplateIsLogged(): void
    {
        $this->template = null;

        $this->action()->handleFlow($this->flow());

        self::assertSame([], $this->dispatched);
        $this->assertLog('error', sprintf(
            'Teams message not queued: event "checkout.order.placed", mail template "%s" not found',
            $this->templateId
        ));
    }

    public function testEmptyTitleIsLogged(): void
    {
        $this->template = $this->mailTemplate("  {# nothing #} \n ", 'Body');
        $this->template->setId($this->templateId);

        $this->action()->handleFlow($this->flow());

        self::assertSame([], $this->dispatched);
        $this->assertLog('error', sprintf(
            'Teams message not queued: event "checkout.order.placed", mail template "%s" has an empty subject',
            $this->templateId
        ));
    }

    #[DataProvider('harmlessRenderErrors')]
    public function testRenderErrorIsLoggedWithItsMessage(string $subject, string $expected): void
    {
        $this->template = $this->mailTemplate($subject, '');

        $this->action()->handleFlow($this->flow());

        self::assertSame([], $this->dispatched);
        self::assertStringContainsString($expected, $this->assertOneLog('error'));
        self::assertStringContainsString($this->templateId, $this->logger->entries[0]['message']);
    }

    public static function harmlessRenderErrors(): array
    {
        return [
            'unknown variable' => ['{{ x }}', 'Variable "x" does not exist'],
        ];
    }

    /**
     * Shopware 6.6 throws a subclass of AdapterException; its message is built here to run on every version.
     */
    public function testUnknownVariableOfShopware66IsLoggedWithItsMessage(): void
    {
        $exception = new class (
            400,
            'FRAMEWORK__STRING_TEMPLATE_RENDERING_FAILED',
            'Failed rendering string template using Twig: {{ message }}',
            ['message' => 'Variable "x" does not exist in "abc" at line 1.']
        ) extends AdapterException {
        };
        $twig = $this->createMock(StringTemplateRenderer::class);
        $twig->method('render')->willThrowException($exception);

        $this->action($twig)->handleFlow($this->flow());

        $this->assertLog('error', sprintf(
            'Teams message not queued: event "checkout.order.placed", rendering mail template "%s" threw '
            . 'Failed rendering string template using Twig: Variable "x" does not exist in "abc" at line 1.',
            $this->templateId
        ));
    }

    #[DataProvider('revealingRenderErrors')]
    public function testRenderErrorWhichMayContainDataIsLoggedWithoutMessage(string $subject): void
    {
        $this->template = $this->mailTemplate($subject, '');

        $this->action()->handleFlow($this->flow());

        self::assertSame([], $this->dispatched);
        $this->assertLog('error', sprintf(
            'Teams message not queued: event "checkout.order.placed", rendering mail template "%s" threw %s (%s)',
            $this->templateId,
            AdapterException::renderingTemplateFailed('')::class,
            'FRAMEWORK__STRING_TEMPLATE_RENDERING_FAILED'
        ));
    }

    public function testSyntaxErrorIsLoggedWithoutMessage(): void
    {
        $this->template = $this->mailTemplate('{% if %}', '');
        $this->template->setId($this->templateId);

        $this->action()->handleFlow($this->flow());

        self::assertSame([], $this->dispatched);
        $this->assertLog('error', sprintf(
            'Teams message not queued: event "checkout.order.placed", rendering mail template "%s" threw %s (%s)',
            $this->templateId,
            AdapterException::invalidTemplateSyntax('')::class,
            'FRAMEWORK__INVALID_TEMPLATE_SYNTAX'
        ));
    }

    public static function revealingRenderErrors(): array
    {
        return [
            'value of a variable' => ['{{ orderNumber.foo }}'],
            'keys of a list' => ['{{ recipients.foo }}'],
            'value as attribute name' => ['{{ attribute(salesChannel, email) }}'],
            'number as attribute name' => ['{{ attribute(salesChannel, orderNumber) }}'],
            'null attribute' => ['{{ salesChannel.name }}'],
        ];
    }

    public function testDispatchErrorIsLoggedWithItsClassOnly(): void
    {
        $this->dispatchError = new TransportException('dsn with password');

        $this->action()->handleFlow($this->flow());

        $this->assertLog('error', 'Teams message not queued: event "checkout.order.placed", ' . TransportException::class . ' was thrown');
    }

    public function testLineBreaksInLoggedValuesAreReplaced(): void
    {
        $this->action()->handleFlow($this->flow(['teamsChannelId' => null], "forged\r\nline"));

        $this->assertLog('error', 'Teams message not queued: event "forged line", channel or mail template is not configured');
    }

    private function assertLog(string $level, string $message): void
    {
        self::assertSame([['level' => $level, 'message' => $message, 'context' => ['muwa', 'teams']]], $this->logger->entries);
    }

    private function assertOneLog(string $level): string
    {
        self::assertCount(1, $this->logger->entries);
        self::assertSame($level, $this->logger->entries[0]['level']);
        self::assertSame(['muwa', 'teams'], $this->logger->entries[0]['context']);
        self::assertStringContainsString('event "checkout.order.placed"', $this->logger->entries[0]['message']);

        return $this->logger->entries[0]['message'];
    }

    /**
     * @param array<string, mixed> $config overrides of a complete configuration, null removes a key
     */
    private function flow(array $config = [], string $eventName = 'checkout.order.placed'): StorableFlow
    {
        $flow = new StorableFlow($eventName, Context::createDefaultContext(), [], [
            'orderNumber' => '10001',
            'email' => 'jane@example.com',
            'recipients' => ['jane@example.com' => 'Jane'],
        ]);
        $flow->setConfig(array_filter(
            [...['teamsChannelId' => $this->channelId, 'mailTemplateId' => $this->templateId], ...$config],
            static fn (mixed $value): bool => $value !== null
        ));

        return $flow;
    }

    private function action(?StringTemplateRenderer $twig = null): SendTeamsMessageAction
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            if ($this->dispatchError !== null) {
                throw $this->dispatchError;
            }
            $this->dispatched[] = $message;

            return new Envelope($message);
        });

        return new SendTeamsMessageAction(
            $this->templateRenderer(null, null, 'en-GB', $twig),
            new SensitiveEventGuard(),
            $this->repository($this->template, $this->templateSearches),
            $bus,
            $this->logger
        );
    }
}
