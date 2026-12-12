/**
 * AI Learning Activities - teacher interface.
 *
 * Generation form, the list of generated activities, check-before-release and removal with undo.
 * Learners, the teacher preview and the activity editor all use the LMS Labs player
 * (player/player.js), shown by play.php in a frame.
 *
 * @module     mod_aiactivities/teacher
 * @copyright  2026 LMS-Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/notification', 'mod_aiactivities/combobox'], function(Notification, Combobox) {
    'use strict';

    var CONFIG = null;
    var activities = [];
    var undoTimer = null; // Dismisses the undo bar shown after a removal.
    var deleteInFlight = false; // Guards against a second removal before the first lands.
    var UNDO_WINDOW_MS = 8000; // How long the undo offer stays on screen.
    var selectedAlaJobLevels = []; // Multi-select job levels (pill buttons)
    var selectedAlaJobRoles = []; // Multi-select job roles (chips input)
    var reviewSeen = []; // Ids of the activities the teacher opened (previewed or edited) while the set waits for review.
    var reviewStartedAt = 0; // When the review panel was shown, for the review time sent on release.

    // ========== LANGUAGE STRINGS ==========


    /**
     * Look up a user-facing string supplied by PHP in CONFIG.strings.
     *
     * @param {String} key The language string key.
     * @param {String} fallback English text used when the key was not supplied.
     * @return {String} The localised string, or the English fallback.
     */
    function str(key, fallback) {
        var s = (CONFIG && CONFIG.strings) ? CONFIG.strings[key] : null;
        return (s === undefined || s === null || s === '') ? fallback : s;
    }

    /**
     * Look up a language string that carries a single {$a} placeholder.
     *
     * PHP hands the strings over unresolved, so the substitution happens here.
     *
     * @param {String} key The string identifier.
     * @param {String} value The value to put in place of the placeholder.
     * @return {String} The resolved string.
     */
    function strWithParam(key, value) {
        var template = str(key, '');
        if (!template) {
            return String(value === undefined || value === null ? '' : value);
        }

        return template.replace('{$a}', String(value === undefined || value === null ? '' : value));
    }

    /**
     * Human readable label for an activity type (the twenty LMS Labs player types and Flashcards).
     *
     * @param {String} type The internal activity type identifier.
     * @return {String} The localised label, or the raw type when unrecognised.
     */
    function activityTypeLabel(type) {
        var labels = (CONFIG && CONFIG.typelabels) || {};
        return labels[type] || (type ? String(type) : '');
    }

    /**
     * The line that names an activity in the teacher's list: its question or instruction.
     *
     * @param {Object} act The activity.
     * @return {String} The text.
     */
    function actTitle(act) {
        var text = act ? String(act.prompt || act.title || '') : '';
        return text.length > 140 ? text.slice(0, 137) + '...' : text;
    }

    /**
     * The activity types currently ticked in the generation form.
     *
     * @return {String[]} The checked type identifiers, in the order they appear.
     */
    function selectedActivityTypes() {
        var boxes = document.querySelectorAll('#ala-activity-types .ala-type-checkbox');
        var selected = [];
        Array.prototype.forEach.call(boxes, function(box) {
            if (box.checked) {
                selected.push(box.value);
            }
        });

        return selected;
    }

    // ========== NOTIFICATIONS ==========

    /**
     * Show a non-blocking error notification.
     *
     * @param {String} message The message to display.
     * @return {void}
     */
    function notifyError(message) {
        try {
            Notification.addNotification({message: message, type: 'error'});
        } catch (e) {
            // Notification subsystem unavailable - nothing further we can do.
        }
    }

    /**
     * Show a non-blocking success notification.
     *
     * @param {String} message The message to display.
     * @return {void}
     */
    function notifySuccess(message) {
        try {
            Notification.addNotification({message: message, type: 'success'});
        } catch (e) {
            // Notification subsystem unavailable - nothing further we can do.
        }
    }

    // ========== SHARED DOM HELPERS ==========

    /**
     * Bind an activation handler that fires on both click and keyboard (Enter / Space),
     * so elements rendered as clickable divs remain keyboard operable.
     *
     * @param {Element} el The element to bind.
     * @param {Function} fn Handler, called with the element as `this`.
     * @return {void}
     */
    function onActivate(el, fn) {
        if (!el) {
            return;
        }
        el.addEventListener('click', fn);
        el.addEventListener('keydown', function(e) {
            if (e.key === 'Enter' || e.key === ' ' || e.key === 'Spacebar') {
                e.preventDefault();
                fn.call(el, e);
            }
        });
    }

    /**
     * Whether the viewer has asked for reduced motion.
     *
     * @return {Boolean} True when animations should be skipped.
     */
    function prefersReducedMotion() {
        return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    }

    // -- Industry & Sector Data (supplied, already localised, by PHP in CONFIG.taxonomy) --

    /**
     * Whether a value is a real array.
     *
     * @param {*} value The value to test.
     * @return {Boolean} True when the value is an array.
     */
    function isArray(value) {
        return Object.prototype.toString.call(value) === '[object Array]';
    }

    /**
     * Normalise one sector list into {value, label} pairs.
     *
     * `value` is the canonical English string sent to the generation API; `label`
     * is the translated display text. Plain strings and the older `name`-only
     * shape are accepted so nothing throws part way through a PHP upgrade.
     *
     * @param {Array} list The raw sector list from CONFIG.taxonomy.
     * @return {Array} Array of {value: String, label: String}; empty when unusable.
     */
    function normaliseSectors(list) {
        if (!isArray(list)) {
            return [];
        }
        var out = [];
        list.forEach(function(sector) {
            if (typeof sector === 'string') {
                if (sector) {
                    out.push({value: sector, label: sector});
                }
                return;
            }
            if (!sector) {
                return;
            }
            var value = sector.value || sector.name;
            if (!value) {
                return;
            }
            out.push({value: value, label: sector.label || sector.name || value});
        });
        return out;
    }

    /**
     * The industry taxonomy provided by PHP, normalised to {value, label, sectors}.
     *
     * @return {Array} Array of industry objects; empty when CONFIG.taxonomy is absent.
     */
    function getTaxonomy() {
        if (!CONFIG || !isArray(CONFIG.taxonomy)) {
            return [];
        }
        var out = [];
        CONFIG.taxonomy.forEach(function(entry) {
            if (typeof entry === 'string') {
                if (entry) {
                    out.push({value: entry, label: entry, sectors: []});
                }
                return;
            }
            if (!entry) {
                return;
            }
            var value = entry.value || entry.name;
            if (!value) {
                return;
            }
            out.push({
                value: value,
                label: entry.label || entry.name || value,
                sectors: normaliseSectors(entry.sectors)
            });
        });
        return out;
    }

    /**
     * The sector list for an industry, keyed by its canonical value.
     *
     * @param {String} industry The canonical industry value (the industry select's value).
     * @return {Array} Array of {value: String, label: String}; empty when unknown.
     */
    function getIndustrySectors(industry) {
        if (!industry) {
            return [];
        }
        var list = getTaxonomy();
        var i;
        for (i = 0; i < list.length; i++) {
            if (list[i].value === industry) {
                return list[i].sectors;
            }
        }
        // Tolerate a stored selection that was captured as a display label.
        for (i = 0; i < list.length; i++) {
            if (list[i].label === industry) {
                return list[i].sectors;
            }
        }
        return [];
    }

    /**
     * Append one option per industry to a select element. The option value is the
     * canonical English string; the option text is the translated label.
     *
     * @param {Element} el The select element to populate.
     * @return {void}
     */
    function populateIndustrySelect(el) {
        if (!el) {
            return;
        }
        getTaxonomy().forEach(function(ind) {
            var o = document.createElement('option');
            o.value = ind.value;
            o.textContent = ind.label;
            el.appendChild(o);
        });
    }

    /**
     * Rebuild a sector select for the chosen industry.
     *
     * @param {Element} el The sector select element.
     * @param {String} industry The canonical value of the currently chosen industry.
     * @return {void}
     */
    function populateSectorSelect(el, industry) {
        if (!el) {
            return;
        }
        el.innerHTML = '';
        var placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = str('js_sector_placeholder', 'Select sector (optional)...');
        el.appendChild(placeholder);
        getIndustrySectors(industry).forEach(function(sector) {
            var o = document.createElement('option');
            o.value = sector.value;
            o.textContent = sector.label;
            el.appendChild(o);
        });
        el.disabled = !industry;
    }

    // ========== AJAX HELPERS ==========

    /**
     * POST an action to the module's AJAX endpoint.
     *
     * @param {String} action The server-side action name.
     * @param {Object} params Additional POST parameters.
     * @param {Function} callback Receives the decoded response, or an {ok: false, error} object.
     * @return {void}
     */
    function ajaxCall(action, params, callback) {
        params.action = action;
        params.sesskey = CONFIG.sesskey;
        params.cmid = CONFIG.cmid;

        var xhr = new XMLHttpRequest();
        xhr.open('POST', CONFIG.ajaxurl, true);
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
        xhr.onreadystatechange = function() {
            if (xhr.readyState !== 4) {
                return;
            }
            if (xhr.status < 200 || xhr.status >= 300) {
                callback({
                    ok: false,
                    error: str('js_err_http', 'Request failed') + ' (HTTP ' + xhr.status + ')'
                });
                return;
            }
            try {
                callback(JSON.parse(xhr.responseText));
            } catch (e) {
                callback({ok: false, error: str('js_err_parse', 'Could not read the server response.')});
            }
        };

        var encoded = [];
        for (var key in params) {
            if (params.hasOwnProperty(key)) {
                encoded.push(encodeURIComponent(key) + '=' + encodeURIComponent(params[key]));
            }
        }
        xhr.send(encoded.join('&'));
    }

    // ========== ESTIMATED TIME ==========
    var clockSvg = '<i class="fa-solid fa-clock ala-ico ala-ico-24" aria-hidden="true"></i>';

    /**
     * Format an estimated duration as a short human readable string.
     *
     * @param {Number} totalSeconds The estimate in seconds.
     * @return {String} A localised duration label.
     */
    function formatEtaTime(totalSeconds) {
        var minutes = Math.ceil(totalSeconds / 60);
        if (minutes < 1) {
            return str('js_eta_underminute', 'Under 1 minute');
        }
        if (minutes === 1) {
            return '~1 ' + str('js_eta_minute', 'minute');
        }
        if (minutes < 60) {
            return '~' + minutes + ' ' + str('js_eta_minutes', 'minutes');
        }
        var hours = Math.floor(minutes / 60);
        var rem = minutes % 60;
        if (rem === 0) {
            return '~' + hours + ' ' + (hours === 1 ? str('js_eta_hour', 'hour') : str('js_eta_hours', 'hours'));
        }
        return '~' + hours + ' ' +
            (hours === 1 ? str('js_eta_hr', 'hr') : str('js_eta_hrs', 'hrs')) + ' ' +
            rem + ' ' + str('js_eta_min', 'min');
    }

    /**
     * Estimate how long a set of activities will take.
     *
     * @param {Array} acts The activity objects.
     * @return {Object} {seconds: Number, counts: Object} keyed by activity type.
     */
    function calculateActivityEta(acts) {
        var totalSeconds = 0;
        var counts = {};
        var parts = function(act) {
            var lists = ['options', 'statements', 'pairs', 'items', 'steps', 'gaps', 'cards'];
            for (var i = 0; i < lists.length; i++) {
                if (act[lists[i]] && act[lists[i]].length) {
                    return act[lists[i]].length;
                }
            }
            return 1;
        };
        acts.forEach(function(act) {
            var t = act.type || 'unknown';
            counts[t] = (counts[t] || 0) + 1;
            totalSeconds += 30 + Math.min(8, parts(act)) * 12;
        });
        return {seconds: totalSeconds, counts: counts};
    }

    /**
     * Build the "estimated completion time" banner markup.
     *
     * @param {Array} acts The activity objects.
     * @return {String} Escaped HTML for the banner.
     */
    function buildEtaBannerHtml(acts) {
        var eta = calculateActivityEta(acts);
        var timeStr = formatEtaTime(eta.seconds);
        var parts = [];
        for (var key in eta.counts) {
            if (eta.counts.hasOwnProperty(key)) {
                parts.push(eta.counts[key] + ' ' + activityTypeLabel(key));
            }
        }
        var detail = acts.length + ' ' + str('js_eta_activities', 'activities') +
            (parts.length > 0 ? ' (' + parts.join(', ') + ')' : '');
        return '<div class="ala-eta-banner">' +
            '<div class="ala-eta-icon-wrap" aria-hidden="true">' + clockSvg + '</div>' +
            '<div class="ala-eta-body">' +
            '<span class="ala-eta-label">' +
            escapeHtml(str('js_eta_label', 'Estimated completion time')) + '</span>' +
            '<span class="ala-eta-time">' + escapeHtml(timeStr) + '</span>' +
            '<span class="ala-eta-detail">' + escapeHtml(detail) + '</span>' +
            '</div></div>';
    }

    /**
     * Escape a value for safe interpolation into HTML, including attribute values.
     *
     * Numbers and false are stringified rather than dropped, so escapeHtml(0)
     * returns '0' and not the empty string.
     *
     * @param {*} text The value to escape.
     * @return {String} The escaped text; empty string for null/undefined/''.
     */
    function escapeHtml(text) {
        if (text === null || text === undefined || text === '') {
            return '';
        }
        return String(text)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    // ========== TEACHER EDIT MODE ==========

    /**
     * Open the activity editor (play.php in edit mode) for one activity.
     *
     * @param {Number} index Index into the activities array.
     * @return {void}
     */
    function openTeacherEdit(index) {
        var activity = activities[index];
        if (!activity) {
            return;
        }
        markReviewed(activity);
        clearUndoDelete();
        showFrame('ala-teacher-edit', 'ala-edit-content', 'ala-edit-label',
            str('js_edit_heading', 'Editing: ') + activityTypeLabel(activity.type) + ' - ' + actTitle(activity),
            {mode: 'edit', index: index});
    }

    /**
     * Show play.php in a frame in one of the teacher's panels, in place of the activity list.
     *
     * @param {String} sectionId The panel to show.
     * @param {String} contentId The element the frame goes in.
     * @param {String} labelId The element for the panel's heading.
     * @param {String} label The heading.
     * @param {Object} params The play.php parameters (mode, index).
     * @return {void}
     */
    function showFrame(sectionId, contentId, labelId, label, params) {
        var manageSection = document.getElementById('ala-manage-section');
        var section = document.getElementById(sectionId);
        var content = document.getElementById(contentId);
        var labelEl = document.getElementById(labelId);
        if (!section || !content) {
            return;
        }
        if (manageSection) {
            manageSection.style.display = 'none';
        }
        section.style.display = 'block';
        var container = section.closest('.ala-container');
        if (container) {
            container.classList.add('ala-framing');
        }
        if (labelEl) {
            labelEl.textContent = label;
        }
        var url = CONFIG.playurl + (CONFIG.playurl.indexOf('?') > -1 ? '&' : '?') +
            'mode=' + encodeURIComponent(params.mode) + '&index=' + encodeURIComponent(params.index) +
            '&t=' + Date.now();
        var frame = document.createElement('iframe');
        frame.className = 'ala-player-frame' + (params.mode === 'edit' ? ' ala-player-frame--edit' : '');
        frame.title = label;
        frame.src = url;
        frame.setAttribute('allow', 'fullscreen; autoplay');
        content.innerHTML = '';
        content.appendChild(frame);
        section.scrollIntoView({block: 'start', behavior: prefersReducedMotion() ? 'auto' : 'smooth'});
    }

    /**
     * Hide a frame panel and go back to the activity list.
     *
     * @param {String} sectionId The panel to hide.
     * @param {String} contentId The element holding the frame.
     * @return {void}
     */
    function hideFrame(sectionId, contentId) {
        var manageSection = document.getElementById('ala-manage-section');
        var section = document.getElementById(sectionId);
        var content = document.getElementById(contentId);
        if (section) {
            section.style.display = 'none';
            var container = section.closest('.ala-container');
            if (container) {
                container.classList.remove('ala-framing');
            }
        }
        if (content) {
            content.innerHTML = '';
        }
        if (manageSection) {
            manageSection.style.display = 'block';
        }
    }

    /**
     * Fetch the set as it is now stored (after an edit in the editor frame) and redraw the list.
     *
     * @param {Function} [done] Called once the list is redrawn.
     * @return {void}
     */
    function reloadSet(done) {
        ajaxCall('getset', {}, function(result) {
            if (result && result.ok && Array.isArray(result.activities)) {
                activities = result.activities;
                refreshActivityList();
            }
            if (done) {
                done(result);
            }
        });
    }

    /**
     * Messages from the player and editor frames (same origin only).
     *
     * @param {MessageEvent} e The message.
     * @return {void}
     */
    function onFrameMessage(e) {
        if (e.origin !== window.location.origin || !e.data || typeof e.data.type !== 'string') {
            return;
        }
        if (e.data.type === 'aiact:saved') {
            hideFrame('ala-teacher-edit', 'ala-edit-content');
            reloadSet(function() {
                notifySuccess(str('js_edit_saved', 'Activity updated.'));
            });
        } else if (e.data.type === 'aiact:close') {
            hideFrame('ala-teacher-edit', 'ala-edit-content');
        }
    }

    /**
     * Close the activity editor without saving.
     *
     * @return {void}
     */
    function closeTeacherEdit() {
        hideFrame('ala-teacher-edit', 'ala-edit-content');
    }

    /**
     * Build one row of the teacher's activity list.
     *
     * @param {Object} act The activity data.
     * @param {Number} idx Zero based index of the activity.
     * @return {String} Escaped HTML for the row.
     */
    function buildPreviewItemHtml(act, idx) {
        var editLabel = escapeHtml(str('js_edit_activity', 'Edit activity'));
        var playLabel = escapeHtml(str('js_preview_activity', 'Preview activity'));
        // Naming the activity keeps the rows apart for anyone listening to the
        // list rather than looking at it.
        var deleteLabel = escapeHtml(strWithParam('js_delete_named', actTitle(act)));
        var onlyOne = activities.length <= 1;
        return '<div class="ala-preview-item ala-preview-clickable" data-activity-index="' + idx + '">' +
            '<span class="ala-preview-num">' + (idx + 1) + '</span>' +
            '<span class="ala-preview-type">' + escapeHtml(activityTypeLabel(act.type)) + '</span>' +
            '<span class="ala-preview-title">' + escapeHtml(actTitle(act)) + '</span>' +
            '<span class="ala-preview-edit" data-edit-index="' + idx + '" role="button" tabindex="0"' +
            ' title="' + editLabel + '" aria-label="' + editLabel + '">' +
            '<i class="fa-solid fa-pen ala-ico ala-ico-16" aria-hidden="true"></i></span>' +
            '<span class="ala-preview-play" data-preview-index="' + idx + '" role="button" tabindex="0"' +
            ' title="' + playLabel + '" aria-label="' + playLabel + '">' +
            '<i class="fa-solid fa-play ala-ico ala-ico-16" aria-hidden="true"></i></span>' +
            '<span class="ala-preview-delete" data-delete-index="' + idx + '" role="button" tabindex="0"' +
            ' aria-disabled="' + (onlyOne ? 'true' : 'false') + '"' +
            ' title="' + deleteLabel + '" aria-label="' + deleteLabel + '">' +
            '<i class="fa-solid fa-trash-can ala-ico ala-ico-16" aria-hidden="true"></i></span>' +
            '</div>';
    }

    /**
     * Rebuild the teacher's list of generated activities.
     *
     * @return {void}
     */
    function refreshActivityList() {
        var previewEl = document.getElementById('ala-activities-preview');
        if (!previewEl) {
            return;
        }

        var html = buildEtaBannerHtml(activities);
        activities.forEach(function(act, idx) {
            html += buildPreviewItemHtml(act, idx);
        });
        previewEl.innerHTML = html;

        bindPreviewItemClicks(previewEl);
    }

    /**
     * Bind the edit / preview controls in the teacher's activity list.
     *
     * @param {Element} previewEl The list container.
     * @return {void}
     */
    function bindPreviewItemClicks(previewEl) {
        var editBtns = previewEl.querySelectorAll('.ala-preview-edit');
        editBtns.forEach(function(btn) {
            onActivate(btn, function(e) {
                e.stopPropagation();
                openTeacherEdit(parseInt(btn.getAttribute('data-edit-index'), 10));
            });
        });

        var playBtns = previewEl.querySelectorAll('.ala-preview-play');
        playBtns.forEach(function(btn) {
            onActivate(btn, function(e) {
                e.stopPropagation();
                openTeacherPreview(parseInt(btn.getAttribute('data-preview-index'), 10));
            });
        });

        var deleteBtns = previewEl.querySelectorAll('.ala-preview-delete');
        deleteBtns.forEach(function(btn) {
            onActivate(btn, function(e) {
                e.stopPropagation();
                confirmDeleteActivity(parseInt(btn.getAttribute('data-delete-index'), 10));
            });
        });

        var items = previewEl.querySelectorAll('.ala-preview-clickable');
        items.forEach(function(item) {
            item.addEventListener('click', function() {
                openTeacherPreview(parseInt(item.getAttribute('data-activity-index'), 10));
            });
        });
    }

    /**
     * Ask the teacher to confirm, then remove one activity from the set.
     *
     * @param {Number} idx Zero based index of the activity to remove.
     * @return {void}
     */
    function confirmDeleteActivity(idx) {
        var act = activities[idx];
        if (!act) {
            return;
        }

        if (activities.length <= 1) {
            notifyError(str('error_delete_last',
                'This is the only activity left. Generate more before removing it.'));
            return;
        }

        Notification.confirm(
            str('js_delete_title', 'Remove this activity?'),
            strWithParam('js_delete_message', actTitle(act)),
            str('js_delete_confirm', 'Remove'),
            str('js_delete_cancel', 'Keep it'),
            function() {
                deleteActivity(idx);
            }
        );
    }

    /**
     * Remove one activity, then offer to put it back.
     *
     * @param {Number} idx Zero based index of the activity to remove.
     * @return {void}
     */
    function deleteActivity(idx) {
        var act = activities[idx];
        if (!act || deleteInFlight) {
            return;
        }

        var removedTitle = actTitle(act);
        deleteInFlight = true;
        setDeleteControlsBusy(true);

        ajaxCall('deleteactivity', {
            activityindex: idx,
            // Sent so the server can refuse a request that was prepared against
            // a different version of the list, rather than removing whatever now
            // happens to sit at this position.
            expectedcount: activities.length,
            expectedtype: act.type || '',
            expectedtitle: String(act.id || act.title || '')
        }, function(result) {
            deleteInFlight = false;
            setDeleteControlsBusy(false);

            if (!result || !result.ok) {
                notifyError((result && result.error) ||
                    str('js_err_deletefailed', 'The activity could not be removed.'));
                return;
            }

            activities = result.activities;
            refreshActivityList();
            showUndoDelete(idx, result.removed, removedTitle);
        });
    }

    /**
     * Disable or re-enable the remove controls while a request is in flight.
     *
     * @param {Boolean} busy Whether a removal is in progress.
     * @return {void}
     */
    function setDeleteControlsBusy(busy) {
        var btns = document.querySelectorAll('#ala-activities-preview .ala-preview-delete');
        Array.prototype.forEach.call(btns, function(btn) {
            btn.setAttribute('aria-disabled', busy ? 'true' : 'false');
            btn.classList.toggle('ala-is-busy', !!busy);
            if (busy) {
                btn.removeAttribute('tabindex');
            } else {
                btn.setAttribute('tabindex', '0');
            }
        });
    }

    /**
     * Show the undo bar for a few seconds after a removal.
     *
     * @param {Number} idx The position the activity was removed from.
     * @param {Object} removed The activity data, to send back on undo.
     * @param {String} title The activity title, for the message.
     * @return {void}
     */
    function showUndoDelete(idx, removed, title) {
        var previewEl = document.getElementById('ala-activities-preview');
        if (!previewEl) {
            return;
        }

        clearUndoDelete();

        var bar = document.createElement('div');
        bar.id = 'ala-undo-delete';
        bar.className = 'ala-undo-bar';

        // The message is the live region; the button sits outside it, because a
        // control inside a live region is announced as part of the status text.
        var message = document.createElement('span');
        message.className = 'ala-undo-text';
        message.setAttribute('role', 'status');
        message.setAttribute('aria-live', 'polite');
        message.textContent = strWithParam('js_deleted_notice', title);

        var undoBtn = document.createElement('button');
        undoBtn.type = 'button';
        undoBtn.className = 'ala-link-btn ala-undo-btn';
        undoBtn.textContent = str('js_delete_undo', 'Undo');
        undoBtn.addEventListener('click', function() {
            if (undoTimer) {
                clearTimeout(undoTimer);
                undoTimer = null;
            }
            undoBtn.disabled = true;
            restoreActivity(idx, removed, bar);
        });

        bar.appendChild(message);
        bar.appendChild(undoBtn);
        previewEl.parentNode.insertBefore(bar, previewEl);

        // The row that had focus has just been replaced, so send focus somewhere
        // useful rather than letting it fall to the top of the page.
        undoBtn.focus();

        undoTimer = setTimeout(clearUndoDelete, UNDO_WINDOW_MS);
    }

    /**
     * Remove the undo bar and cancel its timer.
     *
     * @return {void}
     */
    function clearUndoDelete() {
        if (undoTimer) {
            clearTimeout(undoTimer);
            undoTimer = null;
        }
        var bar = document.getElementById('ala-undo-delete');
        if (bar && bar.parentNode) {
            bar.parentNode.removeChild(bar);
        }
    }

    /**
     * Put a removed activity back where it came from.
     *
     * @param {Number} idx The position to restore it to.
     * @param {Object} removed The activity data returned by the removal.
     * @param {Element} bar The undo bar, kept on screen until the restore succeeds.
     * @return {void}
     */
    function restoreActivity(idx, removed, bar) {
        ajaxCall('restoreactivity', {
            activityindex: idx,
            expectedcount: activities.length,
            activityjson: JSON.stringify(removed)
        }, function(result) {
            if (!result || !result.ok) {
                // The activity only exists in this closure, so the offer has to
                // stay on screen for the teacher to try again.
                var retry = bar ? bar.querySelector('.ala-undo-btn') : null;
                if (retry) {
                    retry.disabled = false;
                }
                notifyError((result && result.error) ||
                    str('js_err_restorefailed', 'The activity could not be put back.'));
                return;
            }

            clearUndoDelete();
            activities = result.activities;
            refreshActivityList();
        });
    }

    /**
     * Escape a value for use inside a double-quoted HTML attribute.
     *
     * escapeHtml() is now fully attribute safe; this remains as a named alias so
     * call sites continue to read clearly.
     *
     * @param {*} text The value to escape.
     * @return {String} The escaped text.
     */
    function escapeAttr(text) {
        return escapeHtml(text);
    }

    // ========== TEACHER PREVIEW MODE ==========

    /**
     * Preview the set exactly as a learner sees it, opened at one activity (or at the start with -1).
     *
     * @param {Number} index Index into the activities array, or -1 for the start screen.
     * @return {void}
     */
    function openTeacherPreview(index) {
        // The undo bar lives in the section about to be hidden, so take the
        // offer away rather than letting it expire where nobody can see it.
        clearUndoDelete();
        var activity = activities[index];
        if (activity) {
            markReviewed(activity);
        }
        showFrame('ala-teacher-preview', 'ala-preview-content', 'ala-preview-label',
            activity ? str('js_preview_heading', 'Preview: ') + activityTypeLabel(activity.type) + ' - ' + actTitle(activity)
                : str('js_preview_learner', 'Preview as a learner'),
            {mode: 'preview', index: index});
    }

    /**
     * Leave the preview and return to the activity list.
     *
     * @return {void}
     */
    function closeTeacherPreview() {
        hideFrame('ala-teacher-preview', 'ala-preview-content');
    }

    // ===================================================================
    // TEACHER: GENERATE ACTIVITIES
    // ===================================================================
    /**
     * Apply the selected/unselected state to one worker-level pill, keeping the
     * checkbox state in sync with the model.
     *
     * @param {Element} pill The pill element.
     * @param {Boolean} active Whether the pill is currently selected.
     * @return {void}
     */
    function setJobLevelPillState(pill, active) {
        if (!pill) {
            return;
        }
        pill.checked = active;
    }

    /**
     * Reflect selectedAlaJobLevels onto every rendered worker-level pill, so the
     * checked state matches the model after a bulk change (for
     * example the regenerate path restoring a previous selection).
     *
     * @return {void}
     */
    function syncJobLevelPills() {
        var container = document.getElementById('ala-job-level-pills');
        if (!container) {
            return;
        }
        container.querySelectorAll('.ala-level-pill').forEach(function(pill) {
            setJobLevelPillState(pill, selectedAlaJobLevels.indexOf(pill.getAttribute('data-value')) > -1);
        });
    }

    /**
     * Redraw the selected job-role chips.
     *
     * @return {void}
     */
    function renderAlaJobRoleChips() {
        var container = document.getElementById('ala-job-role-chips');
        if (!container) {
            return;
        }
        // MDS Tag (removable): one per job role.
        container.innerHTML = selectedAlaJobRoles.map(function(role, idx) {
            return '<span class="mds-tag mds-tag--removable ala-role-chip"><span class="mds-tag__body">' +
                '<span class="mds-tag__content"><span class="mds-tag__name">' + escapeHtml(role) + '</span></span></span>' +
                '<button type="button" class="mds-close-button btn-close mds-close-button--sm mds-tag__remove ala-chip-remove"' +
                ' data-idx="' + idx + '" aria-label="' + escapeAttr(strWithParam('js_cb_remove', role)) + '"></button></span>';
        }).join('');
        container.querySelectorAll('.ala-chip-remove').forEach(function(btn) {
            btn.addEventListener('click', function() {
                selectedAlaJobRoles.splice(parseInt(btn.getAttribute('data-idx'), 10), 1);
                renderAlaJobRoleChips();
            });
        });
        var input = document.getElementById('ala-job-role-input');
        if (input) {
            input.disabled = selectedAlaJobRoles.length >= 5;
        }
    }

    /**
     * Show or hide one collapsible fieldset and keep its ARIA state in sync.
     *
     * @param {Element} toggle The checkbox controlling the section.
     * @param {Element} fields The container being shown or hidden.
     * @return {void}
     */
    function applySectionToggle(toggle, fields) {
        var open = !!toggle.checked;
        fields.style.display = open ? 'block' : 'none';
        fields.hidden = !open;
    }

    /**
     * Bind the collapsible scenario and voiceover fieldsets to their checkboxes.
     *
     * Previously done by an inline <script> in view.php. Safe to call on any page:
     * students never see these controls, so every lookup is null checked, and the
     * function binds each toggle only once even if it is called again.
     *
     * @return {void}
     */
    function bindSectionToggles() {
        var sections = [
            {toggleId: 'ala-scenario-toggle', fieldsId: 'ala-scenario-fields'},
            {toggleId: 'ala-voiceover-toggle', fieldsId: 'ala-voiceover-fields'}
        ];

        sections.forEach(function(section) {
            var toggle = document.getElementById(section.toggleId);
            var fields = document.getElementById(section.fieldsId);
            if (!toggle || !fields) {
                return;
            }
            if (toggle.getAttribute('data-ala-toggle-bound') === '1') {
                return;
            }
            toggle.setAttribute('data-ala-toggle-bound', '1');
            toggle.setAttribute('aria-controls', section.fieldsId);
            applySectionToggle(toggle, fields);
            toggle.addEventListener('change', function() {
                applySectionToggle(toggle, fields);
            });
        });
    }

    /**
     * Turn the language and industry fields into MDS Comboboxes.
     *
     * @return {void}
     */
    function initComboboxes() {
        var strings = {
            clear: str('js_cb_clear', 'Clear'),
            showoptions: str('js_cb_showoptions', 'Show options'),
            remove: str('js_cb_remove', 'Remove {$a}'),
            noresults: str('js_cb_noresults', 'No matches for \'{$a}\'. Check the spelling.'),
            results: str('js_cb_results', '{$a} results available')
        };
        document.querySelectorAll('.ala-container [data-ala-combobox]').forEach(function(wrapper) {
            Combobox.enhance(wrapper, strings);
        });
    }

    /**
     * Wire up the teacher-facing generation, regeneration and management UI.
     *
     * @return {void}
     */
    function initTeacherForm() {
        // Restore textarea content from sessionStorage if a regeneration reload just occurred
        var savedContent = sessionStorage.getItem('ala_content_' + CONFIG.cmid);
        if (savedContent) {
            var restoredEl = document.getElementById('ala-content');
            if (restoredEl) {
                restoredEl.value = savedContent;
            }
            sessionStorage.removeItem('ala_content_' + CONFIG.cmid);
        }

        // Fetch credits
        ajaxCall('getcredits', {}, function(result) {
            var creditsEl = document.getElementById('ala-credits-value');
            if (creditsEl && result.ok && result.credits !== null) {
                creditsEl.textContent = result.credits;
            }
        });

        // Update total cost when activity count or voiceover toggle changes
        var activityCountEl = document.getElementById('ala-activitycount');
        var totalCostEl = document.getElementById('ala-total-cost');
        var costPerActEl = document.getElementById('ala-cost-per-activity');
        var voiceoverToggleEl = document.getElementById('ala-voiceover-toggle');
        /**
         * Recalculate the displayed credit cost for the current settings.
         *
         * @return {void}
         */
        function updateAlaCost() {
            var count = activityCountEl ? parseInt(activityCountEl.value, 10) || 5 : 5;
            var voOn = voiceoverToggleEl && voiceoverToggleEl.checked;
            // Bring your own AI: work on the site's own AI uses no LMS Labs credits. A set the site's own
            // AI writes is narrated free of credits whichever voice reads it.
            var ownAi = (CONFIG && CONFIG.ownai) || {};
            var rate = (ownAi.text ? 0 : 2) + (voOn && !ownAi.text && !ownAi.voice ? 1 : 0);
            var creditsUnit = str('js_credits_unit', 'credits');
            var free = str('js_byok_nocredits', 'No LMS Labs credits');
            if (costPerActEl) {
                costPerActEl.textContent = rate === 0 ? free : rate + ' ' + creditsUnit;
            }
            if (totalCostEl) {
                totalCostEl.textContent = rate === 0 ? free : (count * rate) + ' ' + creditsUnit;
            }
        }
        if (activityCountEl) {
            activityCountEl.addEventListener('change', updateAlaCost);
        }
        if (voiceoverToggleEl) {
            // The show/hide of #ala-voiceover-fields is handled once, in
            // bindSectionToggles(); only the cost recalculation is bound here.
            voiceoverToggleEl.addEventListener('change', updateAlaCost);
        }
        // The Mustache template leaves the cost spans empty, and updateAlaCost() is
        // otherwise only reached via change events - run it once so the summary is
        // correct on first paint.
        updateAlaCost();

        // Activity type checkboxes, and the link that re-ticks all of them.
        var selectAllTypesBtn = document.getElementById('ala-types-all');
        if (selectAllTypesBtn) {
            selectAllTypesBtn.addEventListener('click', function() {
                document.querySelectorAll('#ala-activity-types .ala-type-checkbox').forEach(function(box) {
                    box.checked = true;
                });
            });
        }

        // Job level pills  -  multi-select toggle.
        var pillContainer = document.getElementById('ala-job-level-pills');
        if (pillContainer) {
            pillContainer.addEventListener('change', function(e) {
                var pill = e.target.closest('.ala-level-pill');
                if (!pill) {
                    return;
                }
                var val = pill.getAttribute('data-value');
                var idx = selectedAlaJobLevels.indexOf(val);
                if (pill.checked && idx === -1) {
                    selectedAlaJobLevels.push(val);
                } else if (!pill.checked && idx > -1) {
                    selectedAlaJobLevels.splice(idx, 1);
                }
            });
            // Make sure the checkboxes match the model from the very first paint.
            syncJobLevelPills();
        }

        // Industry SELECT and sector SELECT population
        var alaIndustryEl = document.getElementById('ala-scenario-industry');
        var alaSectorEl = document.getElementById('ala-scenario-sector');
        if (alaIndustryEl) {
            populateIndustrySelect(alaIndustryEl);
            alaIndustryEl.addEventListener('change', function() {
                if (alaSectorEl) {
                    populateSectorSelect(alaSectorEl, alaIndustryEl.value);
                }
            });
        }

        // Language and industry are MDS Comboboxes drawn over their native selects.
        initComboboxes();

        // Voice gender is an MDS Radio group; the hidden #ala-voice-gender keeps the value.
        var voiceGenderHidden = document.getElementById('ala-voice-gender');
        document.querySelectorAll('input[name="ala-voice-gender"]').forEach(function(radio) {
            radio.addEventListener('change', function() {
                if (radio.checked && voiceGenderHidden) {
                    voiceGenderHidden.value = radio.value;
                }
            });
        });

        // Job role chips  -  press Enter or comma to add, max 5.
        var roleInput = document.getElementById('ala-job-role-input');
        if (roleInput) {
            roleInput.addEventListener('keydown', function(e) {
                if (e.key === 'Enter' || e.key === ',') {
                    e.preventDefault();
                    var val = roleInput.value.trim().replace(/,$/, '');
                    if (val && selectedAlaJobRoles.indexOf(val) === -1 && selectedAlaJobRoles.length < 5) {
                        selectedAlaJobRoles.push(val);
                        renderAlaJobRoleChips();
                    }
                    roleInput.value = '';
                }
            });
        }

        // Generate button
        var genBtn = document.getElementById('ala-generate-btn');
        if (genBtn) {
            genBtn.addEventListener('click', function() {
                var content = document.getElementById('ala-content').value.trim();
                if (!content) {
                    Notification.alert(
                        str('js_dialog_title', 'AI Learning Activities'),
                        str('error_no_content', 'Please add some content before generating activities.')
                    );
                    return;
                }

                var language = document.getElementById('ala-language').value;
                var activitycount = parseInt(document.getElementById('ala-activitycount').value, 10);
                var activitytypes = selectedActivityTypes();

                if (activitytypes.length === 0) {
                    Notification.alert(
                        str('js_dialog_title', 'AI Learning Activities'),
                        str('js_types_none', 'Choose at least one activity type before generating.')
                    );
                    return;
                }

                // Show progress
                genBtn.disabled = true;
                genBtn.textContent = str('generating', 'Generating...');
                var progressBar = document.getElementById('ala-progress-bar');
                if (progressBar) {
                    progressBar.style.display = 'block';
                }

                var fill = document.getElementById('ala-progress-fill');
                var progressText = document.getElementById('ala-progress-text');
                var pct = 0;
                var interval = setInterval(function() {
                    pct = Math.min(pct + Math.random() * 8, 90);
                    if (fill) {
                        fill.style.width = pct + '%';
                    }
                }, 500);

                /* Cap the polling loop at ~7.5 minutes so a stuck job cannot poll forever. */
                var MAX_GEN_POLLS = 150;
                var pollCount = 0;

                var voiceoverOn = voiceoverToggleEl && voiceoverToggleEl.checked;
                var params = {
                    content: content,
                    language: language,
                    activitycount: activitycount,
                    activitytypes: activitytypes.join(',')
                };

                var scenarioToggle = document.getElementById('ala-scenario-toggle');
                if (scenarioToggle && scenarioToggle.checked) {
                    params.scenariomode = '1';
                    var countryEl = document.getElementById('ala-scenario-country');
                    var industryEl = document.getElementById('ala-scenario-industry');
                    if (countryEl && countryEl.value.trim()) {
                        params.scenariocountry = countryEl.value.trim();
                    }
                    if (industryEl && industryEl.value.trim()) {
                        params.scenarioindustry = industryEl.value.trim();
                    }
                    var sectorEl = document.getElementById('ala-scenario-sector');
                    if (sectorEl && sectorEl.value.trim()) {
                        params.scenariosector = sectorEl.value.trim();
                    }
                    if (selectedAlaJobLevels.length > 0) {
                        params.scenarioworkerlevel = selectedAlaJobLevels.join(', ');
                    }
                    if (selectedAlaJobRoles.length > 0) {
                        params.scenariojobroles = selectedAlaJobRoles.join(', ');
                    }
                }

                if (voiceoverOn) {
                    params.voiceoverenabled = '1';
                    var voiceGenderEl = document.getElementById('ala-voice-gender');
                    var voiceIdEl = document.getElementById('ala-voice-id');
                    params.voicegender = voiceGenderEl ? voiceGenderEl.value : 'female';
                    params.voiceid = voiceIdEl ? voiceIdEl.value : 'Zephyr';
                }

                /* V1.5.49 ASYNC: Start job (~500ms), then poll every 3s. Bypasses proxy timeout. */
                /**
                 * Abort generation, clear the fake progress animation and report the failure.
                 *
                 * @param {String} msg The message to show.
                 * @return {void}
                 */
                function handleGenError(msg) {
                    clearInterval(interval);
                    genBtn.disabled = false;
                    genBtn.textContent = str('js_generate_btn', 'Generate Activities');
                    if (progressBar) {
                        progressBar.style.display = 'none';
                    }
                    notifyError(msg || str('js_err_genfailed', 'Generation failed.'));
                }

                /**
                 * Poll the async generation job until it finishes, errors or times out.
                 *
                 * @param {String} jobId The job identifier returned by generate_async.
                 * @return {void}
                 */
                function doPoll(jobId) {
                    pollCount++;
                    if (pollCount > MAX_GEN_POLLS) {
                        handleGenError(str('js_err_gentimeout',
                            'Generation is taking longer than expected. Please try again.'));
                        return;
                    }
                    ajaxCall('poll_job', {jobId: jobId}, function(pollResult) {
                        if (!pollResult || !pollResult.ok) {
                            handleGenError((pollResult && pollResult.error) ||
                                str('js_err_pollfailed', 'Could not check the generation job.'));
                            return;
                        }
                        if (pollResult.status === 'done') {
                            clearInterval(interval);
                            if (fill) {
                                fill.style.width = '100%';
                            }
                            var result = pollResult.result;
                            if (result && result.ok && result.activities) {
                                // Save generated activities to the Moodle DB before reloading.
                                // The generate_async case starts the job and returns immediately
                                // without saving  -  so the save must happen here after polling.
                                var saveParams = {
                                    jobid: jobId,
                                    activitiesjson: JSON.stringify(result.activities),
                                    content: content,
                                    language: language,
                                    activitycount: activitycount,
                                    activitytypes: activitytypes.join(',')
                                };
                                if (voiceoverOn) {
                                    saveParams.voiceoverenabled = '1';
                                    var vgEl = document.getElementById('ala-voice-gender');
                                    var viEl = document.getElementById('ala-voice-id');
                                    saveParams.voicegender = vgEl ? vgEl.value : 'female';
                                    saveParams.voiceid = viEl ? viEl.value : 'Zephyr';
                                }
                                ajaxCall('save_generated', saveParams, function(saveResult) {
                                    if (saveResult && saveResult.ok) {
                                        if (saveResult.typesapplied === false) {
                                            notifyError(str('js_types_notapplied',
                                                'The generation service could not match your activity ' +
                                                'type choice, so every activity it produced has been kept.'));
                                        }
                                        if (progressText) {
                                            progressText.textContent =
                                                str('generate_success', 'Activities generated successfully!');
                                        }
                                        setTimeout(function() {
                                            var contentEl = document.getElementById('ala-content');
                                            if (contentEl) {
                                                sessionStorage.setItem('ala_content_' + CONFIG.cmid, contentEl.value);
                                            }
                                            var langEl = document.getElementById('ala-language');
                                            if (langEl) {
                                                sessionStorage.setItem('ala_language_' + CONFIG.cmid, langEl.value);
                                            }
                                            var countEl = document.getElementById('ala-activitycount');
                                            if (countEl) {
                                                sessionStorage.setItem('ala_activitycount_' + CONFIG.cmid, countEl.value);
                                            }
                                            var scenToggle = document.getElementById('ala-scenario-toggle');
                                            if (scenToggle) {
                                                sessionStorage.setItem(
                                                    'ala_scenariomode_' + CONFIG.cmid,
                                                    scenToggle.checked ? '1' : '0'
                                                );
                                                if (scenToggle.checked) {
                                                    var countryEl2 = document.getElementById('ala-scenario-country');
                                                    var industryEl2 = document.getElementById('ala-scenario-industry');
                                                    var sectorEl2 = document.getElementById('ala-scenario-sector');
                                                    if (countryEl2) {
                                                        sessionStorage.setItem(
                                                            'ala_country_' + CONFIG.cmid, countryEl2.value
                                                        );
                                                    }
                                                    if (industryEl2) {
                                                        sessionStorage.setItem(
                                                            'ala_industry_' + CONFIG.cmid, industryEl2.value
                                                        );
                                                    }
                                                    if (sectorEl2) {
                                                        sessionStorage.setItem(
                                                            'ala_sector_' + CONFIG.cmid, sectorEl2.value
                                                        );
                                                    }
                                                }
                                            }
                                            window.location.reload();
                                        }, 1000);
                                    } else {
                                        handleGenError((saveResult && saveResult.error) ||
                                            str('js_err_savegenerated', 'Could not save the generated activities.'));
                                    }
                                });
                            } else {
                                handleGenError((result && result.error) ||
                                    str('js_err_genfailed', 'Generation failed.'));
                            }
                            return;
                        }
                        if (pollResult.status === 'error') {
                            handleGenError(pollResult.error || str('js_err_genfailed', 'Generation failed.'));
                            return;
                        }
                        /* Pending / processing  -  keep polling */
                        setTimeout(function() {
                            doPoll(jobId);
                        }, 3000);
                    });
                }

                ajaxCall('generate_async', params, function(startResult) {
                    if (!startResult || !startResult.ok || !startResult.jobId) {
                        handleGenError((startResult && startResult.error) ||
                            str('js_err_genstart', 'Could not start generating activities.'));
                        return;
                    }
                    setTimeout(function() {
                        doPoll(startResult.jobId);
                    }, 3000);
                });
            });
        }

        // Regenerate button  -  show form pre-populated with last-used settings
        var regenBtn = document.getElementById('ala-regenerate-btn');
        if (regenBtn) {
            regenBtn.addEventListener('click', function() {
                // Restore last-used settings from sessionStorage
                var savedContent = sessionStorage.getItem('ala_content_' + CONFIG.cmid);
                if (savedContent) {
                    var contentEl = document.getElementById('ala-content');
                    if (contentEl) {
                        contentEl.value = savedContent;
                    }
                }
                var savedLang = sessionStorage.getItem('ala_language_' + CONFIG.cmid);
                if (savedLang) {
                    var langEl = document.getElementById('ala-language');
                    if (langEl) {
                        langEl.value = savedLang;
                        Combobox.sync(langEl);
                    }
                }
                var savedCount = sessionStorage.getItem('ala_activitycount_' + CONFIG.cmid);
                if (savedCount) {
                    var countEl = document.getElementById('ala-activitycount');
                    if (countEl) {
                        countEl.value = savedCount;
                        countEl.dispatchEvent(new Event('change'));
                    }
                }
                var savedScenario = sessionStorage.getItem('ala_scenariomode_' + CONFIG.cmid);
                if (savedScenario === '1') {
                    var scenToggle = document.getElementById('ala-scenario-toggle');
                    if (scenToggle && !scenToggle.checked) {
                        scenToggle.checked = true;
                        scenToggle.dispatchEvent(new Event('change'));
                    }
                    var savedCountry = sessionStorage.getItem('ala_country_' + CONFIG.cmid);
                    var savedIndustry = sessionStorage.getItem('ala_industry_' + CONFIG.cmid);
                    var savedSector = sessionStorage.getItem('ala_sector_' + CONFIG.cmid);
                    if (savedCountry) {
                        var countryEl = document.getElementById('ala-scenario-country');
                        if (countryEl) {
                            countryEl.value = savedCountry;
                        }
                    }
                    var sectorEl = document.getElementById('ala-scenario-sector');
                    if (savedIndustry) {
                        var industryEl = document.getElementById('ala-scenario-industry');
                        if (industryEl) {
                            industryEl.value = savedIndustry;
                            Combobox.sync(industryEl);
                            // Repopulate the sector list for the restored industry,
                            // otherwise the saved sector has no option to select.
                            populateSectorSelect(sectorEl, industryEl.value);
                        }
                    }
                    if (savedSector && sectorEl) {
                        sectorEl.value = savedSector;
                    }
                }
                syncJobLevelPills();
                clearUndoDelete();
                var formSection = document.getElementById('ala-form-section');
                var manageSection = document.getElementById('ala-manage-section');
                if (formSection) {
                    formSection.style.display = 'block';
                }
                if (manageSection) {
                    manageSection.style.display = 'none';
                }
            });
        }

        // Regenerate Audio button  -  re-runs TTS for existing activities with updated voice settings
        var regenAudioBtn = document.getElementById('ala-regen-audio-btn');
        if (regenAudioBtn) {
            regenAudioBtn.addEventListener('click', function() {
                if (!activities.length) {
                    notifyError(str('js_err_noaudioactivities', 'There are no activities to generate audio for.'));
                    return;
                }
                var activitiesForAudio = activities;
                var voicelang = CONFIG.voicelanguage || 'en-AU';
                var vid = CONFIG.voiceid || 'Zephyr';
                regenAudioBtn.disabled = true;
                regenAudioBtn.textContent = str('js_audio_generating', 'Generating audio...');
                ajaxCall('regenerateaudio', {
                    activitiesjson: JSON.stringify(activitiesForAudio),
                    voicelanguage: voicelang,
                    voiceid: vid
                }, function(result) {
                    regenAudioBtn.disabled = false;
                    regenAudioBtn.textContent = str('js_audio_regenerate', 'Regenerate Audio');
                    if (result && result.ok && result.activities) {
                        notifySuccess(str('js_audio_regenerated', 'Audio regenerated successfully.'));
                        location.reload();
                    } else {
                        notifyError(str('js_err_audiofailed', 'Audio regeneration failed.') + ' ' +
                            ((result && result.error) || str('js_err_unknown', 'Unknown error.')));
                    }
                });
            });
        }

        // Back button for preview mode
        var backBtn = document.getElementById('ala-preview-back-btn');
        if (backBtn) {
            backBtn.addEventListener('click', function() {
                closeTeacherPreview();
            });
        }

        // Back button for edit mode
        var editBackBtn = document.getElementById('ala-edit-back-btn');
        if (editBackBtn) {
            editBackBtn.addEventListener('click', function() {
                closeTeacherEdit();
            });
        }

        // Preview the whole set as a learner sees it.
        var learnerPreviewBtn = document.getElementById('ala-preview-learner-btn');
        if (learnerPreviewBtn) {
            learnerPreviewBtn.addEventListener('click', function() {
                openTeacherPreview(-1);
            });
        }

        // List the existing activities.
        if (CONFIG.hasactivities && Array.isArray(CONFIG.activitiesjson)) {
            activities = CONFIG.activitiesjson;
            refreshActivityList();
        }
    }

    // ===================================================================
    // INIT
    // ===================================================================

    /**
     * Reads the configuration PHP wrote into the page as a JSON data island.
     *
     * The payload holds the language strings, the scenario vocabulary and the
     * activity manifest, which is far too large to be inlined as a js_call_amd()
     * argument.
     *
     * @return {Object|null} The parsed configuration, or null when it is absent or invalid.
     */
    function readPageConfig() {
        var el = document.getElementById('ala-player-config');
        if (!el || !el.textContent) {
            return null;
        }
        try {
            return JSON.parse(el.textContent);
        } catch (e) {
            return null;
        }
    }

    // ========== RESPONSIBLE AI ==========

    /**
     * Wire the review panel: the teacher confirms they have checked the AI-generated set, then releases it.
     *
     * @return {void}
     */
    function initReviewPanel() {
        var ack = document.getElementById('ala-review-ack');
        var releaseBtn = document.getElementById('ala-release-btn');
        if (!ack || !releaseBtn) {
            return;
        }
        ack.addEventListener('change', function() {
            releaseBtn.disabled = !ack.checked;
        });
        reviewStartedAt = Date.now();
        releaseBtn.addEventListener('click', function() {
            if (!ack.checked || releaseBtn.disabled) {
                return;
            }
            var total = activities.length;
            var seen = reviewedCount();
            if (seen < total) {
                // Automation-bias guard (EU AI Act, Article 14(4)(b)): say how much was actually opened.
                Notification.confirm(
                    str('js_review_partial_title', 'Release without opening every activity?'),
                    str('js_review_partial_message',
                        'You have opened {$a->seen} of {$a->total} activities. Learners will see all of them.')
                        .replace('{$a->seen}', String(seen)).replace('{$a->total}', String(total)),
                    str('js_review_partial_release', 'Release anyway'),
                    str('js_review_partial_keep', 'Keep checking'),
                    function() {
                        releaseSet(ack, releaseBtn);
                    }
                );
                return;
            }
            releaseSet(ack, releaseBtn);
        });
    }

    /**
     * Record that the teacher opened an activity of the set waiting for review.
     *
     * @param {Object} activity The activity.
     * @return {void}
     */
    function markReviewed(activity) {
        var id = activity ? String(activity.id || '') : '';
        if (id && reviewSeen.indexOf(id) === -1) {
            reviewSeen.push(id);
        }
    }

    /**
     * How many activities in the current set the teacher has opened.
     *
     * @return {Number} The count.
     */
    function reviewedCount() {
        return activities.filter(function(activity) {
            return reviewSeen.indexOf(String(activity.id || '')) > -1;
        }).length;
    }

    /**
     * Send the release, with how the review went, and show the result.
     *
     * @param {HTMLInputElement} ack The acknowledgement checkbox.
     * @param {HTMLButtonElement} releaseBtn The release button.
     * @return {void}
     */
    function releaseSet(ack, releaseBtn) {
        releaseBtn.disabled = true;
        ack.disabled = true;
        var params = {
            acknowledged: 1,
            previewed: reviewedCount(),
            reviewseconds: reviewStartedAt ? Math.round((Date.now() - reviewStartedAt) / 1000) : 0
        };
        ajaxCall('releaseset', params, function(result) {
            if (result && result.ok) {
                var awaiting = document.getElementById('ala-review-awaiting');
                var released = document.getElementById('ala-review-released');
                var releasedText = document.getElementById('ala-review-released-text');
                if (releasedText) {
                    releasedText.textContent = result.reviewnotice ||
                        str('js_review_released', 'Released to learners.');
                }
                if (awaiting) {
                    awaiting.hidden = true;
                }
                if (released) {
                    released.hidden = false;
                    released.setAttribute('tabindex', '-1');
                    released.focus();
                }
                return;
            }
            releaseBtn.disabled = false;
            ack.disabled = false;
            notifyError((result && result.error) ||
                str('js_review_release_failed', 'The activities could not be released.'));
        });
    }

    /**
     * Wire the "About AI here" link in the learner AI notice.
     *
     * @return {void}
     */
    function initAiNotice() {
        var link = document.querySelector('[data-action="ala-ai-about"]');
        var panel = document.getElementById('ala-ai-about');
        if (!link || !panel) {
            return;
        }
        link.addEventListener('click', function(e) {
            e.preventDefault();
            var open = panel.hidden;
            panel.hidden = !open;
            link.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }

    return {
        /**
         * Entry point called by $PAGE->requires->js_call_amd().
         *
         * @param {Object} [config] Optional configuration; normally read from the page.
         * @return {void}
         */
        init: function(config) {
            CONFIG = config || readPageConfig() || window.ALA_CONFIG;
            if (!CONFIG) {
                return;
            }

            initAiNotice();
            if (CONFIG.cancreate) {
                window.addEventListener('message', onFrameMessage);
                bindSectionToggles();
                initTeacherForm();
                initReviewPanel();
            }
        }
    };
});
