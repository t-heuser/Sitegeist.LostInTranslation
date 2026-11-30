<?php

declare(strict_types=1);

namespace Sitegeist\LostInTranslation\ContentRepository;

use Neos\Flow\Annotations as Flow;

/**
 * Counts the nodes whose automatic translation failed during the current request. Command hooks cannot return
 * feedback, so whoever triggered the commands collects the count afterwards.
 */
#[Flow\Scope('singleton')]
final class TranslationFailures
{
    private int $numberOfFailedNodes = 0;

    public function recordFailedNode(): void
    {
        $this->numberOfFailedNodes++;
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
