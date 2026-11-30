import { put, race, select, take, takeEvery } from 'redux-saga/effects'

import { actions, actionTypes, selectors } from '@neos-project/neos-ui-redux-store'

const FLASH_MESSAGE_ID = 'Sitegeist.LostInTranslation:translationProgress'
const CLIPBOARD_MODE_COPY = 'Copy'

/**
 * Shows the loading bar and a message while copied content is translated, which takes a while for a whole page.
 * The message stays until the work is done; the Neos UI only closes a flash message on its own after a timeout, so it
 * is shown again with a minimal one to close it.
 */
function* showProgress(message, waitUntilDone) {
    yield put(actions.UI.ContentCanvas.startLoading())
    yield put(actions.UI.FlashMessages.add(FLASH_MESSAGE_ID, message, 'info', 0))
    try {
        yield* waitUntilDone()
    } finally {
        yield put(actions.UI.FlashMessages.add(FLASH_MESSAGE_ID, message, 'info', 1))
    }
}

/**
 * "Create and copy" in the dimension switcher closes its dialog right away, and the Neos UI shows nothing until the
 * adopted page is loaded.
 *
 * The content canvas stops the loading bar once it has loaded the adopted page. If the adoption fails, the UI switches
 * back to the previous dimension without loading a page, so the bar is stopped here.
 *
 * The adoption request answers with a redirect and cannot report nodes whose translation failed, so they are asked
 * for once the adopted page, which the page tree focuses, is loaded.
 */
function* showAdoptionProgress(translate) {
    yield takeEvery(actionTypes.UI.NodeVariantCreationDialog.CREATE_AND_COPY, function* () {
        let adoptedPageLoaded = false
        yield* showProgress(
            translate('adoption.translating', 'The page is being copied and translated. This can take a moment.'),
            function* () {
                const { adoptedPageRequested } = yield race({
                    adoptedPageRequested: take(actionTypes.UI.ContentCanvas.SET_SRC),
                    previousDimensionRestored: take(actionTypes.CR.ContentDimensions.SET_ACTIVE),
                })
                if (adoptedPageRequested) {
                    yield take(actionTypes.UI.ContentCanvas.STOP_LOADING)
                    adoptedPageLoaded = true
                } else {
                    yield put(actions.UI.ContentCanvas.stopLoading())
                }
            }
        )

        const adoptedPageContextPath = yield select(selectors.UI.PageTree.getFocused)
        if (adoptedPageLoaded && adoptedPageContextPath) {
            yield put(
                actions.Changes.persistChanges([
                    {
                        type: 'Sitegeist.LostInTranslation:ReportAdoptionTranslationFailures',
                        subject: adoptedPageContextPath,
                        payload: {},
                    },
                ])
            )
        }
    })
}

const isFromOtherDimension = (contextPath, activeDimensions) => {
    try {
        const { dimensionSpacePoint } = JSON.parse(contextPath)
        return Object.keys(activeDimensions).some(
            (dimensionName) => dimensionSpacePoint?.[dimensionName] !== activeDimensions[dimensionName]
        )
    } catch {
        return false
    }
}

/**
 * A paste is saved with a change request, which translates content copied from another language before it answers.
 *
 * The Neos UI sends one change request at a time: changes dispatched while another request is running wait for it and
 * go out right after it. So the request with the pasted nodes ends with the first end of saving if nothing was being
 * saved on paste, and with the second one otherwise.
 */
function* showPasteProgress(translate) {
    yield takeEvery(actionTypes.CR.Nodes.COMMIT_PASTE, function* (action) {
        if (action.payload !== CLIPBOARD_MODE_COPY) {
            return
        }
        const clipboard = yield select(selectors.CR.Nodes.clipboardNodesContextPathsSelector)
        const activeDimensions = yield select(selectors.CR.ContentDimensions.active)
        if (!activeDimensions || !clipboard?.some((contextPath) => isFromOtherDimension(contextPath, activeDimensions))) {
            return
        }

        let remainingSaveEnds = (yield select((state) => state?.ui?.remote?.isSaving)) ? 2 : 1
        yield* showProgress(
            translate('paste.translating', 'The content is being copied and translated. This can take a moment.'),
            function* () {
                while (remainingSaveEnds > 0) {
                    yield take(actionTypes.UI.Remote.FINISH_SAVING)
                    remainingSaveEnds--
                }
                yield put(actions.UI.ContentCanvas.stopLoading())
            }
        )
    })
}

export function registerTranslationProgress(globalRegistry) {
    const sagas = globalRegistry.get('sagas')
    const withTranslate =
        (saga) =>
        ({ globalRegistry }) => {
            const i18nRegistry = globalRegistry.get('i18n')
            return saga((id, fallback) =>
                i18nRegistry.translate(id, fallback, {}, 'Sitegeist.LostInTranslation', 'Main')
            )
        }

    sagas.set('Sitegeist.LostInTranslation/showAdoptionProgress', { saga: withTranslate(showAdoptionProgress) })
    sagas.set('Sitegeist.LostInTranslation/showPasteProgress', { saga: withTranslate(showPasteProgress) })
}
