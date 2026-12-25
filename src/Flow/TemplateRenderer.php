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
use Shopware\Core\Content\MailTemplate\MailTemplateEntity;
use Shopware\Core\Content\MailTemplate\Service\Event\MailTemplateRenderContextEvent;
use Shopware\Core\Framework\Adapter\Twig\StringTemplateRenderer;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Event\MailAware;
use Shopware\Core\System\Locale\LanguageLocaleCodeProvider;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use MuckiTeamsPlugin\Message\MessageText;
use MuckiTeamsPlugin\Message\MessageTextBuilder;

/**
 * Renders subject and plain text of a mail template with the data of a flow.
 *
 * Rendering happens right away, so only the finished text reaches the queue.
 */
final class TemplateRenderer
{
    /**
     * Never available to a template: a customer session token and the marker of sensitive events.
     */
    private const REMOVED_KEYS = ['contextToken' => true, 'sensitive' => true];

    public function __construct(
        private readonly StringTemplateRenderer $renderer,
        private readonly MessageTextBuilder $textBuilder,
        private readonly LanguageLocaleCodeProvider $locales,
        private readonly EntityRepository $salesChannelRepository,
        private readonly EventDispatcherInterface $eventDispatcher
    )
    {}

    public function render(MailTemplateEntity $template, StorableFlow $flow, bool $withText): MessageText
    {
        $context = $flow->getContext();
        $data = $this->templateData($flow);

        $title = $this->renderString((string) $template->getTranslation('subject'), $data, $context);
        $text = $withText
            ? $this->renderString((string) $template->getTranslation('contentPlain'), $data, $context)
            : '';

        return $this->textBuilder->build($title, $text, $this->locales->getLocaleForLanguageId($context->getLanguageId()));
    }

    /**
     * Plain text for Teams, so this call switches HTML escaping off. The renderer is shared and every render()
     * sets its own escaping; other settings can stay in it (6.7 keeps the time zone, like the core mail action).
     *
     * @param array<string, mixed> $data
     */
    private function renderString(string $source, array $data, Context $context): string
    {
        return $this->renderer->render($source, $data, $context, false);
    }

    /**
     * The same data a mail template gets when it is sent as mail.
     *
     * @return array<string, mixed>
     */
    private function templateData(StorableFlow $flow): array
    {
        $context = $flow->getContext();
        $data = ['eventName' => $flow->getName(), ...$flow->data()];

        $salesChannelId = $flow->getData(MailAware::SALES_CHANNEL_ID);
        $salesChannel = $this->loadSalesChannel($salesChannelId, $context);
        $data['salesChannelId'] = $salesChannelId;
        $data['salesChannel'] = $salesChannel;

        // Removed after the event, so its subscribers cannot bring the keys back
        return array_diff_key($this->extendData($data, $context, $salesChannel), self::REMOVED_KEYS);
    }

    private function loadSalesChannel(mixed $salesChannelId, Context $context): ?SalesChannelEntity
    {
        if (!\is_string($salesChannelId) || $salesChannelId === '') {
            return null;
        }

        $criteria = new Criteria([$salesChannelId]);
        $criteria->getAssociation('domains')
            ->addFilter(new EqualsFilter('languageId', $context->getLanguageId()));

        $salesChannel = $this->salesChannelRepository->search($criteria, $context)->getEntities()->first();

        return $salesChannel instanceof SalesChannelEntity ? $salesChannel : null;
    }

    /**
     * Lets other plugins add template data. The event is missing in some supported Shopware versions.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function extendData(array $data, Context $context, ?SalesChannelEntity $salesChannel): array
    {
        if (!class_exists(MailTemplateRenderContextEvent::class)) {
            return $data;
        }

        $event = new MailTemplateRenderContextEvent($data, $context, $salesChannel);
        $this->eventDispatcher->dispatch($event);

        return $event->getTemplateData();
    }
}
