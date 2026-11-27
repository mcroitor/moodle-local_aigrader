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
 * AMD module for grading essays with AI.
 *
 * Supports Moodle 5.1 TinyMCE 6 (editor_tiny) and plain textarea fallback,
 * multi-slot manual grading pages, status badges, and status filtering.
 *
 * @module     local_essay_ai_grader/grade_essay
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {call as fetchCall} from 'core/ajax';
import Notification from 'core/notification';
import Templates from 'core/templates';
import {get_string as getString} from 'core/str';

const COMPONENT = 'local_essay_ai_grader';
const COMMENT_NAME_PATTERN = /^q(\d+):(\d+)_-comment$/;

const STATUS_META = {
    awaiting_review: {
        strKey: 'status_awaiting_review',
        fallback: 'Awaiting Review',
        badgeClass: 'bg-secondary',
    },
    queued: {
        strKey: 'status_queued',
        fallback: 'Queued',
        badgeClass: 'bg-info text-dark',
    },
    ai_drafted: {
        strKey: 'status_ai_drafted',
        fallback: 'AI-Drafted',
        badgeClass: 'bg-warning text-dark',
    },
    teacher_finalized: {
        strKey: 'status_teacher_finalized',
        fallback: 'Teacher-Finalized',
        badgeClass: 'bg-success',
    },
    failed: {
        strKey: 'status_failed',
        fallback: 'Failed',
        badgeClass: 'bg-danger',
    },
};

/**
 * Resolve a localized Moodle string with a safe English fallback.
 *
 * @param {string} key Language string key
 * @param {string} fallback Fallback text if key is not yet defined
 * @param {Object|string} [param] Optional string placeholder parameter
 * @returns {Promise<string>}
 */
async function getText(key, fallback, param) {
    try {
        const value = await getString(key, COMPONENT, param);
        if (value && !value.startsWith('[[')) {
            return value;
        }
    } catch (e) {
        // Use fallback below.
    }
    return fallback;
}

/**
 * Wrap Moodle's Notification.confirm in a Promise.
 *
 * @param {string} title Modal title
 * @param {string} message Confirmation prompt
 * @param {string} yesLabel Confirm button label
 * @param {string} noLabel Cancel button label
 * @returns {Promise<boolean>}
 */
function confirmOverwrite(title, message, yesLabel, noLabel) {
    return new Promise((resolve) => {
        Notification.confirm(
            title,
            message,
            yesLabel,
            noLabel,
            () => resolve(true),
            () => resolve(false)
        );
    });
}

/**
 * Read current plain text from TinyMCE 6 or fallback textarea.
 *
 * @param {HTMLTextAreaElement} textarea Comment textarea
 * @returns {string}
 */
function getCommentPlainText(textarea) {
    const editor = textarea.id ? window.tinyMCE?.get(textarea.id) : null;
    if (editor) {
        return editor.getContent({format: 'text'}).trim();
    }
    return (textarea.value || '').trim();
}

/**
 * Write feedback HTML into TinyMCE 6 and synchronize the underlying textarea.
 *
 * @param {HTMLTextAreaElement} textarea Comment textarea
 * @param {string} html Sanitized feedback HTML
 */
function setCommentContent(textarea, html) {
    const editor = textarea.id ? window.tinyMCE?.get(textarea.id) : null;
    if (editor) {
        editor.setContent(html);
        editor.save();
    }
    textarea.value = html;
    textarea.dispatchEvent(new Event('input', {bubbles: true}));
    textarea.dispatchEvent(new Event('change', {bubbles: true}));
}

/**
 * Render and place a status badge inside the slot's badge container.
 *
 * @param {HTMLElement} controlsEl Controls container
 * @param {string} statusKey Status identifier
 */
async function renderStatusBadge(controlsEl, statusKey) {
    const slot = controlsEl.querySelector('[data-ai-status-slot]');
    if (!slot) {
        return;
    }
    const meta = STATUS_META[statusKey] || STATUS_META.awaiting_review;
    const effectiveKey = STATUS_META[statusKey] ? statusKey : 'awaiting_review';
    const label = await getText(meta.strKey, meta.fallback);

    const {html, js} = await Templates.renderForPromise(`${COMPONENT}/status_badge`, {
        status: effectiveKey,
        label,
        badgeclass: meta.badgeClass,
        [`is_${effectiveKey}`]: true,
    });
    Templates.replaceNodeContents(slot, html, js);
}

/**
 * Render or update the non-binding AI score hint beside the mark input and in controls.
 * NEVER modifies the numerical mark input value (human-in-the-loop invariant).
 *
 * @param {HTMLElement} controlsEl Controls container
 * @param {number} qubaid Question usage by activity ID
 * @param {number} slot Question slot number
 * @param {string} scoreText Formatted score string (e.g. "8/10")
 */
async function renderScoreHint(controlsEl, qubaid, slot, scoreText) {
    if (!scoreText) {
        return;
    }

    const prefix = await getText('ai_suggested_score', 'AI suggested score');
    const draftLabel = await getText('ai_draft_badge', 'AI Draft');
    const hintText = `${prefix}: ${scoreText} — ${draftLabel}`;

    const controlsHint = controlsEl.querySelector('[data-ai-score-hint]');
    if (controlsHint) {
        controlsHint.textContent = hintText;
        controlsHint.classList.remove('d-none');
    }

    const markInput = document.querySelector(`input[name="q${qubaid}:${slot}_-mark"]`);
    if (markInput && markInput.parentElement) {
        const hintKey = `${qubaid}:${slot}`;
        let markHint = markInput.parentElement.querySelector(`[data-ai-mark-hint="${hintKey}"]`);
        if (!markHint) {
            markHint = document.createElement('span');
            markHint.className = 'badge bg-info text-dark ms-2 local-essay-ai-mark-hint';
            markHint.dataset.aiMarkHint = hintKey;
            markHint.setAttribute('role', 'status');
            markHint.setAttribute('aria-live', 'polite');
            markInput.insertAdjacentElement('afterend', markHint);
        }
        markHint.textContent = hintText;
    }
}

/**
 * Find the best container to append the controls under a comment textarea.
 *
 * @param {HTMLTextAreaElement} textarea Comment textarea
 * @returns {HTMLElement}
 */
function findControlsContainer(textarea) {
    return textarea.closest('.felement, .feditor, .comment') || textarea.parentElement;
}

/**
 * Attach grading behavior to a single (qubaid, slot) comment textarea.
 *
 * @param {HTMLTextAreaElement} textarea Comment textarea
 * @param {number} qubaid Question usage by activity ID
 * @param {number} slot Question slot number
 * @param {Object} options Runtime options
 * @param {Function} onStatusChanged Callback invoked when slot status changes
 * @returns {Promise<Object>} Tracked slot descriptor
 */
async function attachSlotControls(textarea, qubaid, slot, options, onStatusChanged) {
    textarea.dataset.aiGraderInitialized = '1';

    const buttonLabel = await getText('button_grade_with_ai', 'Grade with AI');
    const sandboxNotice = await getText(
        'sandbox_notice',
        'Sandbox mode: AI output is a preview only.'
    );

    const {html, js} = await Templates.renderForPromise(`${COMPONENT}/grade_controls`, {
        qubaid,
        slot,
        sandbox: options.sandbox,
        buttonlabel: buttonLabel,
        sandboxnotice: sandboxNotice,
    });

    const parent = findControlsContainer(textarea);
    Templates.appendNodeContents(parent, html, js);

    const controlsEl = parent.querySelector(
        `.local-essay-ai-grader-controls[data-qubaid="${qubaid}"][data-slot="${slot}"]`
    );

    const rawStatus = options.statuses?.[`${qubaid}:${slot}`];
    const initialStatus = (typeof rawStatus === 'string' ? rawStatus : rawStatus?.status) || 'awaiting_review';
    const queBlock = textarea.closest('.que');
    if (queBlock) {
        queBlock.dataset.aiStatus = initialStatus;
    }

    if (controlsEl) {
        await renderStatusBadge(controlsEl, initialStatus);

        if (rawStatus && typeof rawStatus === 'object' &&
                rawStatus.suggested_score !== null && rawStatus.suggested_score !== undefined &&
                rawStatus.max_score !== null && rawStatus.max_score !== undefined) {
            await renderScoreHint(
                controlsEl,
                qubaid,
                slot,
                `${rawStatus.suggested_score}/${rawStatus.max_score}`
            );
        }

        const button = controlsEl.querySelector('[data-action="grade-with-ai"]');
        if (button) {
            button.addEventListener('click', async(e) => {
                e.preventDefault();
                await handleGradeClick({
                    button,
                    controlsEl,
                    textarea,
                    queBlock,
                    qubaid,
                    slot,
                    sandbox: options.sandbox,
                    onStatusChanged,
                });
            });
        }
    }

    return {
        qubaid,
        slot,
        status: initialStatus,
        queBlock,
    };
}

/**
 * Handle click on "Grade with AI" for a specific essay slot.
 *
 * @param {Object} params Handler parameters
 */
async function handleGradeClick({
    button,
    controlsEl,
    textarea,
    queBlock,
    qubaid,
    slot,
    sandbox,
    onStatusChanged,
}) {
    const existingText = getCommentPlainText(textarea);
    if (existingText.length > 0) {
        const title = await getText('confirm_overwrite_title', 'Replace existing comment?');
        const message = await getText(
            'confirm_overwrite_comment',
            'Existing comment text will be replaced by the AI-generated draft. Continue?'
        );
        const yesLabel = await getText('confirm_replace_action', 'Replace');
        const noLabel = await getString('cancel', 'moodle');

        const confirmed = await confirmOverwrite(title, message, yesLabel, noLabel);
        if (!confirmed) {
            return;
        }
    }

    const spinner = button.querySelector('[data-ai-spinner]');
    const labelEl = button.querySelector('[data-ai-button-label]');
    const originalLabel = labelEl ? labelEl.textContent : '';

    button.disabled = true;
    if (spinner) {
        spinner.classList.remove('d-none');
    }
    if (labelEl) {
        labelEl.textContent = await getText('grading_in_progress', 'AI is generating feedback...');
    }

    try {
        const result = await fetchCall([{
            methodname: 'local_essay_ai_grader_grade_essay',
            args: {qubaid, slot},
        }])[0];

        if (result && result.success) {
            setCommentContent(textarea, result.feedback || '');

            const scoreDisplay = result.score ||
                (result.score_max ? `${result.score_earned}/${result.score_max}` : '');
            await renderScoreHint(controlsEl, qubaid, slot, scoreDisplay);

            const isSandboxResult = Boolean(result.sandbox || sandbox);
            if (!isSandboxResult) {
                await renderStatusBadge(controlsEl, 'ai_drafted');
                if (queBlock) {
                    queBlock.dataset.aiStatus = 'ai_drafted';
                }
                onStatusChanged(qubaid, slot, 'ai_drafted');
            }

            const completeMsg = await getText(
                'grading_complete',
                'AI feedback generated successfully'
            );
            if (isSandboxResult) {
                const sandboxPrefix = await getText(
                    'sandbox_notice',
                    'Sandbox mode: AI output is a preview only.'
                );
                Notification.addNotification({
                    message: `${sandboxPrefix} ${completeMsg}`,
                    type: 'warning',
                });
            } else {
                Notification.addNotification({
                    message: completeMsg,
                    type: 'success',
                });
            }
        } else {
            const errorMsg = result?.error ||
                await getText('grading_error', 'Error generating AI feedback');
            Notification.addNotification({
                message: errorMsg,
                type: 'error',
            });
        }
    } catch (error) {
        if (error && (error.errorcode || error.backtrace)) {
            Notification.exception(error);
        } else {
            Notification.addNotification({
                message: error?.message || await getText('grading_error', 'Error generating AI feedback'),
                type: 'error',
            });
        }
    } finally {
        button.disabled = false;
        if (spinner) {
            spinner.classList.add('d-none');
        }
        if (labelEl) {
            labelEl.textContent = originalLabel;
        }
    }
}

/**
 * Inject the AI status filter bar above the manual grading form when multiple slots exist.
 *
 * @param {Array<Object>} trackedSlots Tracked essay slots
 * @returns {Promise<Function>} Function to refresh filter counts and visibility
 */
async function initStatusFilter(trackedSlots) {
    const form = document.querySelector('#manualgradingform, #region-main form.mform, #region-main form');
    if (!form || document.querySelector('[data-region="ai-status-filter"]')) {
        return () => {};
    }

    let activeFilter = 'all';

    const buildCounts = () => {
        const counts = {
            all: trackedSlots.length,
            awaiting_review: 0,
            queued: 0,
            ai_drafted: 0,
            teacher_finalized: 0,
            failed: 0,
        };
        trackedSlots.forEach((item) => {
            const key = STATUS_META[item.status] ? item.status : 'awaiting_review';
            counts[key] += 1;
        });
        return counts;
    };

    const counts = buildCounts();
    const filterLabel = await getText('status_filter_label', 'Filter by AI status:');
    const allLabel = await getText('status_filter_all', 'All');

    const options = [
        {
            value: 'all',
            text: allLabel,
            active: true,
            hascount: true,
            count: counts.all,
        },
    ];

    for (const [key, meta] of Object.entries(STATUS_META)) {
        options.push({
            value: key,
            text: await getText(meta.strKey, meta.fallback),
            active: false,
            hascount: true,
            count: counts[key],
        });
    }

    const {html, js} = await Templates.renderForPromise(`${COMPONENT}/status_filter`, {
        label: filterLabel,
        options,
    });

    const wrapper = document.createElement('div');
    form.parentElement.insertBefore(wrapper, form);
    Templates.replaceNodeContents(wrapper, html, js);

    const filterEl = wrapper.querySelector('[data-region="ai-status-filter"]');

    const applyFilter = () => {
        const updatedCounts = buildCounts();
        if (filterEl) {
            Object.entries(updatedCounts).forEach(([key, count]) => {
                const countEl = filterEl.querySelector(`[data-filter-count="${key}"]`);
                if (countEl) {
                    countEl.textContent = String(count);
                }
            });
        }

        trackedSlots.forEach((item) => {
            if (!item.queBlock) {
                return;
            }
            const visible = activeFilter === 'all' || item.status === activeFilter;
            item.queBlock.classList.toggle('d-none', !visible);
        });
    };

    if (filterEl) {
        filterEl.querySelectorAll('[data-action="filter-ai-status"]').forEach((btn) => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                activeFilter = btn.dataset.status || 'all';

                filterEl.querySelectorAll('[data-action="filter-ai-status"]').forEach((other) => {
                    const isActive = other === btn;
                    other.classList.toggle('btn-primary', isActive);
                    other.classList.toggle('active', isActive);
                    other.classList.toggle('btn-outline-secondary', !isActive);
                    other.setAttribute('aria-pressed', isActive ? 'true' : 'false');
                });

                applyFilter();
            });
        });
    }

    return applyFilter;
}

/**
 * Initialize AI essay grading controls on manual grading pages.
 *
 * @param {Object} [config={}] Page configuration from PHP hook
 * @param {boolean} [config.sandbox=false] Whether sandbox mode is active
 * @param {boolean} [config.isgradingreport=false] Whether page is mod/quiz/report.php?mode=grading
 * @param {number} [config.contextid=0] Current Moodle context ID
 * @param {Object} [config.statuses={}] Existing statuses keyed by "{qubaid}:{slot}"
 */
export async function init(config = {}) {
    const textareas = document.querySelectorAll('textarea[name$="_-comment"]');
    if (!textareas.length) {
        return;
    }

    const options = {
        sandbox: Boolean(config.sandbox),
        isgradingreport: Boolean(config.isgradingreport),
        contextid: Number(config.contextid || 0),
        statuses: config.statuses || {},
    };

    const trackedSlots = [];
    let refreshFilter = () => {};

    const onStatusChanged = (qubaid, slot, newStatus) => {
        const match = trackedSlots.find((item) => item.qubaid === qubaid && item.slot === slot);
        if (match) {
            match.status = newStatus;
        }
        refreshFilter();
    };

    for (const textarea of textareas) {
        if (textarea.dataset.aiGraderInitialized === '1') {
            continue;
        }
        const match = (textarea.name || '').match(COMMENT_NAME_PATTERN);
        if (!match) {
            continue;
        }

        const qubaid = parseInt(match[1], 10);
        const slot = parseInt(match[2], 10);

        if (document.querySelector(`.local-essay-ai-grader-controls[data-qubaid="${qubaid}"][data-slot="${slot}"]`)) {
            continue;
        }

        const tracked = await attachSlotControls(textarea, qubaid, slot, options, onStatusChanged);
        trackedSlots.push(tracked);
    }

    if (options.isgradingreport && trackedSlots.length > 1) {
        refreshFilter = await initStatusFilter(trackedSlots);
    }
}
