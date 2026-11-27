// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * AMD module for queueing and polling bulk AI essay grading on Quiz report pages.
 *
 * @module     local_essay_ai_grader/bulk_grade
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {call as fetchCall} from 'core/ajax';
import Notification from 'core/notification';
import Templates from 'core/templates';
import {get_string as getString} from 'core/str';

const COMPONENT = 'local_essay_ai_grader';
const POLL_INTERVAL_MS = 3000;
const MAX_POLL_ERRORS = 3;

/**
 * Resolve a localized Moodle string with a safe English fallback.
 *
 * @param {string} key Language string key
 * @param {string} fallback Fallback text if key is not yet defined
 * @returns {Promise<string>}
 */
async function getText(key, fallback) {
    try {
        const value = await getString(key, COMPONENT);
        if (value && !value.startsWith('[[')) {
            return value;
        }
    } catch (e) {
        // Use fallback below.
    }
    return fallback;
}

/**
 * Initialize bulk AI grading controls on Quiz overview/grading report pages.
 *
 * @param {number} quizId Quiz instance ID
 * @param {number} contextId Quiz module context ID
 */
export async function init(quizId, contextId) {
    if (document.querySelector('[data-region="ai-bulk-controls"]')) {
        return;
    }

    const anchor = document.querySelector(
        '#region-main .quizattemptcounts, #region-main .box, #region-main form, #region-main'
    );
    if (!anchor) {
        return;
    }

    const buttonLabel = await getText(
        'bulk_grade_button',
        'Run AI Assistant for Ungraded Essays'
    );
    const {html, js} = await Templates.renderForPromise(`${COMPONENT}/bulk_grade_controls`, {
        buttonlabel: buttonLabel,
    });

    const mountPoint = document.createElement('div');
    if (anchor.id === 'region-main') {
        anchor.prepend(mountPoint);
    } else {
        anchor.parentElement.insertBefore(mountPoint, anchor);
    }
    Templates.replaceNodeContents(mountPoint, html, js);

    const root = mountPoint.querySelector('[data-region="ai-bulk-controls"]');
    if (!root) {
        return;
    }

    const button = root.querySelector('[data-action="bulk-grade-ai"]');
    const spinner = root.querySelector('[data-ai-spinner]');
    const labelEl = root.querySelector('[data-ai-button-label]');
    const queuedBadge = root.querySelector('[data-ai-queued-badge]');
    const statusTextEl = root.querySelector('[data-ai-bulk-status-text]');
    const progressWrapper = root.querySelector('[data-ai-progress-wrapper]');
    const progressBar = root.querySelector('[data-ai-progress-bar]');

    let pollTimerId = null;

    const resetButton = () => {
        if (button) {
            button.disabled = false;
        }
        if (spinner) {
            spinner.classList.add('d-none');
        }
        if (labelEl) {
            labelEl.textContent = buttonLabel;
        }
    };

    const updateProgressUI = async(remaining, totalQueued) => {
        const safeTotal = Math.max(1, totalQueued);
        const completed = Math.max(0, safeTotal - Math.max(0, remaining));
        const percent = Math.min(100, Math.round((completed / safeTotal) * 100));

        const queuedLabel = await getText('bulk_grade_queued_label', 'Queued essays');
        if (queuedBadge) {
            queuedBadge.textContent = `${queuedLabel}: ${Math.max(0, remaining)}`;
            queuedBadge.classList.remove('d-none');
        }

        if (progressWrapper && progressBar) {
            progressWrapper.classList.remove('d-none');
            progressBar.style.width = `${percent}%`;
            progressBar.setAttribute('aria-valuenow', String(percent));
            progressBar.classList.toggle('progress-bar-animated', remaining > 0);
        }

        if (statusTextEl) {
            statusTextEl.classList.remove('d-none');
            statusTextEl.textContent = remaining > 0
                ? await getText('bulk_grade_polling', 'Processing AI feedback drafts in background...')
                : await getText('bulk_grade_complete', 'All queued AI feedback drafts are complete.');
        }
    };

    const startPolling = (totalQueued) => {
        let consecutiveErrors = 0;

        const poll = async() => {
            try {
                const status = await fetchCall([{
                    methodname: 'local_essay_ai_grader_get_bulk_status',
                    args: {
                        quizid: Number(quizId),
                        contextid: Number(contextId),
                    },
                }])[0];

                consecutiveErrors = 0;
                const remaining = Number(status?.queued ?? 0);
                await updateProgressUI(remaining, totalQueued);

                if (remaining <= 0) {
                    pollTimerId = null;
                    resetButton();
                    Notification.addNotification({
                        message: await getText(
                            'bulk_grade_complete',
                            'All queued AI feedback drafts are complete.'
                        ),
                        type: 'success',
                    });
                    return;
                }

                pollTimerId = window.setTimeout(poll, POLL_INTERVAL_MS);
            } catch (error) {
                consecutiveErrors += 1;
                if (consecutiveErrors >= MAX_POLL_ERRORS) {
                    pollTimerId = null;
                    resetButton();
                    if (error && (error.errorcode || error.backtrace)) {
                        Notification.exception(error);
                    } else {
                        Notification.addNotification({
                            message: error?.message || await getText(
                                'bulk_grade_error',
                                'Error running bulk AI grading.'
                            ),
                            type: 'error',
                        });
                    }
                    return;
                }
                pollTimerId = window.setTimeout(poll, POLL_INTERVAL_MS);
            }
        };

        pollTimerId = window.setTimeout(poll, POLL_INTERVAL_MS);
    };

    if (!button) {
        return;
    }

    button.addEventListener('click', async(e) => {
        e.preventDefault();

        if (pollTimerId !== null) {
            window.clearTimeout(pollTimerId);
            pollTimerId = null;
        }

        button.disabled = true;
        if (spinner) {
            spinner.classList.remove('d-none');
        }
        if (labelEl) {
            labelEl.textContent = await getText('bulk_grade_in_progress', 'Queueing essays...');
        }

        try {
            const result = await fetchCall([{
                methodname: 'local_essay_ai_grader_queue_bulk_grading',
                args: {
                    quizid: Number(quizId),
                    contextid: Number(contextId),
                },
            }])[0];

            const newlyQueued = Number(result?.queued ?? result?.count ?? 0);
            const alreadyQueued = Number(result?.skipped ?? 0);
            const activeTotal = newlyQueued + alreadyQueued;

            if (activeTotal <= 0) {
                resetButton();
                if (queuedBadge) {
                    queuedBadge.classList.add('d-none');
                }
                if (progressWrapper) {
                    progressWrapper.classList.add('d-none');
                }
                Notification.addNotification({
                    message: result?.message || await getText(
                        'bulk_grade_none',
                        'No ungraded essays found to queue.'
                    ),
                    type: 'info',
                });
                return;
            }

            await updateProgressUI(activeTotal, activeTotal);
            startPolling(activeTotal);
        } catch (error) {
            resetButton();
            if (error && (error.errorcode || error.backtrace)) {
                Notification.exception(error);
            } else {
                Notification.addNotification({
                    message: error?.message || await getText(
                        'bulk_grade_error',
                        'Error running bulk AI grading.'
                    ),
                    type: 'error',
                });
            }
        }
    });
}
