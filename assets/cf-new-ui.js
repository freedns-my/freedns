/* freedns.my - NEW UI prototype interactions (demo data only). */
(function () {
    'use strict';

    var CFUI = window.CFUI || {};
    var labels = CFUI.labels || {};
    var zh = !!CFUI.zh;
    var $ = function (sel, root) { return (root || document).querySelector(sel); };
    var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };

    function esc(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (ch) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
        });
    }

    var toastTimer = null;
    function toast(message) {
        var el = document.getElementById('cf-toast');
        if (!el) { return; }
        el.textContent = message || labels.demoDefault || 'NEW UI prototype';
        el.classList.add('is-visible');
        window.clearTimeout(toastTimer);
        toastTimer = window.setTimeout(function () { el.classList.remove('is-visible'); }, 2800);
    }

    function fmt(template, a, b) {
        return String(template || '')
            .replace('%1$d', String(a))
            .replace('%2$d', String(b))
            .replace('%d', String(a));
    }

    function cloudSvg(proxied) {
        return '<svg class="cf-cloud-icon ' + (proxied ? 'is-proxied' : 'is-dns') + '" viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M7.6 18h9.7a3.7 3.7 0 0 0 .4-7.4A5.5 5.5 0 0 0 7.1 9.7 4.2 4.2 0 0 0 7.6 18Z"/></svg>';
    }

    /* ---------------------------------------------------------------- demo buttons */
    document.addEventListener('click', function (e) {
        var el = e.target.closest ? e.target.closest('[data-demo]') : null;
        if (!el) { return; }
        e.preventDefault();
        toast(el.getAttribute('data-demo') || labels.demoDefault);
    });

    /* ---------------------------------------------------------------- popovers, menus */
    document.addEventListener('click', function (e) {
        var btn = document.getElementById('cf-user-btn');
        var menu = document.getElementById('cf-user-menu');
        if (btn && menu) {
            if (btn.contains(e.target)) {
                e.preventDefault();
                var willOpen = menu.hidden;
                menu.hidden = !willOpen;
                btn.setAttribute('aria-expanded', String(willOpen));
                return;
            }
            if (!menu.contains(e.target)) {
                menu.hidden = true;
                btn.setAttribute('aria-expanded', 'false');
            }
        }
        $$('details.cf-zone-switch[open], details.fd-preview-switch[open]').forEach(function (d) {
            if (!d.contains(e.target)) { d.removeAttribute('open'); }
        });
    });

    /* dismissible banners / notice */
    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('[data-close-banner]') : null;
        if (!btn) { return; }
        var box = btn.closest('.cf-notice, .cf-banner');
        if (box) { box.remove(); }
    });

    /* ---------------------------------------------------------------- sidebar / drawer */
    var drawer = document.getElementById('cf-drawer');
    var scrim = document.getElementById('cf-sidebar-scrim');

    function sidebarOpen(open) {
        if (!drawer) { return; }
        document.body.classList.toggle('sidebar-open', open);
        drawer.setAttribute('aria-hidden', open ? 'false' : 'true');
        if (scrim) { scrim.hidden = !open; }
        try { window.localStorage.setItem('cfui-nav', open ? 'open' : 'closed'); } catch (err) {}
    }
    if (drawer) {
        $$('#cf-sidebar-open, #cf-rail-toggle, #cf-mobile-menu').forEach(function (el) {
            el.addEventListener('click', function () { sidebarOpen(true); });
        });
        $$('#cf-sidebar-close, #cf-sidebar-collapse').forEach(function (el) {
            el.addEventListener('click', function () { sidebarOpen(false); });
        });
        if (scrim) { scrim.addEventListener('click', function () { sidebarOpen(false); }); }
        try {
            /* On phones the menu is an overlay: always start closed so it never covers the page. */
            if (window.innerWidth > 980 && window.localStorage.getItem('cfui-nav') === 'open') { sidebarOpen(true); }
        } catch (err) {}

        $$('.cf-dnav-group-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var group = btn.closest('.cf-dnav-group');
                if (!group) { return; }
                var open = !group.classList.contains('is-open');
                group.classList.toggle('is-open', open);
                btn.setAttribute('aria-expanded', open ? 'true' : 'false');
            });
        });

        var quick = document.getElementById('cf-quick-search');
        if (quick) {
            quick.addEventListener('input', function () {
                var q = quick.value.trim().toLowerCase();
                $$('.cf-drawer-nav [data-nav-text]').forEach(function (el) {
                    el.hidden = q !== '' && el.getAttribute('data-nav-text').toLowerCase().indexOf(q) === -1;
                });
            });
            quick.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    var first = $('.cf-drawer-nav [data-nav-text]:not([hidden])');
                    if (first && first.tagName === 'A') { window.location.href = first.getAttribute('href'); }
                    else { toast(labels.demoDefault); }
                }
            });
        }
    }

    document.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
            var quick = document.getElementById('cf-quick-search');
            if (quick) {
                e.preventDefault();
                sidebarOpen(true);
                window.setTimeout(function () { quick.focus(); quick.select(); }, 30);
            } else {
                var homeSearch = document.getElementById('cf-home-search');
                if (homeSearch) { e.preventDefault(); homeSearch.focus(); }
            }
        }
        if (e.key === 'Escape') {
            var menu = document.getElementById('cf-user-menu');
            if (menu && !menu.hidden) {
                menu.hidden = true;
                var ub = document.getElementById('cf-user-btn');
                if (ub) { ub.setAttribute('aria-expanded', 'false'); }
            }
            if (document.body.classList.contains('sidebar-open')) { sidebarOpen(false); }
            $$('details.cf-zone-switch[open], details.fd-preview-switch[open]').forEach(function (d) { d.removeAttribute('open'); });
        }
    });

    /* ---------------------------------------------------------------- zone tabs */
    $$('.cf-tab[data-range]').forEach(function (tab) {
        tab.addEventListener('click', function () {
            $$('.cf-tab[data-range]').forEach(function (t) {
                t.classList.remove('is-active');
                t.setAttribute('aria-selected', 'false');
            });
            tab.classList.add('is-active');
            tab.setAttribute('aria-selected', 'true');
            var range = tab.getAttribute('data-range');
            var rangeEl = document.getElementById('cf-date-range');
            if (rangeEl && labels.ranges && labels.ranges[range]) {
                rangeEl.textContent = labels.ranges[range];
            }
        });
    });

    /* suggestions / recommendation collapse */
    function bindCollapse(toggleId, boxId) {
        var toggle = document.getElementById(toggleId);
        var box = document.getElementById(boxId);
        if (!toggle || !box) { return; }
        toggle.addEventListener('click', function () {
            var open = !box.classList.contains('cf-suggest-open');
            box.classList.toggle('cf-suggest-open', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }
    bindCollapse('cf-suggest-toggle', 'cf-suggest');
    bindCollapse('cf-recommend-toggle', 'cf-recommend');

    /* ---------------------------------------------------------------- home search */
    var homeSearch = document.getElementById('cf-home-search');
    var homeSuggest = document.getElementById('cf-home-suggest');
    if (homeSearch && homeSuggest) {
        var renderHomeSuggest = function () {
            var q = homeSearch.value.trim().toLowerCase();
            var list = (CFUI.domains || []).filter(function (d) {
                return q === '' || d.name.toLowerCase().indexOf(q) !== -1;
            }).slice(0, 7);
            if (list.length === 0) {
                homeSuggest.innerHTML = '<div style="padding:10px 12px;color:#6b7280;font-size:13px">' + esc(labels.noDomains || 'No matches') + '</div>';
            } else {
                homeSuggest.innerHTML = list.map(function (d) {
                    return '<a href="?view=zone&domain=' + encodeURIComponent(d.name) + '">' +
                        '<span>' + esc(d.name) + '</span><small>' + esc(zh ? '域名概览' : 'Domain overview') + '</small></a>';
                }).join('');
            }
            homeSuggest.hidden = false;
        };
        homeSearch.addEventListener('focus', renderHomeSuggest);
        homeSearch.addEventListener('input', renderHomeSuggest);
        homeSearch.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                var first = homeSuggest.querySelector('a');
                if (first) { window.location.href = first.getAttribute('href'); }
                else { toast(labels.noDomains || labels.demoDefault); }
            }
        });
        document.addEventListener('click', function (e) {
            if (!homeSuggest.contains(e.target) && e.target !== homeSearch) { homeSuggest.hidden = true; }
        });
    }

    /* ---------------------------------------------------------------- domains search */
    var domainSearch = document.getElementById('cf-domain-search');
    if (domainSearch) {
        var domainRows = $$('#cf-domains-body tr[data-domain]');
        var domainEmpty = document.getElementById('cf-domains-empty');
        var domainFoot = document.getElementById('cf-domains-foot');
        var filterDomains = function () {
            var q = domainSearch.value.trim().toLowerCase();
            var shown = 0;
            domainRows.forEach(function (row) {
                var hit = q === '' || row.getAttribute('data-domain').toLowerCase().indexOf(q) !== -1;
                row.hidden = !hit;
                if (hit) { shown++; }
            });
            if (domainFoot) {
                domainFoot.textContent = shown > 0 ? fmt(labels.showing || 'Showing 1 - %1$d of %2$d', shown, domainRows.length) : fmt(labels.showing || 'Showing 1 - %1$d of %2$d', 0, domainRows.length);
            }
            if (domainEmpty) { domainEmpty.hidden = shown !== 0; }
        };
        domainSearch.addEventListener('input', filterDomains);
    }

    /* ---------------------------------------------------------------- DNS records */
    var dnsBody = document.getElementById('cf-dns-body');
    if (dnsBody) {
        var modal = document.getElementById('cf-record-modal');
        var modalTitle = document.getElementById('cf-modal-title');
        var modalDesc = document.getElementById('cf-modal-desc');
        var typeEl = document.getElementById('cf-rec-type');
        var nameEl = document.getElementById('cf-rec-name');
        var valueEl = document.getElementById('cf-rec-value');
        var valueLabel = document.getElementById('cf-rec-value-label');
        var proxyBtn = document.getElementById('cf-rec-proxy');
        var proxyText = document.getElementById('cf-proxy-text');
        var proxyCloud = document.getElementById('cf-proxy-cloud');
        var ttlEl = document.getElementById('cf-rec-ttl');
        var tagsEl = document.getElementById('cf-rec-tags');
        var commentEl = document.getElementById('cf-rec-comment');
        var saveBtn = document.getElementById('cf-rec-save');
        var attrsToggle = document.getElementById('cf-attrs-toggle');
        var attrsBox = document.getElementById('cf-attrs');
        var dnsSearch = document.getElementById('cf-dns-search');
        var dnsCount = document.getElementById('cf-dns-count');
        var dnsFoot = document.getElementById('cf-dns-foot');
        var dnsEmpty = document.getElementById('cf-dns-empty');
        var editingRow = null;
        var proxyOn = true;
        var domain = CFUI.domain || '';

        var proxyableTypes = { A: true, AAAA: true, CNAME: true };
        var ttlMap = {
            auto: labels.ttlAuto || 'Auto',
            '1m': labels.ttl1m || '1 min',
            '5m': labels.ttl5m || '5 min',
            '1h': labels.ttl1h || '1 hour',
            '1d': labels.ttl1d || '1 day'
        };

        function rows() {
            return $$('#cf-dns-body tr[data-record]');
        }
        function updateCounts() {
            var all = rows();
            var visible = all.filter(function (r) { return !r.hidden; });
            if (dnsCount) { dnsCount.textContent = fmt(labels.recordsCount || 'You are using %d of 200 available DNS records on this domain.', all.length); }
            if (dnsFoot) { dnsFoot.textContent = fmt(labels.showing || 'Showing 1 - %1$d of %2$d', visible.length, all.length); }
            if (dnsEmpty) { dnsEmpty.hidden = visible.length !== 0; }
        }
        function applyDnsFilter() {
            var q = dnsSearch ? dnsSearch.value.trim().toLowerCase() : '';
            rows().forEach(function (row) {
                var hay = [row.getAttribute('data-sub'), row.getAttribute('data-type'), row.getAttribute('data-content'), row.querySelector('.cf-td-name') ? row.querySelector('.cf-td-name').textContent : '']
                    .join(' ').toLowerCase();
                row.hidden = q !== '' && hay.indexOf(q) === -1;
            });
            updateCounts();
        }
        if (dnsSearch) { dnsSearch.addEventListener('input', applyDnsFilter); }

        function bumpId() {
            return 'r' + Date.now() + Math.floor(Math.random() * 1000);
        }
        function rowHtml(d) {
            var full = d.sub ? d.sub + '.' + domain : domain;
            var isProxied = !!d.proxied;
            var ttl = ttlMap[d.ttl] || ttlMap.auto;
            return '<tr data-record="1" data-sub="' + esc(d.sub) + '" data-type="' + esc(d.type) + '" data-content="' + esc(d.content) + '" data-proxied="' + (isProxied ? '1' : '0') + '" data-ttl="' + esc(d.ttl) + '" data-tags="' + esc(d.tags || '—') + '" data-comment="' + esc(d.comment || '—') + '">' +
                '<td class="cf-td-check"><span class="cf-check" aria-hidden="true"></span></td>' +
                '<td class="cf-td-info"></td>' +
                '<td class="cf-td-name">' + esc(full) + '</td>' +
                '<td class="cf-td-type">' + esc(d.type) + '</td>' +
                '<td class="cf-td-content"><span class="cf-content-text" title="' + esc(d.content) + '">' + esc(d.content) + '</span></td>' +
                '<td class="cf-td-proxy"><span class="cf-proxy-cell ' + (isProxied ? 'is-on' : 'is-off') + '">' + cloudSvg(isProxied) + '<span>' + esc(isProxied ? labels.proxied : labels.dnsOnly) + '</span></span></td>' +
                '<td class="cf-td-ttl">' + esc(ttl) + '</td>' +
                '<td class="cf-td-tags">' + esc(d.tags || '—') + '</td>' +
                '<td class="cf-td-comment">' + esc(d.comment || '—') + '</td>' +
                '<td class="cf-td-details">—</td>' +
                '<td class="cf-td-edit"><button type="button" class="cf-edit-record">' + esc(zh ? '编辑' : 'Edit') + '</button></td>' +
                '</tr>';
        }

        function updateTypeUI() {
            var meta = (labels.typeMeta || {})[typeEl.value] || { label: 'Value', placeholder: '', desc: '' };
            valueLabel.textContent = meta.label;
            valueEl.placeholder = meta.placeholder || '';
            var canProxy = !!proxyableTypes[typeEl.value];
            proxyBtn.disabled = !canProxy;
            if (!canProxy) { proxyOn = false; }
            else if (!proxyBtn.classList.contains('is-on') && !proxyBtn.dataset.wasOff) { proxyOn = true; }
            updateProxyUI();
        }
        function updateProxyUI() {
            var canProxy = !!proxyableTypes[typeEl.value];
            if (!canProxy) { proxyOn = false; }
            proxyBtn.classList.toggle('is-on', proxyOn);
            proxyBtn.setAttribute('aria-pressed', proxyOn ? 'true' : 'false');
            proxyText.textContent = proxyOn ? (labels.proxied || 'Proxied') : (labels.dnsOnly || 'DNS only');
            proxyCloud.innerHTML = cloudSvg(proxyOn);
            var meta = (labels.typeMeta || {})[typeEl.value] || { label: 'Value', desc: '' };
            var desc = meta.desc || '';
            if (!proxyOn && canProxy) {
                desc = zh ? ('[名称] 指向 [' + meta.label + ']。') : ('[Name] points to [' + meta.label + '].');
            }
            modalDesc.textContent = desc;
        }
        function toggleSave() {
            saveBtn.disabled = nameEl.value.trim() === '' || valueEl.value.trim() === '';
        }
        function openRecordModal(row) {
            editingRow = row || null;
            if (row) {
                modalTitle.textContent = labels.editRecordTitle || 'Edit record';
                var sub = row.getAttribute('data-sub') || '';
                typeEl.value = row.getAttribute('data-type') || 'A';
                nameEl.value = sub;
                valueEl.value = row.getAttribute('data-content') || '';
                proxyOn = row.getAttribute('data-proxied') === '1';
                ttlEl.value = row.getAttribute('data-ttl') || 'auto';
                tagsEl.value = row.getAttribute('data-tags') === '—' ? '' : (row.getAttribute('data-tags') || '');
                commentEl.value = row.getAttribute('data-comment') === '—' ? '' : (row.getAttribute('data-comment') || '');
            } else {
                modalTitle.textContent = labels.addRecordTitle || 'Add record';
                typeEl.value = 'A';
                nameEl.value = '';
                valueEl.value = '';
                proxyOn = true;
                ttlEl.value = 'auto';
                tagsEl.value = '';
                commentEl.value = '';
            }
            attrsToggle.setAttribute('aria-expanded', 'false');
            attrsBox.hidden = true;
            updateTypeUI();
            if (proxyableTypes[typeEl.value]) { proxyOn = row ? row.getAttribute('data-proxied') === '1' : true; }
            updateProxyUI();
            toggleSave();
            modal.hidden = false;
            document.body.classList.add('modal-open');
        }
        function closeRecordModal() {
            if (!modal) { return; }
            modal.hidden = true;
            document.body.classList.remove('modal-open');
            editingRow = null;
        }
        function saveRecord() {
            if (saveBtn.disabled) { return; }
            var rawName = nameEl.value.trim();
            var sub = rawName;
            if (sub === '@' || sub.toLowerCase() === domain.toLowerCase()) { sub = ''; }
            else if (sub.toLowerCase().slice(-(domain.length + 1)) === '.' + domain.toLowerCase()) { sub = sub.slice(0, -(domain.length + 1)); }
            var data = {
                sub: sub,
                type: typeEl.value,
                content: valueEl.value.trim(),
                proxied: proxyOn,
                ttl: ttlEl.value,
                tags: tagsEl.value.trim() || '—',
                comment: commentEl.value.trim() || '—'
            };
            if (editingRow) {
                editingRow.outerHTML = rowHtml(data);
                toast(labels.recordSaved || 'Saved');
            } else {
                var emptyRow = document.getElementById('cf-dns-empty');
                if (emptyRow && emptyRow.parentNode === dnsBody) {
                    emptyRow.insertAdjacentHTML('beforebegin', rowHtml(data));
                } else {
                    dnsBody.insertAdjacentHTML('beforeend', rowHtml(data));
                }
                toast(labels.recordAdded || 'Added');
            }
            closeRecordModal();
            applyDnsFilter();
        }

        var addBtn = document.getElementById('cf-add-record');
        if (addBtn) { addBtn.addEventListener('click', function () { openRecordModal(null); }); }
        dnsBody.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('.cf-edit-record') : null;
            if (!btn) { return; }
            var row = btn.closest('tr[data-record]');
            if (row) { openRecordModal(row); }
        });
        var closeBtn = document.getElementById('cf-modal-close');
        var cancelBtn = document.getElementById('cf-rec-cancel');
        if (closeBtn) { closeBtn.addEventListener('click', closeRecordModal); }
        if (cancelBtn) { cancelBtn.addEventListener('click', closeRecordModal); }
        if (modal) {
            modal.addEventListener('mousedown', function (e) {
                if (e.target === modal) { closeRecordModal(); }
            });
        }
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && modal && !modal.hidden) { closeRecordModal(); }
        });
        typeEl.addEventListener('change', function () {
            if (proxyableTypes[typeEl.value]) { proxyOn = true; }
            updateTypeUI();
        });
        proxyBtn.addEventListener('click', function () {
            if (proxyBtn.disabled) { return; }
            proxyOn = !proxyOn;
            updateProxyUI();
        });
        nameEl.addEventListener('input', toggleSave);
        valueEl.addEventListener('input', toggleSave);
        attrsToggle.addEventListener('click', function () {
            var open = attrsBox.hidden;
            attrsBox.hidden = !open;
            attrsToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        saveBtn.addEventListener('click', saveRecord);
        [nameEl, valueEl].forEach(function (el) {
            el.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' && !saveBtn.disabled) { e.preventDefault(); saveRecord(); }
            });
        });

        updateCounts();
    }
})();
