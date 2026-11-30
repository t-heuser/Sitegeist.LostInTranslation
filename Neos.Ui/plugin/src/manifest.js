import manifest from '@neos-project/neos-ui-extensibility'

import { registerTranslationProgress } from './TranslationProgress'

manifest('@sitegeist/lostintranslation', {}, (globalRegistry) => {
    registerTranslationProgress(globalRegistry)
})
