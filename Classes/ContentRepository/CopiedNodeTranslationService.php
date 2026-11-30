<?php

declare(strict_types=1);

namespace Sitegeist\LostInTranslation\ContentRepository;

use Neos\ContentRepository\Core\Dimension\ContentDimension;
use Neos\ContentRepository\Core\Dimension\ContentDimensionId;
use Neos\ContentRepository\Core\Feature\NodeModification\Command\SetNodeProperties;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use Sitegeist\LostInTranslation\ContentRepository\AuthProvider\AISystemTranslationRuntimeState;
use Sitegeist\LostInTranslation\Domain\Directive\DimensionValueDirectiveFactory;
use Sitegeist\LostInTranslation\Domain\TranslationFailedException;
use Sitegeist\LostInTranslation\Domain\TranslationServiceInterface;

/**
 * Translates nodes that were copied into another language, which creates new nodes instead of variants, so the
 * TranslationCommandHook does not see them.
 */
#[Flow\Scope('singleton')]
final class CopiedNodeTranslationService
{
    #[Flow\InjectConfiguration(path: 'nodeTranslation.enabled')]
    protected bool $enabled = false;

    #[Flow\InjectConfiguration(path: 'nodeTranslation.languageDimensionName')]
    protected string $languageDimensionName = 'language';

    public function __construct(
        private readonly ContentRepositoryRegistry $contentRepositoryRegistry,
        private readonly NodePropertyTranslator $nodePropertyTranslator,
        private readonly TranslationServiceInterface $translationService,
        private readonly AISystemTranslationRuntimeState $aiSystemTranslationRuntimeState,
    ) {
    }

    /**
     * Whether translateCopiedNode() would translate a node copied from $sourceNode into the language of $copiedNode.
     */
    public function canTranslateCopiedNode(Node $sourceNode, Node $copiedNode): bool
    {
        return $this->enabled && $this->resolveDeepLLanguages($sourceNode, $copiedNode) !== null;
    }

    /**
     * Translates a node copied from another language, including all its descendants.
     *
     * A copy gets new node aggregate ids, so descendants are paired by their position below the parent. A node whose
     * translation fails keeps the source texts and is returned, so the caller can report it.
     *
     * @return Node[] the copied nodes whose translation failed
     */
    public function translateCopiedNode(Node $sourceNode, Node $copiedNode): array
    {
        $deepLLanguages = $this->enabled ? $this->resolveDeepLLanguages($sourceNode, $copiedNode) : null;
        if ($deepLLanguages === null) {
            return [];
        }

        return $this->translateCopiedNodeRecursively(
            $this->subgraphWithoutRestrictions($sourceNode),
            $this->subgraphWithoutRestrictions($copiedNode),
            $sourceNode,
            $copiedNode,
            $deepLLanguages,
        );
    }

    /**
     * The label of the language the node is in, for messages to the editor.
     */
    public function getLanguageLabel(Node $node): string
    {
        $dimensionValue = (string) $node->originDimensionSpacePoint->getCoordinate(
            new ContentDimensionId($this->languageDimensionName)
        );
        $label = $this->getLanguageDimension($node->contentRepositoryId)
            ?->getValue($dimensionValue)
            ?->getConfigurationValue('label');

        return is_string($label) ? $label : $dimensionValue;
    }

    /**
     * @param array{0: string, 1: string} $deepLLanguages
     * @return Node[]
     */
    private function translateCopiedNodeRecursively(
        ContentSubgraphInterface $sourceSubgraph,
        ContentSubgraphInterface $copiedSubgraph,
        Node $sourceNode,
        Node $copiedNode,
        array $deepLLanguages,
    ): array {
        $failedNodes = $this->translateNodeOrReportFailure($sourceNode, $copiedNode, $deepLLanguages);

        $sourceChildNodes = iterator_to_array(
            $sourceSubgraph->findChildNodes($sourceNode->aggregateId, FindChildNodesFilter::create()),
            false
        );
        $copiedChildNodes = iterator_to_array(
            $copiedSubgraph->findChildNodes($copiedNode->aggregateId, FindChildNodesFilter::create()),
            false
        );
        foreach ($sourceChildNodes as $position => $sourceChildNode) {
            $copiedChildNode = $copiedChildNodes[$position] ?? null;
            if ($copiedChildNode === null || !$copiedChildNode->nodeTypeName->equals($sourceChildNode->nodeTypeName)) {
                continue;
            }
            array_push(
                $failedNodes,
                ...$this->translateCopiedNodeRecursively(
                    $sourceSubgraph,
                    $copiedSubgraph,
                    $sourceChildNode,
                    $copiedChildNode,
                    $deepLLanguages,
                )
            );
        }

        return $failedNodes;
    }

    /**
     * @param array{0: string, 1: string} $deepLLanguages
     * @return Node[] $targetNode if its translation failed, otherwise nothing
     */
    private function translateNodeOrReportFailure(Node $sourceNode, Node $targetNode, array $deepLLanguages): array
    {
        $contentRepository = $this->contentRepositoryRegistry->get($targetNode->contentRepositoryId);
        $nodeType = $contentRepository->getNodeTypeManager()->getNodeType($sourceNode->nodeTypeName);
        if ($nodeType === null) {
            return [];
        }

        [$sourceDeepLLanguage, $targetDeepLLanguage] = $deepLLanguages;
        try {
            $propertiesToSet = $this->nodePropertyTranslator->translateProperties(
                $sourceNode,
                $nodeType,
                $sourceDeepLLanguage,
                $targetDeepLLanguage,
                true,
            );
        } catch (TranslationFailedException) {
            return [$targetNode];
        }

        if ($propertiesToSet === []) {
            return [];
        }

        $this->aiSystemTranslationRuntimeState->setActiveAIServiceId($this->translationService->getAIServiceId());
        try {
            $contentRepository->handle(
                SetNodeProperties::create(
                    $targetNode->workspaceName,
                    $targetNode->aggregateId,
                    $targetNode->originDimensionSpacePoint,
                    PropertyValuesToWrite::fromArray($propertiesToSet),
                )
            );
        } finally {
            $this->aiSystemTranslationRuntimeState->resetActiveAIServiceId();
        }

        return [];
    }

    /**
     * The DeepL source and target language, or null if the nodes are not in different languages that can be
     * translated.
     *
     * @return array{0: string, 1: string}|null
     */
    private function resolveDeepLLanguages(Node $sourceNode, Node $targetNode): ?array
    {
        $languageDimension = $this->getLanguageDimension($targetNode->contentRepositoryId);
        if ($languageDimension === null) {
            return null;
        }

        $sourceDimensionValue = $sourceNode->originDimensionSpacePoint->getCoordinate($languageDimension->id);
        $targetDimensionValue = $targetNode->originDimensionSpacePoint->getCoordinate($languageDimension->id);
        if ($sourceDimensionValue === null || $targetDimensionValue === null || $sourceDimensionValue === $targetDimensionValue) {
            return null;
        }

        $dimensionValueDirectiveFactory = new DimensionValueDirectiveFactory();
        $sourceDeepLLanguage = $dimensionValueDirectiveFactory->tryCreateForDimensionAndOriginDimensionSpacePoint(
            $languageDimension,
            $sourceNode->originDimensionSpacePoint
        )?->deeplSourceId;
        $targetDeepLLanguage = $dimensionValueDirectiveFactory->tryCreateForDimensionAndOriginDimensionSpacePoint(
            $languageDimension,
            $targetNode->originDimensionSpacePoint
        )?->deeplTargetId;
        if (
            $sourceDeepLLanguage === null
            || $targetDeepLLanguage === null
            || $this->languageOf($sourceDeepLLanguage) === $this->languageOf($targetDeepLLanguage)
        ) {
            return null;
        }

        return [$sourceDeepLLanguage, $targetDeepLLanguage];
    }

    /**
     * "EN-GB", "en" and "EN_US" are all English.
     */
    private function languageOf(string $deepLLanguage): string
    {
        return strtolower(preg_split('/[-_]/', $deepLLanguage)[0] ?? $deepLLanguage);
    }

    private function getLanguageDimension(ContentRepositoryId $contentRepositoryId): ?ContentDimension
    {
        return $this->contentRepositoryRegistry->get($contentRepositoryId)
            ->getContentDimensionSource()
            ->getDimension(new ContentDimensionId($this->languageDimensionName));
    }

    private function subgraphWithoutRestrictions(Node $node): ContentSubgraphInterface
    {
        return $this->contentRepositoryRegistry->get($node->contentRepositoryId)
            ->getContentGraph($node->workspaceName)
            ->getSubgraph($node->dimensionSpacePoint, VisibilityConstraints::withoutRestrictions());
    }
}
