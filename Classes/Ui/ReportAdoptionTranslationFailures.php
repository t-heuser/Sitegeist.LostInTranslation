<?php

declare(strict_types=1);

namespace Sitegeist\LostInTranslation\Ui;

use Neos\Flow\Annotations as Flow;
use Neos\Neos\Ui\Domain\Model\AbstractChange;

/**
 * Sent by the UI once the page adopted with "Create and copy" (the subject) is loaded, to report the nodes whose
 * translation failed during the adoption.
 */
class ReportAdoptionTranslationFailures extends AbstractChange
{
    #[Flow\Inject]
    protected AdoptionTranslationFailures $adoptionTranslationFailures;

    #[Flow\Inject]
    protected TranslationFailureFeedback $translationFailureFeedback;

    public function canApply(): bool
    {
        return true;
    }

    public function apply(): void
    {
        $this->translationFailureFeedback->report($this->adoptionTranslationFailures->collect());
    }
}
