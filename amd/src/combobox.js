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
 * Single-value Moodle Design System Combobox, built over a native select.
 *
 * Reproduces the markup, classes, ARIA and keyboard behaviour of the MDS 5.6.0 React Combobox
 * (single value) for a Mustache page. The native select stays in the page, hidden, and keeps the
 * value: code that reads select.value, or listens for its change event, works unchanged. Code that
 * sets select.value directly calls sync() afterwards so the field shows the new value.
 *
 * @module     mod_aiactivities/combobox
 * @copyright  2026 LMS-Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {
    'use strict';

    var FOLDED = {'ø': 'o', 'ł': 'l', 'đ': 'd', 'ð': 'd', 'ħ': 'h', 'ı': 'i', 'ß': 'ss', 'æ': 'ae', 'œ': 'oe', 'þ': 'th'};

    /**
     * Case- and accent-insensitive form of a string, as the MDS Combobox filter uses.
     *
     * @param {String} text The text to fold.
     * @return {String} The folded text.
     */
    function fold(text) {
        return String(text || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]+/g, '')
            .normalize('NFC').replace(/[øłđðħıßæœþ]/g, function(letter) {
                return FOLDED[letter];
            });
    }

    /**
     * Escape text for use inside HTML.
     *
     * @param {String} text Raw text.
     * @return {String} Escaped text.
     */
    function esc(text) {
        var div = document.createElement('div');
        div.textContent = text === undefined || text === null ? '' : String(text);
        return div.innerHTML.replace(/"/g, '&quot;');
    }

    /**
     * Fill a string's single {$a} placeholder.
     *
     * @param {String} template The string.
     * @param {String|Number} value The value.
     * @return {String} The resolved string.
     */
    function fill(template, value) {
        return String(template || '').replace('{$a}', String(value));
    }

    /**
     * Turn one MDS Combobox wrapper into a working combobox.
     *
     * @param {HTMLElement} wrapper The .mds-combobox element. It holds the field and the native select
     *     named by its data-ala-combobox attribute.
     * @param {Object} strings clear, showoptions, remove ({$a}), noresults ({$a}) and results ({$a}).
     * @return {Object|null} {sync: Function} or null if the markup is incomplete.
     */
    function enhance(wrapper, strings) {
        var select = document.getElementById(wrapper.getAttribute('data-ala-combobox'));
        var input = wrapper.querySelector('input[role="combobox"]');
        var field = wrapper.querySelector('.mds-combobox__field');
        var fieldWrapper = wrapper.querySelector('.mds-input-field-wrapper');
        var actions = wrapper.querySelector('.mds-input-actions');
        var live = wrapper.querySelector('.mds-combobox__live');
        if (!select || !input || !field || !fieldWrapper || !actions) {
            return null;
        }
        if (select.alaCombobox) {
            return select.alaCombobox;
        }
        var optional = wrapper.getAttribute('data-ala-combobox-optional') === '1';
        var id = input.id;
        var labelEl = wrapper.querySelector('label[for="' + id + '"]');
        var labelText = labelEl ? labelEl.textContent.trim() : '';
        var popup = null;
        var listbox = null;
        var open = false;
        var active = -1;
        var keyboard = false;
        var shown = [];
        var lastValue = select.value;

        /**
         * The options a person can choose (the empty placeholder option is left out).
         *
         * @return {Array} [{value, label, disabled}].
         */
        function options() {
            return Array.prototype.filter.call(select.options, function(o) {
                return o.value !== '';
            }).map(function(o) {
                return {value: o.value, label: o.textContent.trim(), disabled: o.disabled};
            });
        }

        /**
         * The option currently chosen in the select, if any.
         *
         * @return {Object|null} The option.
         */
        function chosen() {
            var value = select.value;
            if (value === '') {
                return null;
            }
            var match = options().filter(function(o) {
                return o.value === value;
            });
            return match.length ? match[0] : null;
        }

        /**
         * Options matching the typed text, best matches first (label start, then anywhere).
         *
         * @return {Array} Matching options.
         */
        function filtered() {
            var query = fold(input.value.trim());
            var all = options();
            if (!query) {
                return all;
            }
            var starts = [];
            var contains = [];
            all.forEach(function(o) {
                var at = fold(o.label).indexOf(query);
                if (at === 0) {
                    starts.push(o);
                } else if (at > 0) {
                    contains.push(o);
                }
            });
            return starts.concat(contains);
        }

        /**
         * Draw the chosen value as a removable Tag, and the matching action button.
         *
         * @return {void}
         */
        function renderField() {
            var current = chosen();
            var oldTag = field.querySelector('.mds-tag');
            if (oldTag) {
                oldTag.remove();
            }
            var oldStart = fieldWrapper.querySelector('.mds-input-start-icon');
            if (oldStart) {
                oldStart.remove();
            }
            if (current) {
                var tag = document.createElement('span');
                tag.className = 'mds-tag mds-tag--removable';
                tag.innerHTML = '<span class="mds-tag__body"><span class="mds-tag__content"><span class="mds-tag__name">' +
                    esc(current.label) + '</span></span></span><button class="mds-close-button btn-close mds-close-button--sm ' +
                    'mds-tag__remove" aria-label="' + esc(fill(strings.remove, current.label)) + '" type="button"></button>';
                field.insertBefore(tag, input);
                tag.querySelector('button').addEventListener('click', function(e) {
                    e.preventDefault();
                    choose(null);
                    input.focus();
                });
                input.classList.remove('mds-input-field--with-start-icon');
                actions.innerHTML = '<button class="mds-close-button btn-close mds-close-button--sm mds-input-search-clear" ' +
                    'aria-label="' + esc(strings.clear) + '" type="button"></button>';
                actions.firstChild.addEventListener('click', function(e) {
                    e.preventDefault();
                    input.value = '';
                    choose(null);
                    input.focus();
                });
            } else {
                var start = document.createElement('span');
                start.className = 'mds-input-start-icon';
                start.setAttribute('aria-hidden', 'true');
                start.innerHTML = '<i class="fa-solid fa-magnifying-glass mds-input-search-icon" aria-hidden="true"></i>';
                fieldWrapper.insertBefore(start, field);
                input.classList.add('mds-input-field--with-start-icon');
                actions.innerHTML = '<button type="button" class="mds-combobox__action mds-combobox__chevron" aria-label="' +
                    esc(strings.showoptions) + '" aria-expanded="' + (open ? 'true' : 'false') + '">' +
                    '<i class="fa-solid fa-chevron-' + (open ? 'up' : 'down') + '" aria-hidden="true"></i></button>';
                actions.firstChild.addEventListener('mousedown', function(e) {
                    e.preventDefault();
                });
                actions.firstChild.addEventListener('click', function(e) {
                    e.preventDefault();
                    if (open) {
                        close();
                    } else {
                        show();
                    }
                    input.focus();
                });
            }
        }

        /**
         * Draw the listbox for the current text.
         *
         * @return {void}
         */
        function renderList() {
            shown = filtered();
            if (active >= shown.length) {
                active = shown.length - 1;
            }
            var html = '';
            if (!shown.length) {
                html = '<div class="mds-combobox__status">' + esc(fill(strings.noresults, input.value.trim())) + '</div>';
                popup.innerHTML = html;
                listbox = null;
                input.removeAttribute('aria-activedescendant');
                input.removeAttribute('aria-controls');
            } else {
                html = '<div tabindex="-1" aria-orientation="vertical" id="' + id + '-listbox" role="listbox" aria-label="' +
                    esc(labelText) + '" class="mds-combobox__listbox' + (keyboard ? ' mds-combobox__listbox--keyboard' : '') + '">';
                shown.forEach(function(o, i) {
                    html += '<div id="' + id + '-option-' + i + '" role="option" aria-selected="' + (i === active) + '"' +
                        ' aria-posinset="' + (i + 1) + '" aria-setsize="' + shown.length + '" data-value="' + esc(o.value) + '"' +
                        (o.disabled ? ' aria-disabled="true"' : '') + ' class="mds-combobox__option' +
                        (i === active ? ' mds-combobox__option--active' : '') +
                        (o.disabled ? ' mds-combobox__option--disabled' : '') + '"><span class="mds-tag__body">' +
                        '<span class="mds-tag__content"><span class="mds-tag__name">' + esc(o.label) +
                        '</span></span></span></div>';
                });
                html += '</div>';
                popup.innerHTML = html;
                listbox = popup.firstChild;
                input.setAttribute('aria-controls', id + '-listbox');
                if (active > -1) {
                    input.setAttribute('aria-activedescendant', id + '-option-' + active);
                    var row = document.getElementById(id + '-option-' + active);
                    if (row && row.scrollIntoView) {
                        row.scrollIntoView({block: 'nearest'});
                    }
                } else {
                    input.removeAttribute('aria-activedescendant');
                }
            }
            if (live) {
                live.textContent = fill(strings.results, shown.length);
            }
        }

        /**
         * Open the listbox under the field.
         *
         * @return {void}
         */
        function show() {
            if (open) {
                renderList();
                return;
            }
            open = true;
            popup = document.createElement('div');
            popup.id = id + '-popup';
            popup.className = 'mds-combobox__popup ala-combobox-popup';
            popup.addEventListener('mousedown', function(e) {
                e.preventDefault();
            });
            popup.addEventListener('mousemove', function(e) {
                var row = e.target.closest('[role="option"]');
                if (row && keyboard) {
                    keyboard = false;
                    if (listbox) {
                        listbox.classList.remove('mds-combobox__listbox--keyboard');
                    }
                }
            });
            popup.addEventListener('click', function(e) {
                // Keep Boost's document-level listbox click handler out of it (see onKey).
                e.stopPropagation();
                var row = e.target.closest('[role="option"]');
                if (row && row.getAttribute('aria-disabled') !== 'true') {
                    choose(row.getAttribute('data-value'));
                }
            });
            fieldWrapper.appendChild(popup);
            input.setAttribute('aria-expanded', 'true');
            var current = chosen();
            active = -1;
            shown = filtered();
            if (current) {
                shown.forEach(function(o, i) {
                    if (o.value === current.value) {
                        active = i;
                    }
                });
            }
            renderList();
            renderField();
        }

        /**
         * Close the listbox.
         *
         * @return {void}
         */
        function close() {
            if (!open) {
                return;
            }
            open = false;
            keyboard = false;
            if (popup) {
                popup.remove();
            }
            popup = null;
            listbox = null;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            input.removeAttribute('aria-controls');
            if (live) {
                live.textContent = '';
            }
            renderField();
        }

        /**
         * Choose a value (or none), tell listeners, and close.
         *
         * @param {String|null} value The option value, or null to clear.
         * @return {void}
         */
        function choose(value) {
            var next = value === null ? '' : value;
            input.value = '';
            if (next !== '' || optional) {
                lastValue = next;
            }
            if (select.value !== next) {
                select.value = next;
                select.dispatchEvent(new Event('change', {bubbles: true}));
            }
            close();
            renderField();
        }

        /**
         * Move the highlight with the keyboard.
         *
         * @param {Number} step +1 or -1.
         * @return {void}
         */
        function move(step) {
            keyboard = true;
            if (!open) {
                show();
            }
            if (!shown.length) {
                return;
            }
            var next = active;
            for (var i = 0; i < shown.length; i++) {
                next = next + step;
                if (next < 0) {
                    next = shown.length - 1;
                } else if (next >= shown.length) {
                    next = 0;
                }
                if (!shown[next].disabled) {
                    break;
                }
            }
            active = next;
            renderList();
        }

        input.addEventListener('input', function() {
            active = input.value.trim() ? 0 : -1;
            show();
            renderList();
        });
        input.addEventListener('click', function() {
            if (!open) {
                show();
            }
        });
        /**
         * Keyboard handling. Registered on window in the capture phase and stopped there, because
         * Boost (theme/boost/amd/src/aria.js) handles every [role="combobox"][aria-controls] on the
         * document in the capture phase and expects Bootstrap dropdown markup, which this is not.
         *
         * @param {KeyboardEvent} e The key event.
         */
        function onKey(e) {
            switch (e.key) {
                case 'ArrowDown':
                    e.preventDefault();
                    move(1);
                    break;
                case 'ArrowUp':
                    e.preventDefault();
                    move(-1);
                    break;
                case 'Home':
                case 'End':
                    if (open && shown.length) {
                        e.preventDefault();
                        keyboard = true;
                        active = e.key === 'Home' ? 0 : shown.length - 1;
                        renderList();
                    }
                    break;
                case 'Enter':
                    if (open) {
                        e.preventDefault();
                        if (active > -1 && shown[active] && !shown[active].disabled) {
                            choose(shown[active].value);
                        }
                    }
                    break;
                case 'Escape':
                    if (open) {
                        e.preventDefault();
                        e.stopPropagation();
                        input.value = '';
                        close();
                    }
                    break;
                case 'Backspace':
                    if (input.value === '' && chosen()) {
                        e.preventDefault();
                        choose(null);
                    }
                    break;
                case 'Tab':
                    close();
                    break;
            }
        }
        window.addEventListener('keydown', function(e) {
            if (e.target === input) {
                e.stopPropagation();
                onKey(e);
            }
        }, true);
        wrapper.addEventListener('focusout', function(e) {
            if (e.relatedTarget && wrapper.contains(e.relatedTarget)) {
                return;
            }
            input.value = '';
            close();
            // A required value cannot be left empty: put the last one back.
            if (!optional && select.value === '' && lastValue !== '') {
                select.value = lastValue;
                select.dispatchEvent(new Event('change', {bubbles: true}));
                renderField();
            }
        });
        field.addEventListener('mousedown', function(e) {
            if (e.target === field) {
                e.preventDefault();
                input.focus();
            }
        });
        select.addEventListener('change', function() {
            if (!open) {
                renderField();
            }
        });

        var api = {
            /**
             * Redraw after code set select.value directly.
             */
            sync: function() {
                if (select.value !== '' || optional) {
                    lastValue = select.value;
                }
                if (open) {
                    renderList();
                }
                renderField();
            }
        };
        select.alaCombobox = api;
        renderField();
        wrapper.classList.add('ala-combobox-ready');
        return api;
    }

    return {
        enhance: enhance,

        /**
         * Sync the combobox drawn over a select, if there is one.
         *
         * @param {HTMLElement|null} select The native select.
         */
        sync: function(select) {
            if (select && select.alaCombobox) {
                select.alaCombobox.sync();
            }
        }
    };
});
