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
namespace MuckiTeamsPlugin\tests\Unit\Flow\Fixture;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\MailTemplate\MailTemplateEntity;
use Shopware\Core\Framework\Adapter\Twig\StringTemplateRenderer;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageLoaderInterface;
use Shopware\Core\System\Locale\LanguageLocaleCodeProvider;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

use MuckiTeamsPlugin\Flow\TemplateRenderer;
use MuckiTeamsPlugin\Message\MessageTextBuilder;

/**
 * Real Twig renderer, locale provider and dispatcher; only the database is faked.
 *
 * @phpstan-require-extends TestCase
 */
trait RendererFactory
{
    private function templateRenderer(
        ?EntityRepository $salesChannels = null,
        ?EventDispatcher $dispatcher = null,
        string $locale = 'en-GB',
        ?StringTemplateRenderer $twig = null
    ): TemplateRenderer {
        $languages = $this->createMock(LanguageLoaderInterface::class);
        $languages->method('loadLanguages')->willReturn([
            Context::createDefaultContext()->getLanguageId() => ['code' => $locale, 'parentId' => null],
        ]);

        return new TemplateRenderer(
            $twig ?? $this->stringRenderer(),
            new MessageTextBuilder(),
            new LanguageLocaleCodeProvider($languages),
            $salesChannels ?? $this->repository(null),
            $dispatcher ?? new EventDispatcher()
        );
    }

    private function stringRenderer(): StringTemplateRenderer
    {
        return new StringTemplateRenderer(new Environment(new ArrayLoader()), sys_get_temp_dir() . '/muwa_teams_twig');
    }

    private function mailTemplate(string $subject, string $contentPlain): MailTemplateEntity
    {
        $template = new MailTemplateEntity();
        $template->setId(Uuid::randomHex());
        $template->setTranslated(['subject' => $subject, 'contentPlain' => $contentPlain]);

        return $template;
    }

    /**
     * @param \ArrayObject<int, Criteria>|null $searches receives the criteria of every search
     */
    private function repository(?Entity $entity, ?\ArrayObject $searches = null): EntityRepository
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            function (Criteria $criteria, Context $context) use ($entity, $searches): EntitySearchResult {
                $searches?->append($criteria);

                return new EntitySearchResult(
                    // Without the DAL hydrator an entity has no entity name, but the result checks it.
                    $entity?->getApiAlias() ?? 'none',
                    $entity === null ? 0 : 1,
                    new EntityCollection($entity === null ? [] : [$entity]),
                    null,
                    $criteria,
                    $context
                );
            }
        );

        return $repository;
    }
}
