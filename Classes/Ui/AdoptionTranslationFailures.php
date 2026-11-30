<?php

declare(strict_types=1);

namespace Sitegeist\LostInTranslation\Ui;

use Neos\Flow\Annotations as Flow;

/**
 * Keeps the number of nodes whose translation failed while "Create and copy" adopted a page, until the UI asks for it
 * with the ReportAdoptionTranslationFailures change. The adoption request itself answers with a redirect, so it
 * cannot carry the failures.
 */
#[Flow\Scope('session')]
class AdoptionTranslationFailures
{
    private int $numberOfFailedNodes = 0;

    public function add(int $numberOfFailedNodes): void
    {
        $this->numberOfFailedNodes += $numberOfFailedNodes;
    }

    /**
     * @return int the number of nodes that failed since the last call
     */
    public function collect(): int
    {
        $numberOfFailedNodes = $this->numberOfFailedNodes;
        $this->numberOfFailedNodes = 0;

        return $numberOfFailedNodes;
    }
}
