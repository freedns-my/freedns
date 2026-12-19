/* freedns.my - the home-page availability check.
 *
 * The hero form posts to the JSON endpoint instead of navigating; the answer is rendered in a small
 * panel below the box:
 *   - free      -> green panel, "available · free to register", button to the register page
 *   - taken     -> red panel, who held it: FreeDns (with a compact WHOIS) or DNSHE (dnshe.com),
 *                  plus a link to the full WHOIS page / the DNSHE site
 *   - unknown   -> amber panel, the registry could not confirm and the publish result is final
 *
 * Progressive enhancement: without JavaScript the form still submits to account/new-domain.php and
 * the visitor lands on the normal page.
 */
(function () {
  'use strict';

  var box    = document.getElementById('vcs-check');
  var dataEl = document.getElementById('vcs-check-data');
  var hero   = document.querySelector('.hero');
  var form   = hero ? hero.querySelector('form.searchbar') : null;
  if (!box || !dataEl || !form) {
    return;
  }

  var cfg = {};
  try {
    cfg = JSON.parse(dataEl.textContent || '{}');
  } catch (e) {
    return;
  }

  var i18n    = cfg.i18n || {};
  var input   = form.querySelector('input[name="label"]');
  var zoneSel = form.querySelector('select[name="zone"]');

  /* Keep the example in the lede in step with the dropdown.  Browsers restore a form's previous
   * selection on reload/back; without this the heading could say "yourname.kz.ci" while the select
   * shows another suffix. */
  var exampleEl = hero.querySelector('.lede .mono');
  var noteEl = document.getElementById('vcs-zone-note');
  function syncExample() {
    if (zoneSel && noteEl) {
      var opt = zoneSel.options[zoneSel.selectedIndex];
      var note = opt ? (opt.getAttribute('data-note') || '') : '';
      noteEl.textContent = note;
      noteEl.hidden = note === '';
    }
    if (!exampleEl || !zoneSel) {
      return;
    }
    var prefix = exampleEl.getAttribute('data-example-prefix') || 'yourname.';
    var zone = String(zoneSel.value || '');
    if (zone !== '') {
      exampleEl.textContent = prefix + zone;
    }
  }
  if (zoneSel) {
    zoneSel.addEventListener('change', syncExample);
    window.addEventListener('pageshow', syncExample);
    syncExample();
  }

  var t = function (key, fallback) {
    return (i18n[key] !== undefined && i18n[key] !== '') ? i18n[key] : fallback;
  };

  function esc(value) {
    return String(value == null ? '' : value)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function shortDate(value) {
    value = String(value || '');
    return value.length >= 10 ? value.slice(0, 10) : value;
  }

  function kvRow(label, value, mono) {
    if (value === '' || value == null) {
      return '';
    }
    return '<dt>' + esc(label) + '</dt><dd' + (mono ? ' class="hero-check-mono"' : '') + '>'
      + esc(value) + '</dd>';
  }

  function renderWhois(whois) {
    if (!whois || typeof whois !== 'object') {
      return '';
    }
    var types = Array.isArray(whois.types) ? whois.types.join(', ') : '';
    var rows = ''
      + kvRow(t('source', 'Source'), whois.provider || '', false)
      + kvRow(t('status', 'Status'), whois.status || '', true)
      + kvRow(t('registered', 'Registered'), shortDate(whois.registered_at), true)
      + kvRow(t('records', 'Records'), whois.records ? (whois.records + (types ? ' (' + types + ')' : '')) : '', true)
      + kvRow(t('domain', 'Domain'), whois.domain || '', true);

    return rows === '' ? '' : '<dl class="hero-check-kv">' + rows + '</dl>';
  }

  function renderActions(data, actions) {
    if (!actions) {
      return '';
    }
    return '<div class="hero-check-actions">' + actions + '</div>';
  }

  function render(data) {
    var available = data.available;
    var title     = data.message || '';
    var detail    = data.detail || '';
    var pill      = data.via_label || '';
    var actions   = '';

    box.hidden = false;

    if (data.ok === false) {
      box.className = 'hero-check is-warn';
      box.innerHTML = '<div class="hero-check-head"><strong class="hero-check-title">' + esc(title)
        + '</strong></div><div class="hero-check-body">' + esc(detail) + '</div>';
      return;
    }

    if (available === true) {
      box.className = 'hero-check is-free';
      actions = '<a class="btn btn-primary" href="' + esc(data.register_url || '') + '">'
        + esc(t('register', 'Register free')) + '</a>'
        + '<a class="btn btn-outline" href="' + esc(data.whois_url || '') + '">'
        + esc(t('whois', 'WHOIS')) + '</a>';
      box.innerHTML = '<div class="hero-check-head"><strong class="hero-check-title">' + esc(title)
        + '</strong><span class="hero-check-pill">' + esc(t('free', 'Available · free')) + '</span></div>'
        + '<div class="hero-check-body">' + esc(detail) + '</div>'
        + renderActions(data, actions);
      return;
    }

    if (available === false) {
      box.className = 'hero-check is-taken';
      actions = '<a class="btn btn-outline" href="' + esc(data.whois_url || '') + '">'
        + esc(t('whois_full', 'Full WHOIS')) + '</a>';
      if (data.via === 'dnshe') {
        actions += '<a class="btn btn-outline" href="https://dnshe.com/" target="_blank" rel="noopener noreferrer">'
          + esc(t('dnshe', 'Open dnshe.com')) + '</a>';
      }
      box.innerHTML = '<div class="hero-check-head"><strong class="hero-check-title">' + esc(title)
        + '</strong>' + (pill ? '<span class="hero-check-pill">' + esc(pill) + '</span>' : '') + '</div>'
        + '<div class="hero-check-body">' + esc(detail) + '</div>'
        + renderWhois(data.whois)
        + renderActions(data, actions);
      return;
    }

    box.className = 'hero-check is-warn';
    actions = '<a class="btn btn-outline" href="' + esc(data.register_url || '') + '">'
      + esc(t('continue', 'Continue to registration')) + '</a>';
    box.innerHTML = '<div class="hero-check-head"><strong class="hero-check-title">' + esc(title)
      + '</strong></div><div class="hero-check-body">' + esc(detail) + '</div>'
      + renderActions(data, actions);
  }

  form.addEventListener('submit', function (event) {
    event.preventDefault();

    var label = input ? String(input.value || '').trim().toLowerCase() : '';
    var zone  = zoneSel ? String(zoneSel.value || '') : String(cfg.defaultZone || '');

    if (label === '') {
      if (input) { input.focus(); }
      render({ ok: false, available: null, message: t('need_name', 'Type a name first'), detail: '' });
      return;
    }

    box.hidden = false;
    box.className = 'hero-check is-loading';
    box.innerHTML = '<div class="hero-check-body">' + esc(t('checking', 'Checking…')) + '</div>';

    var url = String(cfg.endpoint || '') + '?zone=' + encodeURIComponent(zone)
      + '&label=' + encodeURIComponent(label)
      + '&lang=' + encodeURIComponent(String(cfg.lang || 'en'));
    fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then(function (response) { return response.json(); })
      .then(render)
      .catch(function () {
        box.className = 'hero-check is-warn';
        box.innerHTML = '<div class="hero-check-body">' + esc(t('error', 'The check could not be completed. Try again.')) + '</div>';
      });
  });
})();
