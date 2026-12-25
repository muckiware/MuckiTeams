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

use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Flow\Dispatching\Action\FlowAction;
use Shopware\Core\Content\Flow\Dispatching\DelayableAction;
use Shopware\Core\Content\Flow\Dispatching\StorableFlow;
use Shopware\Core\Content\MailTemplate\MailTemplateEntity;
use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Messenger\MessageBusInterface;

use MuckiTeamsPlugin\Core\Defaults as PluginDefaults;
use MuckiTeamsPlugin\Core\LogText;
use MuckiTeamsPlugin\MessageQueue\SendTeamsMessage;

/**
 * Flow action "Send Teams message": renders the mail template and queues the result.
 *
 * It never throws, so a broken Teams message does not stop the other actions of the flow.
 */
final class SendTeamsMessageAction extends FlowAction implements DelayableAction
{
    public const ACTION_NAME = 'action.teams.send';

    private const CONTENT_SUBJECT_AND_TEXT = 'subject_and_text';

    /**
     * The only Twig message which quotes a name of the template alone. Others can quote values of the data.
     */
    private const HARMLESS_RENDER_ERROR = '/^Failed rendering string template using Twig: Variable "\w+" does not exist/';

    public function __construct(
        private readonly TemplateRenderer $renderer,
        private readonly SensitiveEventGuard $guard,
        private readonly EntityRepository $mailTemplateRepository,
        private readonly MessageBusInterface $bus,
        protected LoggerInterface $logger
    )
    {}

    public static function getName(): string
    {
        return self::ACTION_NAME;
    }

    /**
     * @return array<int, string>
     */
    public function requirements(): array
    {
        return [TeamsAware::class];
    }

    public function handleFlow(StorableFlow $flow): void
    {
        try {
            $this->queueMessage($flow);
        } catch (AdapterException $exception) {
            $this->logRenderError($flow, $exception);
        } catch (\Throwable $exception) {
            // Only the class: the message of an unknown exception may contain data
            $this->logFailure($flow, $exception::class . ' was thrown');
        }
    }

    private function queueMessage(StorableFlow $flow): void
    {
        // Must stay first: nothing of a sensitive event may be loaded, rendered or queued
        if ($this->guard->isSensitiveFlow($flow)) {
            $this->logger->warning(
                sprintf('Teams message not queued: event "%s" is sensitive', LogText::singleLine($flow->getName())),
                PluginDefaults::DEFAULT_LOGGER_CONFIG
            );

            return;
        }

        $config = $flow->getConfig();
        $channelId = $config['teamsChannelId'] ?? null;
        $templateId = $config['mailTemplateId'] ?? null;
        if (!\is_string($channelId) || !\is_string($templateId) || $channelId === '' || !Uuid::isValid($templateId)) {
            $this->logFailure($flow, 'channel or mail template is not configured');

            return;
        }

        $template = $this->loadTemplate($templateId, $flow->getContext());
        if ($template === null) {
            $this->logFailure($flow, sprintf('mail template "%s" not found', $templateId));

            return;
        }

        $this->dispatch($flow, $channelId, $template);
    }

    private function dispatch(StorableFlow $flow, string $channelId, MailTemplateEntity $template): void
    {
        $withText = ($flow->getConfig()['messageContent'] ?? null) === self::CONTENT_SUBJECT_AND_TEXT;
        $message = $this->renderer->render($template, $flow, $withText);

        if ($message->title === '') {
            $this->logFailure($flow, sprintf('mail template "%s" has an empty subject', $template->getId()));

            return;
        }

        $this->bus->dispatch(new SendTeamsMessage($channelId, $message->title, $message->text, $flow->getName()));
    }

    private function loadTemplate(string $templateId, Context $context): ?MailTemplateEntity
    {
        $template = $this->mailTemplateRepository->search(new Criteria([$templateId]), $context)
            ->getEntities()
            ->first();

        return $template instanceof MailTemplateEntity ? $template : null;
    }

    private function logRenderError(StorableFlow $flow, AdapterException $exception): void
    {
        $message = $exception->getMessage();

        $this->logFailure($flow, sprintf(
            'rendering mail template "%s" threw %s',
            LogText::singleLine((string) ($flow->getConfig()['mailTemplateId'] ?? '')),
            preg_match(self::HARMLESS_RENDER_ERROR, $message) === 1
                ? LogText::singleLine($message)
                : sprintf('%s (%s)', $exception::class, $exception->getErrorCode())
        ));
    }

    private function logFailure(StorableFlow $flow, string $reason): void
    {
        $this->logger->error(
            sprintf('Teams message not queued: event "%s", %s', LogText::singleLine($flow->getName()), $reason),
            PluginDefaults::DEFAULT_LOGGER_CONFIG
        );
    }
}
