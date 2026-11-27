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
 * AMD module for suggesting a grading rubric in the Essay question edit form.
 *
 * @module     local_essay_ai_grader/suggest_rubric
 * @copyright  2026 Mihail Croitor <mcroitor@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {call as fetchCall} from 'core/ajax';
import Notification from 'core/notification';
import Templates from 'core/templates';
import {get_string as getString} from 'core/str';

const COMPONENT = 'local_essay_ai_grader';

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
 * Read HTML and plain text from a Moodle TinyMCE 6 or plain textarea field.
 *
 * @param {HTMLTextAreaElement} textarea Target textarea
 * @returns {{html: string, text: string}}
 */
function readEditorField(textarea) {
    const editor = textarea.id ? window.tinyMCE?.get(textarea.id) : null;
    if (editor) {
        return {
            html: editor.getContent() || '',
            text: editor.getContent({format: 'text'}).trim(),
        };
    }
    const raw = textarea.value || '';
    const stripped = raw.replace(/<[^>]*>/g, ' ').replace(/&nbsp;/gi, ' ').trim();
    return {
        html: raw,
        text: stripped,
    };
}

/**
 * Convert plain-text rubric output to safe HTML paragraphs if it does not already contain HTML tags.
 *
 * @param {string} content Rubric text or HTML
 * @returns {string}
 */
function toEditorHtml(content) {
    if (/<[a-z][\s\S]*>/i.test(content)) {
        return content;
    }
    const div = document.createElement('div');
    div.textContent = content;
    return div.innerHTML
        .split(/\r?\n\r?\n/)
        .map((para) => `<p>${para.replace(/\r?\n/g, '<br>')}</p>`)
        .join('');
}

/**
 * Write rubric content into TinyMCE 6 and synchronize the underlying textarea.
 *
 * @param {HTMLTextAreaElement} textarea Grader info textarea
 * @param {string} rubric Rubric text or HTML
 */
function writeEditorField(textarea, rubric) {
    const editor = textarea.id ? window.tinyMCE?.get(textarea.id) : null;
    if (editor) {
        const html = toEditorHtml(rubric);
        editor.setContent(html);
        editor.save();
        textarea.value = html;
    } else {
        textarea.value = rubric;
    }
    textarea.dispatchEvent(new Event('input', {bubbles: true}));
    textarea.dispatchEvent(new Event('change', {bubbles: true}));
}

/**
 * Initialize the "Suggest Rubric" button on the Essay question edit form.
 *
 * @param {number} contextId Course/category context ID for capability validation
 */
export async function init(contextId) {
    const graderTextarea = document.querySelector('#id_graderinfo, textarea[name="graderinfo[text]"]');
    const questionTextarea = document.querySelector('#id_questiontext, textarea[name="questiontext[text]"]');
    const defaultMarkInput = document.querySelector('#id_defaultmark, input[name="defaultmark"]');

    if (!graderTextarea || !questionTextarea) {
        return;
    }

    if (graderTextarea.dataset.aiRubricInitialized === '1' ||
            document.querySelector('[data-action="suggest-rubric"]')) {
        return;
    }
    graderTextarea.dataset.aiRubricInitialized = '1';

    const wrapper = graderTextarea.closest('#fitem_id_graderinfo .felement, .felement') ||
        graderTextarea.parentElement;

    if (!wrapper) {
        return;
    }

    const buttonLabel = await getText('button_suggest_rubric', 'Suggest Rubric');
    const {html, js} = await Templates.renderForPromise(`${COMPONENT}/suggest_rubric_button`, {
        buttonlabel: buttonLabel,
    });

    const container = document.createElement('div');
    wrapper.prepend(container);
    Templates.replaceNodeContents(container, html, js);

    const button = container.querySelector('[data-action="suggest-rubric"]');
    if (!button) {
        return;
    }

    button.addEventListener('click', async(e) => {
        e.preventDefault();

        const questionData = readEditorField(questionTextarea);
        if (!questionData.text) {
            Notification.addNotification({
                message: await getText(
                    'suggest_rubric_empty_question',
                    'Please enter the question text before requesting a rubric suggestion.'
                ),
                type: 'warning',
            });
            return;
        }

        const existingGrader = readEditorField(graderTextarea);
        if (existingGrader.text) {
            const title = await getText(
                'confirm_overwrite_rubric_title',
                'Replace grader instructions?'
            );
            const message = await getText(
                'confirm_overwrite_rubric',
                'Existing grader instructions will be replaced by the AI-generated rubric. Continue?'
            );
            const yesLabel = await getText('confirm_replace_action', 'Replace');
            const noLabel = await getString('cancel', 'moodle');

            const confirmed = await confirmOverwrite(title, message, yesLabel, noLabel);
            if (!confirmed) {
                return;
            }
        }

        const parsedMark = parseFloat(defaultMarkInput?.value);
        const defaultmark = Number.isFinite(parsedMark) && parsedMark > 0 ? parsedMark : 10;

        const spinner = button.querySelector('[data-ai-spinner]');
        const labelEl = button.querySelector('[data-ai-button-label]');
        const originalLabel = labelEl ? labelEl.textContent : '';

        button.disabled = true;
        if (spinner) {
            spinner.classList.remove('d-none');
        }
        if (labelEl) {
            labelEl.textContent = await getText(
                'suggest_rubric_in_progress',
                'Generating rubric...'
            );
        }

        try {
            const result = await fetchCall([{
                methodname: 'local_essay_ai_grader_suggest_rubric',
                args: {
                    contextid: Number(contextId),
                    questiontext: questionData.html || questionData.text,
                    defaultmark,
                },
            }])[0];

            if (result && result.success && result.rubric) {
                writeEditorField(graderTextarea, result.rubric);
                Notification.addNotification({
                    message: await getText(
                        'suggest_rubric_complete',
                        'Rubric suggestion inserted into grader instructions.'
                    ),
                    type: 'success',
                });
            } else {
                Notification.addNotification({
                    message: result?.error || await getText(
                        'suggest_rubric_error',
                        'Error generating rubric suggestion.'
                    ),
                    type: 'error',
                });
            }
        } catch (error) {
            if (error && (error.errorcode || error.backtrace)) {
                Notification.exception(error);
            } else {
                Notification.addNotification({
                    message: error?.message || await getText(
                        'suggest_rubric_error',
                        'Error generating rubric suggestion.'
                    ),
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
    });
}
