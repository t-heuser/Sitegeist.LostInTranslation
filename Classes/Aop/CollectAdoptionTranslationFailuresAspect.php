<?php

declare(strict_types=1);

namespace Sitegeist\LostInTranslation\Aop;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Aop\JoinPointInterface;
use Sitegeist\LostInTranslation\ContentRepository\TranslationFailures;
use Sitegeist\LostInTranslation\Ui\AdoptionTranslationFailures;

/**
 * "Create and copy" in the Neos UI dimension switcher adopts a page with its content through
 * NodesController::createAction(), and the TranslationCommandHook translates every node variant it creates. The
 * failures are kept for the UI, which asks for them once the adopted page is loaded.
 */
#[Flow\Aspect]
class CollectAdoptionTranslationFailuresAspect
{
    #[Flow\Inject]
    protected TranslationFailures $translationFailures;

    #[Flow\Inject]
    protected AdoptionTranslationFailures $adoptionTranslationFailures;

    #[Flow\Around('method(Neos\Neos\Controller\Service\NodesController->createAction())')]
    public function collectAdoptionTranslationFailures(JoinPointInterface $joinPoint): mixed
    {
        // Failures from earlier commands in this request do not belong to the adoption.
        $this->translationFailures->collect();
        try {
            return $joinPoint->getAdviceChain()->proceed($joinPoint);
        } finally {
            // createAction() ends with a redirect, which is thrown.
            $this->adoptionTranslationFailures->add($this->translationFailures->collect());
        }
    }
}
