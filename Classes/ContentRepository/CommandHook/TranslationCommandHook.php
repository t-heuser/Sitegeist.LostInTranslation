<?php

declare(strict_types=1);

namespace Sitegeist\LostInTranslation\ContentRepository\CommandHook;

use Neos\ContentRepository\Core\CommandHandler\CommandHookInterface;
use Neos\ContentRepository\Core\CommandHandler\CommandInterface;
use Neos\ContentRepository\Core\CommandHandler\Commands;
use Neos\ContentRepository\Core\Dimension\ContentDimension;
use Neos\ContentRepository\Core\EventStore\PublishedEvents;
use Neos\ContentRepository\Core\Feature\NodeModification\Command\SetNodeProperties;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\NodeVariation\Command\CreateNodeVariant;
use Neos\ContentRepository\Core\NodeType\NodeTypeManager;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentGraphReadModelInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Sitegeist\LostInTranslation\ContentRepository\AuthProvider\AISystemTranslationRuntimeState;
use Sitegeist\LostInTranslation\ContentRepository\NodePropertyTranslator;
use Sitegeist\LostInTranslation\ContentRepository\TranslationFailures;
use Sitegeist\LostInTranslation\Domain\Directive\DimensionValueDirectiveFactory;
use Sitegeist\LostInTranslation\Domain\TranslationFailedException;
use Sitegeist\LostInTranslation\Domain\TranslationServiceInterface;

final class TranslationCommandHook implements CommandHookInterface
{
    public function __construct(
        private bool $enabled,
        private readonly ContentGraphReadModelInterface $contentGraphReadModel,
        private readonly NodeTypeManager $nodeTypeManager,
        private readonly DimensionValueDirectiveFactory $dimensionValueDirectiveFactory,
        private readonly TranslationServiceInterface $translationService,
        private readonly ContentDimension $languageDimension,
        private readonly AISystemTranslationRuntimeState $aiSystemTranslationRuntimeState,
        private readonly NodePropertyTranslator $nodePropertyTranslator,
        private readonly TranslationFailures $translationFailures,
    ) {
    }

    public function onBeforeHandle(CommandInterface $command): CommandInterface
    {
        if ($this->enabled === false) {
            return $command;
        }

        return $command;
    }

    public function onAfterHandle(CommandInterface $command, PublishedEvents $events): Commands
    {
        $this->aiSystemTranslationRuntimeState->resetActiveAIServiceId();
        if ($this->enabled === false) {
            return Commands::createEmpty();
        }

        if ($command instanceof CreateNodeVariant) {
            $this->aiSystemTranslationRuntimeState->setActiveAIServiceId($this->translationService->getAIServiceId());
            return $this->createNodeVariantCommandWasHandled($command);
        } else {
            return Commands::createEmpty();
        }
    }

    public function createNodeVariantCommandWasHandled(CreateNodeVariant $command): Commands
    {
        $sourceLanguageDirective = $this->dimensionValueDirectiveFactory->tryCreateForDimensionAndOriginDimensionSpacePoint(
            $this->languageDimension,
            $command->sourceOrigin
        );
        $targetLanguageDirective = $this->dimensionValueDirectiveFactory->tryCreateForDimensionAndOriginDimensionSpacePoint(
            $this->languageDimension,
            $command->targetOrigin
        );

        $sourceDeeplLanguage = $sourceLanguageDirective?->deeplSourceId;
        $targetDeeplLanguage =  $targetLanguageDirective?->deeplTargetId;

        if ($sourceDeeplLanguage === null || $targetDeeplLanguage === null) {
            return Commands::createEmpty();
        }

        $sourceSubgraph = $this->contentGraphReadModel
            ->getContentGraph($command->workspaceName)
            ->getSubgraph($command->sourceOrigin->toDimensionSpacePoint(), VisibilityConstraints::withoutRestrictions());
        $sourceNode = $sourceSubgraph->findNodeById($command->nodeAggregateId);
        if ($sourceNode === null) {
            return Commands::createEmpty();
        }

        return Commands::fromArray(
            $this->translateNodeAndTetheredDescendants(
                $sourceSubgraph,
                $sourceNode,
                $command,
                $sourceDeeplLanguage,
                $targetDeeplLanguage
            )
        );
    }

    /**
     * Creating a variant also creates the variants of its tethered descendants, without a command of their own.
     *
     * @return SetNodeProperties[]
     */
    private function translateNodeAndTetheredDescendants(
        ContentSubgraphInterface $sourceSubgraph,
        Node $sourceNode,
        CreateNodeVariant $command,
        string $sourceDeeplLanguage,
        string $targetDeeplLanguage,
    ): array {
        $commands = [];
        $nodeType = $this->nodeTypeManager->getNodeType($sourceNode->nodeTypeName);
        if ($nodeType !== null) {
            try {
                $propertiesToSet = $this->nodePropertyTranslator->translateProperties(
                    $sourceNode,
                    $nodeType,
                    $sourceDeeplLanguage,
                    $targetDeeplLanguage,
                    true,
                );
            } catch (TranslationFailedException) {
                $this->translationFailures->recordFailedNode();
                $propertiesToSet = [];
            }
            if ($propertiesToSet !== []) {
                $commands[] = SetNodeProperties::create(
                    $command->workspaceName,
                    $sourceNode->aggregateId,
                    $command->targetOrigin,
                    PropertyValuesToWrite::fromArray($propertiesToSet)
                );
            }
        }

        foreach ($sourceSubgraph->findChildNodes($sourceNode->aggregateId, FindChildNodesFilter::create()) as $childNode) {
            if ($childNode->classification->isTethered()) {
                array_push(
                    $commands,
                    ...$this->translateNodeAndTetheredDescendants(
                        $sourceSubgraph,
                        $childNode,
                        $command,
                        $sourceDeeplLanguage,
                        $targetDeeplLanguage
                    )
                );
            }
        }

        return $commands;
    }
}
