/* Optional conveniences. PHP renders all permitted navigation and every form without this file. */
(function () {
    'use strict';
    var directory = document.querySelector('.adw-directory');
    var account = document.querySelector('.adw-account');
    if (!directory || !account) return;

    directory.setAttribute('data-enhanced', '');
    var field = directory.querySelector('#adw-find');
    var search = directory.querySelector('.adw-search-nav');
    var empty = directory.querySelector('.adw-nav-empty');
    var groups = directory.querySelectorAll('.adw-nav-group');

    function filter() {
        var query = field.value.trim().toLowerCase();
        var matched = false;
        Array.prototype.forEach.call(groups, function (group) {
            var heading = group.querySelector('p').textContent.toLowerCase();
            var any = false;
            Array.prototype.forEach.call(group.querySelectorAll('li'), function (item) {
                var visible = !query || (heading + ' ' + item.textContent.toLowerCase()).indexOf(query) !== -1;
                item.hidden = !visible;
                any = any || visible;
            });
            group.hidden = !any;
            matched = matched || any;
        });
        empty.hidden = matched;
    }

    if (field && search && empty) {
        search.hidden = false;
        field.addEventListener('input', filter);
        directory.addEventListener('toggle', function () {
            if (!directory.open && field.value) {
                field.value = '';
                filter();
            }
        });
    }
    [directory, account].forEach(function (panel) {
        var summary = panel.querySelector('summary');
        panel.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape' || !panel.open) return;
            event.preventDefault();
            panel.open = false;
            summary.focus();
        });
        function dismiss(event) {
            if (panel.open && !panel.contains(event.target)) panel.open = false;
        }
        document.addEventListener('click', dismiss);
        document.addEventListener('focusin', dismiss);
    });
})();
