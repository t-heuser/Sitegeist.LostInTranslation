<?php

declare(strict_types=1);

namespace Sitegeist\LostInTranslation\Ui;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\I18n\Translator;
use Neos\Neos\Ui\Domain\Model\Feedback\Messages\Error;
use Neos\Neos\Ui\Domain\Model\FeedbackCollection;

/**
 * Tells the editor how many copied nodes still contain the original text because their translation failed.
 */
#[Flow\Scope('singleton')]
class TranslationFailureFeedback
{
    #[Flow\Inject]
    protected FeedbackCollection $feedbackCollection;

    #[Flow\Inject]
    protected Translator $translator;

    public function report(int $numberOfFailedNodes): void
    {
        if ($numberOfFailedNodes === 0) {
            return;
        }

        // The UI shows server messages as they are, so they are translated into the editor's interface language,
        // which the Neos UI backend controller sets as the current locale.
        $error = new Error();
        $error->setMessage((string) $this->translator->translateById(
            'copyFeedback.failed',
            [$numberOfFailedNodes],
            $numberOfFailedNodes,
            null,
            'Main',
            'Sitegeist.LostInTranslation'
        ));
        $this->feedbackCollection->add($error);
    }
}
