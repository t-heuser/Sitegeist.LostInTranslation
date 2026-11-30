<?php

declare(strict_types=1);

namespace Sitegeist\LostInTranslation\Aop;

use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Aop\JoinPointInterface;
use Neos\Neos\Ui\Domain\Model\ChangeInterface;
use Neos\Neos\Ui\Domain\Model\Feedback\Operations\UpdateNodeInfo;
use Neos\Neos\Ui\Domain\Model\FeedbackCollection;
use Sitegeist\LostInTranslation\ContentRepository\CopiedNodeTranslationService;
use Sitegeist\LostInTranslation\Ui\TranslationFailureFeedback;

/**
 * Translates a Neos UI copy that lands in another language, including its descendants.
 *
 * finish() is the only method all copy changes (into, before, after) call with the finished copy. The copy is
 * translated before finish() reports it to the UI, so the UI renders the translated content.
 *
 * Neos 9.2 rejects copies into another dimension before finish() is reached
 * (https://github.com/neos/neos-development-collection/issues/5054), so this only translates once Neos supports
 * such copies again.
 */
#[Flow\Aspect]
class TranslateCopiedNodeAspect
{
    #[Flow\Inject]
    protected CopiedNodeTranslationService $copiedNodeTranslationService;

    #[Flow\Inject]
    protected ContentRepositoryRegistry $contentRepositoryRegistry;

    #[Flow\Inject]
    protected FeedbackCollection $feedbackCollection;

    #[Flow\Inject]
    protected TranslationFailureFeedback $translationFailureFeedback;

    #[Flow\Around('method(Neos\Neos\Ui\Domain\Model\Changes\Copy(Into|Before|After)->finish())')]
    public function translateCopiedNode(JoinPointInterface $joinPoint): mixed
    {
        $change = $joinPoint->getProxy();
        $copiedNode = $joinPoint->getMethodArgument('node');
        if (!$change instanceof ChangeInterface || !$copiedNode instanceof Node) {
            return $joinPoint->getAdviceChain()->proceed($joinPoint);
        }

        $sourceNode = $change->getSubject();
        if (!$this->copiedNodeTranslationService->canTranslateCopiedNode($sourceNode, $copiedNode)) {
            return $joinPoint->getAdviceChain()->proceed($joinPoint);
        }

        $failedNodes = $this->copiedNodeTranslationService->translateCopiedNode($sourceNode, $copiedNode);

        // Nodes are immutable, the copy passed to finish() still holds the untranslated properties.
        $translatedNode = $this->contentRepositoryRegistry->subgraphForNode($copiedNode)
            ->findNodeById($copiedNode->aggregateId) ?? $copiedNode;
        $joinPoint->setMethodArgument('node', $translatedNode);
        $result = $joinPoint->getAdviceChain()->proceed($joinPoint);

        // finish() only updates the copy itself; its descendants were translated as well.
        $updateNodeInfo = new UpdateNodeInfo();
        $updateNodeInfo->setNode($translatedNode);
        $updateNodeInfo->recursive();
        $this->feedbackCollection->add($updateNodeInfo);

        $this->translationFailureFeedback->report(count($failedNodes));

        return $result;
    }
}
