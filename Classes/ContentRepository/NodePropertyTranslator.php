<?php

declare(strict_types=1);

namespace Sitegeist\LostInTranslation\ContentRepository;

use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Utility\NodeUriPathSegmentGenerator;
use Sitegeist\LostInTranslation\Domain\Directive\NodeTypeTranslationDirectiveFactory;
use Sitegeist\LostInTranslation\Domain\Directive\TranslatablePropertyName;
use Sitegeist\LostInTranslation\Domain\TranslationFailedException;
use Sitegeist\LostInTranslation\Domain\TranslationServiceInterface;
use Sitegeist\LostInTranslation\Utility\ArrayFlatteningUtility;

/**
 * Translates the translatable properties of a node into the values to write to its variant or copy in another
 * language.
 */
#[Flow\Scope('singleton')]
final class NodePropertyTranslator
{
    #[Flow\InjectConfiguration(path: 'nodeTranslation.experimental-applyHtmlEntityDecodeAfterTranslation')]
    protected bool $experimentalApplyHtmlEntityDecodeAfterTranslation = false;

    public function __construct(
        private readonly NodeTypeTranslationDirectiveFactory $nodeTypeTranslationDirectiveFactory,
        private readonly TranslationServiceInterface $translationService,
        private readonly NodeUriPathSegmentGenerator $nodeUriPathSegmentGenerator,
    ) {
    }

    /**
     * @return array<string,mixed> the translated property values, empty if the node has nothing to translate
     * @throws TranslationFailedException only if $failOnError is set
     */
    public function translateProperties(
        Node $sourceNode,
        NodeType $nodeType,
        string $sourceDeeplLanguage,
        string $targetDeeplLanguage,
        bool $failOnError,
    ): array {
        $translationDirective = $this->nodeTypeTranslationDirectiveFactory->createForNodeType($nodeType);

        if ($translationDirective->enabled === false) {
            return [];
        }

        /** @var array<non-empty-string, string|array<non-empty-string, string>> $propertiesToTranslate */
        $propertiesToTranslate = [];
        foreach ($translationDirective->translatablePropertyNames as $translatablePropertyName) {
            if ($sourceNode->hasProperty($translatablePropertyName->propertyName)) {
                $propertyName = $translatablePropertyName->propertyName->value;
                $sourceValue = $sourceNode->getProperty($translatablePropertyName->propertyName);
                if (empty($sourceValue) || (is_string($sourceValue) && trim($sourceValue) === '')) {
                    continue;
                }
                assert($propertyName !== '');
                if (is_object($sourceValue) && ($connector = $translatablePropertyName->translationConnector)) {
                    $propertiesToTranslate[$propertyName] = $connector->extractTranslations($sourceValue);
                } elseif (is_string($sourceValue)) {
                    $propertiesToTranslate[$propertyName] = $sourceValue;
                }
            }
        }

        if (empty($propertiesToTranslate)) {
            return [];
        }

        $propertiesToTranslateDeflated = ArrayFlatteningUtility::deflate($propertiesToTranslate);
        /** @var array<non-empty-string, string> $translatedPropertiesDeflated */
        $translatedPropertiesDeflated = $failOnError
            ? $this->translationService->translateOrFail(
                $propertiesToTranslateDeflated,
                $targetDeeplLanguage,
                $sourceDeeplLanguage,
            )
            : $this->translationService->translate(
                $propertiesToTranslateDeflated,
                $targetDeeplLanguage,
                $sourceDeeplLanguage,
            );
        if ($this->experimentalApplyHtmlEntityDecodeAfterTranslation) {
            $translatedPropertiesDeflated = array_map(
                fn(string $value): string => html_entity_decode($value),
                $translatedPropertiesDeflated
            );
        }
        $translatedProperties = ArrayFlatteningUtility::enflate($translatedPropertiesDeflated);

        $propertiesToSet = [];
        foreach ($translatedProperties as $propertyName => $translatedValue) {
            $targetValue = null;
            // Make sure the uriPathSegment is valid
            if ($propertyName === 'uriPathSegment' && is_string($translatedValue) && !preg_match('/^[a-z0-9\-]+$/i', $translatedValue)) {
                $translatedValue = $this->nodeUriPathSegmentGenerator->generateUriPathSegment(null, $translatedValue);
            }
            if (is_array($translatedValue)) {
                $translatablePropertyName = $translationDirective->translatablePropertyNames->findByName($propertyName);
                if (
                    $translatablePropertyName instanceof TranslatablePropertyName
                    && $connector = $translatablePropertyName->translationConnector
                ) {
                    $sourceValue = $sourceNode->getProperty($propertyName);
                    if (is_object($sourceValue)) {
                        $targetValue = $connector->applyTranslations($sourceValue, $translatedValue);
                    }
                }
            } else {
                $targetValue = $translatedValue;
            }
            if ($targetValue !== null) {
                $propertiesToSet[$propertyName] = $targetValue;
            }
        }

        return $propertiesToSet;
    }
}
