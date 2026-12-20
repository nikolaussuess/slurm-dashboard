/**
 * user-autocomplete.js — Username suggestions for the add-user form
 *
 * Progressively enhances every <input data-suggest-url="..."> with a dropdown
 * of matching LDAP users, fetched as JSON from the given URL (parameter q).
 * The input stays a free text field: a name that is not suggested (e.g. a
 * local user who is not in LDAP) can still be typed and submitted.
 */
(function () {
    'use strict';

    const MIN_QUERY_LENGTH = 2;
    const DEBOUNCE_MS = 250;

    /**
     * Adds the suggestion dropdown to one input.
     * @param {HTMLInputElement} input
     */
    function buildWidget(input) {
        const wrapper = document.createElement('div');
        wrapper.className = 'ms-widget';
        input.parentNode.insertBefore(wrapper, input);
        wrapper.appendChild(input);

        // Reuses the dropdown styles of multiselect.js
        const dropdown = document.createElement('div');
        dropdown.className = 'ms-dropdown';
        const list = document.createElement('ul');
        list.className = 'ms-options';
        list.id = input.id + '-suggestions';
        list.setAttribute('role', 'listbox');
        dropdown.appendChild(list);
        wrapper.appendChild(dropdown);

        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-controls', list.id);
        input.setAttribute('aria-expanded', 'false');

        let options = [];
        let activeIndex = -1;
        let debounceTimer = null;
        let pendingRequest = null;

        function close() {
            dropdown.classList.remove('ms-open');
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            options = [];
            activeIndex = -1;
        }

        function setActive(index) {
            options.forEach(function (li, i) {
                li.classList.toggle('ac-active', i === index);
                li.setAttribute('aria-selected', i === index ? 'true' : 'false');
            });
            activeIndex = index;
            if (index >= 0) {
                input.setAttribute('aria-activedescendant', options[index].id);
                options[index].scrollIntoView({ block: 'nearest' });
            } else {
                input.removeAttribute('aria-activedescendant');
            }
        }

        function choose(uid) {
            input.value = uid;
            close();
            // Lets the browser re-validate the pattern attribute
            input.dispatchEvent(new Event('change', { bubbles: true }));
        }

        /**
         * @param {Array<{uid: string, name: string}>} users
         */
        function render(users) {
            list.replaceChildren();
            options = [];
            activeIndex = -1;

            if (users.length === 0) {
                // Not an error: users that are not in LDAP may still be added
                const li = document.createElement('li');
                li.className = 'ms-option ms-no-results';
                li.textContent = 'No LDAP user found. The name can still be added.';
                list.appendChild(li);
            }

            users.forEach(function (user, i) {
                const li = document.createElement('li');
                li.className = 'ms-option';
                li.id = list.id + '-' + i;
                li.setAttribute('role', 'option');
                li.setAttribute('aria-selected', 'false');

                const uid = document.createElement('strong');
                uid.textContent = user.uid;
                li.appendChild(uid);
                if (user.name) {
                    const name = document.createElement('span');
                    name.className = 'text-body-secondary ms-2';
                    name.textContent = user.name;
                    li.appendChild(name);
                }

                // mousedown instead of click: fires before the input loses focus
                li.addEventListener('mousedown', function (e) {
                    e.preventDefault();
                    choose(user.uid);
                });
                list.appendChild(li);
                options.push(li);
            });

            dropdown.classList.add('ms-open');
            input.setAttribute('aria-expanded', 'true');
        }

        function fetchSuggestions(query) {
            if (pendingRequest)
                pendingRequest.abort();
            pendingRequest = new AbortController();

            const url = input.dataset.suggestUrl + '&q=' + encodeURIComponent(query);
            fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, signal: pendingRequest.signal })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    // Ignore late answers for an outdated input or an unfocused field
                    if (input.value.trim() !== query || document.activeElement !== input)
                        return;
                    render(Array.isArray(data.users) ? data.users : []);
                })
                .catch(function (err) {
                    // Suggestions are optional: on errors, the field simply works without them
                    if (err.name !== 'AbortError')
                        close();
                });
        }

        input.addEventListener('input', function () {
            clearTimeout(debounceTimer);
            const query = input.value.trim();
            if (query.length < MIN_QUERY_LENGTH) {
                if (pendingRequest)
                    pendingRequest.abort();
                close();
                return;
            }
            debounceTimer = setTimeout(function () { fetchSuggestions(query); }, DEBOUNCE_MS);
        });

        input.addEventListener('keydown', function (e) {
            if (!dropdown.classList.contains('ms-open') || options.length === 0) {
                if (e.key === 'Escape')
                    close();
                return;
            }
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                setActive((activeIndex + 1) % options.length);
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                setActive(activeIndex <= 0 ? options.length - 1 : activeIndex - 1);
            } else if (e.key === 'Enter' && activeIndex >= 0) {
                // Only takes over Enter if a suggestion is highlighted; otherwise the form is submitted
                e.preventDefault();
                choose(options[activeIndex].querySelector('strong').textContent);
            } else if (e.key === 'Escape') {
                close();
            }
        });

        input.addEventListener('blur', close);
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('input[data-suggest-url]').forEach(buildWidget);
    });
}());
