/* Optional conveniences. PHP renders all permitted navigation and every form without this file. */
(function () {
    'use strict';
    var account = document.querySelector('.adw-account');
    var field = document.querySelector('#adw-find');
    var search = document.querySelector('.adw-search-nav');
    var empty = document.querySelector('.adw-nav-empty');
    var groups = document.querySelectorAll('.adw-nav-group');

    if (field && search && empty && groups.length) {
        search.hidden = false;
        field.addEventListener('input', function () {
            var query = field.value.trim().toLowerCase();
            var matched = false;
            Array.prototype.forEach.call(groups, function (group) {
                var heading = group.querySelector('summary').textContent.toLowerCase();
                var any = false;
                Array.prototype.forEach.call(group.querySelectorAll('li'), function (item) {
                    var visible = !query || (heading + ' ' + item.textContent.toLowerCase()).indexOf(query) !== -1;
                    item.hidden = !visible;
                    any = any || visible;
                });
                group.hidden = !any;
                if (query && any) group.open = true;
                matched = matched || any;
            });
            empty.hidden = matched;
        });
    }
    if (!account) return;
    var summary = account.querySelector('summary');
    account.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape' || !account.open) return;
        event.preventDefault();
        account.open = false;
        summary.focus();
    });
    function dismiss(event) {
        if (account.open && !account.contains(event.target)) account.open = false;
    }
    document.addEventListener('click', dismiss);
    document.addEventListener('focusin', dismiss);
})();
