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
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Flow\Dispatching\StorableFlow;
use Shopware\Core\Content\MailTemplate\Service\Event\MailTemplateRenderContextEvent;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Symfony\Component\EventDispatcher\EventDispatcher;

use MuckiTeamsPlugin\Flow\TemplateRenderer;
use MuckiTeamsPlugin\tests\Unit\Flow\Fixture\RendererFactory;

#[CoversClass(TemplateRenderer::class)]
final class TemplateRendererTest extends TestCase
{
    use RendererFactory;

    public function testPlainContentIsOnlyRenderedWithText(): void
    {
        $template = $this->mailTemplate('Subject', '{{ missing }}');

        $message = $this->templateRenderer()->render($template, $this->flow(), false);

        self::assertSame('Subject', $message->title);
        self::assertSame('', $message->text);
    }

    public function testSubjectAndTextAreRenderedWithoutHtmlEscaping(): void
    {
        $flow = $this->flow(['company' => 'Müller & Co <b>']);
        $template = $this->mailTemplate('{{ company }}', 'Text: {{ company }}');

        $message = $this->templateRenderer()->render($template, $flow, true);

        self::assertSame('Müller & Co <b>', $message->title);
        self::assertSame('Text: Müller & Co <b>', $message->text);
    }

    public function testSharedRendererStillEscapesHtmlAfterwards(): void
    {
        $twig = $this->stringRenderer();
        $renderer = $this->templateRenderer(null, null, 'en-GB', $twig);
        $renderer->render($this->mailTemplate('{{ company }}', ''), $this->flow(['company' => '<b>']), false);

        $html = $twig->render('{{ company }}', ['company' => '<b>'], Context::createDefaultContext());

        self::assertSame('&lt;b&gt;', $html);
    }

    public function testDataWithoutSalesChannel(): void
    {
        $template = $this->mailTemplate(
            '{{ eventName }} {{ orderNumber }} {{ salesChannel is null ? "none" }} {{ salesChannelId is null ? "none" }}',
            ''
        );

        $message = $this->templateRenderer()->render($template, $this->flow(['orderNumber' => '10001']), false);

        self::assertSame('test.event 10001 none none', $message->title);
    }

    public function testSalesChannelIsLoaded(): void
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(Uuid::randomHex());
        $salesChannel->setName('Intranet');
        $searches = new \ArrayObject();
        $renderer = $this->templateRenderer($this->repository($salesChannel, $searches));
        $template = $this->mailTemplate('{{ salesChannel.name }} {{ salesChannelId }}', '');

        $message = $renderer->render($template, $this->flow(['salesChannelId' => $salesChannel->getId()]), false);

        self::assertSame('Intranet ' . $salesChannel->getId(), $message->title);
        self::assertCount(1, $searches);
        self::assertSame([$salesChannel->getId()], $searches[0]->getIds());
        self::assertTrue($searches[0]->hasAssociation('domains'));
    }

    public function testSecretKeysCannotBePrinted(): void
    {
        $flow = $this->flow(['contextToken' => 'secret-token', 'sensitive' => true]);

        $message = $this->templateRenderer()->render($this->mailTemplate($this->probe(), ''), $flow, false);

        self::assertSame('hidden hidden', $message->title);
    }

    public function testSecretKeysAddedByTheRenderEventAreRemoved(): void
    {
        if (!class_exists(MailTemplateRenderContextEvent::class)) {
            self::markTestSkipped('MailTemplateRenderContextEvent does not exist in this Shopware version.');
        }

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(MailTemplateRenderContextEvent::class, static function (MailTemplateRenderContextEvent $event): void {
            $event->addTemplateData('contextToken', 'secret-token');
            $event->addTemplateData('sensitive', true);
            $event->addTemplateData('extra', 'added');
        });
        $template = $this->mailTemplate($this->probe() . ' {{ extra }}', '');

        $message = $this->templateRenderer(null, $dispatcher)->render($template, $this->flow(), false);

        self::assertSame('hidden hidden added', $message->title);
    }

    public function testLocaleOfTheFlowLanguageIsUsed(): void
    {
        $template = $this->mailTemplate('Subject', str_repeat('word ', 200));

        $message = $this->templateRenderer(null, null, 'de-DE')->render($template, $this->flow(), true);

        self::assertStringEndsWith('[gekürzt]', $message->text);
    }

    private function probe(): string
    {
        return '{{ contextToken is defined ? contextToken : "hidden" }} {{ sensitive is defined ? "shown" : "hidden" }}';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function flow(array $data = []): StorableFlow
    {
        return new StorableFlow('test.event', Context::createDefaultContext(), [], $data);
    }
}
