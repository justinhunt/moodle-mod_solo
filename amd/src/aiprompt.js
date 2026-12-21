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
 * AI instruction preset menus in the activity settings.
 *
 * Choosing a preset loads its text into the AI grade or AI feedback instructions box named by the menu's
 * data-target. If the box holds anything other than the site default or the last preset loaded, the teacher
 * is asked first. The menu then goes back to "--", so the same preset can be loaded again.
 *
 * @module     mod_solo/aiprompt
 * @copyright  2026 Justin Hunt (poodllsupport@gmail.com)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Fragment from 'core/fragment';
import Notification from 'core/notification';
import {getString} from 'core/str';

/**
 * Does replacing this text need the teacher's go-ahead?
 *
 * @param {String} current what is in the box now
 * @param {String} sitedefault the instructions a new activity starts with
 * @param {String|null} lastloaded the text the menu last put in the box, if any
 * @return {Boolean}
 */
const needsConfirmation = (current, sitedefault, lastloaded) => {
    const text = current.trim();
    return text !== '' && text !== sitedefault.trim() && (lastloaded === null || text !== lastloaded.trim());
};

/**
 * Set up one preset menu.
 *
 * @param {HTMLSelectElement} select
 * @param {Number} contextid
 */
const initSelect = (select, contextid) => {
    const target = document.getElementById(select.dataset.target);
    if (!target) {
        return;
    }
    let lastloaded = null;

    select.addEventListener('change', async() => {
        const promptid = parseInt(select.value, 10);
        if (!promptid) {
            return;
        }
        try {
            const text = await Fragment.loadFragment('mod_solo', 'ai_prompt', contextid, {
                promptid: promptid,
                prompttype: select.dataset.soloAiprompt,
            });
            if (needsConfirmation(target.value, select.dataset.default || '', lastloaded)) {
                try {
                    await Notification.saveCancelPromise(
                        getString('aipromptreplace_title', 'mod_solo'),
                        getString('aipromptreplace', 'mod_solo'),
                        getString('aipromptreplace_button', 'mod_solo'),
                        {triggerElement: select}
                    );
                } catch (cancelled) {
                    return;
                }
            }
            target.value = text;
            lastloaded = text;
            // Let the form know the box changed, so leaving the page warns about unsaved changes.
            target.dispatchEvent(new Event('change', {bubbles: true}));
        } catch (error) {
            Notification.exception(error);
        } finally {
            select.value = '0';
        }
    });
};

/**
 * Set up the preset menus on the page.
 *
 * @param {Object} props
 * @param {Number} props.contextid the context the presets are loaded in: the course when adding an activity
 */
export const init = (props) => {
    document.querySelectorAll('select[data-solo-aiprompt]').forEach((select) => initSelect(select, props.contextid));
};
