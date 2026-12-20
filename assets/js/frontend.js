(function () {
  'use strict';

  const I18N = window.dcsveI18n || {};
  const MONTHS = I18N.months || ['Januar','Februar','März','April','Mai','Juni','Juli','August','September','Oktober','November','Dezember'];
  const MONTHS_SHORT = I18N.monthsShort || ['Jan','Feb','Mär','Apr','Mai','Jun','Jul','Aug','Sep','Okt','Nov','Dez'];
  const WDAYS = I18N.wdays || ['So','Mo','Di','Mi','Do','Fr','Sa'];
  const LINK_LABEL = I18N.moreInfo || 'Weitere Informationen';
  const TIME_FORMAT = I18N.time || '%s Uhr';
  const NO_EVENTS = I18N.noEvents || {};

  // Mirrors dcsve_no_events_key() in divi-csv-events.php.
  function noEventsText(period, config) {
    let key = period;
    if (config.showPast && period !== 'all') key = 'past';
    else if (period !== 'all' && (parseInt(config.periodCount, 10) || 1) > 1) key = 'range';
    return NO_EVENTS[key] || NO_EVENTS.range || 'Im gewählten Zeitraum stehen keine weiteren Termine an.';
  }

  function noEventsHtml(period, config) {
    return '<div class="dcsve_csv_events__no-events">' + noEventsText(period, config) + '</div>';
  }

  // "In diesem Jahr stehen keine weiteren Termine an. Vorschau auf 2027:" (mirrors RenderCallbackTrait).
  function nextNoteText(period, config) {
    const tpl = I18N.nextPreview || 'Vorschau auf %s:';
    // The server's date (site time zone), so the note matches the events the server filtered.
    return noEventsText(period, config) + ' ' + tpl.replace('%s', periodLabel(period, config.periodCount || 1, config.today || isoDate(new Date())));
  }

  // ─── Init ───

  function initAll() {
    const modules = document.querySelectorAll('.dcsve_csv_events');
    for (let i = 0; i < modules.length; i++) {
      initModule(modules[i]);
    }
  }

  function initModule(wrap) {
    const configEl = wrap.querySelector('.dcsve-config');
    const config = configEl ? JSON.parse(configEl.textContent) : {};
    wrap._dcsveConfig = config;
    wrap._dcsveCurrentView = config.fixedView || 'list';
    wrap._dcsvePeriod = config.period || 'year';
    wrap._dcsveNote = config.nextNote || '';
    wrap._dcsveEvents = initialEvents(wrap, config);

    // Period filter buttons.
    const periodBtns = wrap.querySelectorAll('.dcsve_csv_events__periods .dcsve_csv_events__btn');
    for (let i = 0; i < periodBtns.length; i++) {
      periodBtns[i].addEventListener('click', function () {
        const period = this.getAttribute('data-period');
        const all = wrap.querySelectorAll('.dcsve_csv_events__periods .dcsve_csv_events__btn');
        for (let b = 0; b < all.length; b++) all[b].classList.remove('dcsve_csv_events__btn--active');
        this.classList.add('dcsve_csv_events__btn--active');
        wrap._dcsvePeriod = period;
        fetchAndRender(wrap, period);
      });
    }

    // Print button.
    const printBtns = wrap.querySelectorAll('.dcsve_csv_events__btn-print');
    for (let k = 0; k < printBtns.length; k++) {
      printBtns[k].addEventListener('click', function () { printEvents(wrap); });
    }

    // View switcher buttons.
    const viewBtns = wrap.querySelectorAll('.dcsve_csv_events__views .dcsve_csv_events__btn-view');
    for (let j = 0; j < viewBtns.length; j++) {
      viewBtns[j].addEventListener('click', function () {
        const all = wrap.querySelectorAll('.dcsve_csv_events__views .dcsve_csv_events__btn-view');
        for (let b = 0; b < all.length; b++) all[b].classList.remove('dcsve_csv_events__btn--active');
        this.classList.add('dcsve_csv_events__btn--active');
        wrap._dcsveCurrentView = this.getAttribute('data-view');
        switchView(wrap, wrap._dcsveCurrentView);
      });
    }

    // Slider navigation (delegate to content area).
    wrap.addEventListener('click', function (e) {
      const nav = e.target.closest('.dcsve_csv_events__slider-nav');
      if (!nav) return;
      const sliderId = nav.getAttribute('data-slider');
      const track = document.getElementById(sliderId);
      if (!track) return;
      const amount = nav.classList.contains('dcsve_csv_events__slider-prev') ? -260 : 260;
      track.scrollBy({ left: amount, behavior: 'smooth' });
    });
  }

  // The events currently shown: PHP embeds the filtered list in file mode and the
  // unfiltered list in paste mode (see fetchAndRender).
  function initialEvents(wrap, config) {
    const dataEl = wrap.querySelector('.dcsve-data');
    if (!dataEl) return [];
    let data = [];
    try { data = JSON.parse(dataEl.textContent) || []; } catch (e) { return []; }
    if (config.sourceMode === 'paste') {
      const period = config.period || 'year';
      const events = filterEvents(data, period, config.periodCount || 1, !!config.showPast, config.count || 0, 0);
      if (events.length || !wantsNext(config, period)) return events;
      return filterEvents(data, period, config.periodCount || 1, !!config.showPast, config.count || 0, 1);
    }
    return data;
  }

  // ─── Fetch & Render ───

  function fetchAndRender(wrap, period) {
    const config = wrap._dcsveConfig;
    const dataEl = wrap.querySelector('.dcsve-data');
    if (!dataEl) return;

    // Paste mode has no public REST route; the data tag holds the unfiltered list.
    if (config.sourceMode === 'paste') {
      let all = [];
      try { all = JSON.parse(dataEl.textContent) || []; } catch (e) { return; }
      let events = filterEvents(all, period, config.periodCount || 1, !!config.showPast, config.count || 0, 0);
      wrap._dcsveNote = '';
      if (!events.length && wantsNext(config, period)) {
        events = filterEvents(all, period, config.periodCount || 1, !!config.showPast, config.count || 0, 1);
        if (events.length) wrap._dcsveNote = nextNoteText(period, config);
      }
      wrap._dcsveEvents = events;
      renderAllViews(wrap, events, config);
      switchView(wrap, wrap._dcsveCurrentView);
      return;
    }

    const csvUrl = config.csvUrl || '';
    if (!csvUrl) return;

    const load = function (offset) {
      const params = new URLSearchParams({
        csv_url:       csvUrl,
        period:        period,
        period_count:  String(config.periodCount || 1),
        count:         String(config.count || 0),
        show_past:     config.showPast ? '1' : '0',
        period_offset: String(offset),
      });
      return fetch((window.dcsveRestUrl || '/wp-json/') + 'divi-csv-events/v1/events?' + params.toString())
        .then(function (res) { return res.json(); })
        .then(function (events) { return Array.isArray(events) ? events : []; });
    };

    // Only the latest click may render: an older, slower chain must not overwrite it.
    const ticket = (wrap._dcsveTicket || 0) + 1;
    wrap._dcsveTicket = ticket;

    load(0)
      .then(function (events) {
        if (events.length || !wantsNext(config, period)) return { events: events, note: '' };
        return load(1).then(function (next) { return { events: next, note: next.length ? nextNoteText(period, config) : '' }; });
      })
      .then(function (res) {
        if (wrap._dcsveTicket !== ticket) return;
        const events = res.events;
        wrap._dcsveNote = res.note;
        wrap._dcsveEvents = events;
        renderAllViews(wrap, events, config);
        switchView(wrap, wrap._dcsveCurrentView);
      })
      .catch(function () {
        // Silently handle fetch errors on the frontend.
      });
  }

  // ─── Client-side filter (mirrors CsvParser::filter_events) ───

  function isoDate(d) {
    const m = d.getMonth() + 1, day = d.getDate();
    return d.getFullYear() + '-' + (m < 10 ? '0' : '') + m + '-' + (day < 10 ? '0' : '') + day;
  }

  function lastDay(e) {
    return e.end_date || e.date;
  }

  function wantsNext(config, period) {
    return !!config.nextIfEmpty && period !== 'all';
  }

  // Mirrors CsvParser::period_window(): the current period (offset 0) or the following one (offset 1).
  function periodWindow(period, periodCount, offset, todayIso) {
    const n = Math.max(1, parseInt(periodCount, 10) || 1);
    const shift = Math.max(0, offset || 0) * n;
    const p = todayIso.split('-').map(Number), year = p[0], month = p[1], day = p[2];
    if (period === 'week') {
      const t = new Date(year, month - 1, day);
      const dow = t.getDay() === 0 ? 7 : t.getDay();
      const monday = new Date(year, month - 1, day - (dow - 1) + shift * 7);
      return [isoDate(monday), isoDate(new Date(monday.getFullYear(), monday.getMonth(), monday.getDate() + n * 7 - 1))];
    }
    if (period === 'month' || period === 'quarter') {
      const firstMonth = period === 'month' ? month + shift : Math.floor((month - 1) / 3) * 3 + 1 + shift * 3;
      const len = period === 'month' ? n : n * 3;
      const first = new Date(year, firstMonth - 1, 1);
      const last = new Date(year, firstMonth - 1 + len, 0);
      return [isoDate(first), isoDate(last)];
    }
    return [(year + shift) + '-01-01', (year + shift + n - 1) + '-12-31'];
  }

  // Mirrors CsvParser::period_label(): "2027", "Januar 2027", "Q1 2027", "4. bis 10. Januar 2027".
  function periodLabel(period, periodCount, todayIso) {
    const w = periodWindow(period, periodCount, 1, todayIso);
    const n = Math.max(1, parseInt(periodCount, 10) || 1);
    const range = function (a, b) { return (I18N.range || '%1$s bis %2$s').replace('%1$s', a).replace('%2$s', b); };
    const y = function (d) { return d.slice(0, 4); };
    const m = function (d) { return MONTHS[parseInt(d.slice(5, 7), 10) - 1]; };
    const dd = function (d) { return parseInt(d.slice(8, 10), 10) + '.'; };
    if (period === 'month') return n === 1 ? m(w[0]) + ' ' + y(w[0]) : range(m(w[0]) + ' ' + y(w[0]), m(w[1]) + ' ' + y(w[1]));
    if (period === 'quarter') {
      const q = function (d) { return 'Q' + (Math.floor((parseInt(d.slice(5, 7), 10) - 1) / 3) + 1) + ' ' + y(d); };
      return n === 1 ? q(w[0]) : range(q(w[0]), q(w[1]));
    }
    if (period === 'week') {
      if (y(w[0]) !== y(w[1])) return range(dd(w[0]) + ' ' + m(w[0]) + ' ' + y(w[0]), dd(w[1]) + ' ' + m(w[1]) + ' ' + y(w[1]));
      if (w[0].slice(5, 7) !== w[1].slice(5, 7)) return range(dd(w[0]) + ' ' + m(w[0]), dd(w[1]) + ' ' + m(w[1]) + ' ' + y(w[1]));
      return range(dd(w[0]), dd(w[1]) + ' ' + m(w[1]) + ' ' + y(w[1]));
    }
    return n === 1 ? y(w[0]) : range(y(w[0]), y(w[1]));
  }

  function filterEvents(events, period, periodCount, showPast, count, offset) {
    const today = isoDate(new Date());

    let result = showPast ? events.slice() : events.filter(function (e) { return lastDay(e) >= today; });

    if (period !== 'all') {
      const w = periodWindow(period, periodCount, offset || 0, today);
      const startDate = w[0], endDate = w[1];
      const effectiveStart = showPast ? startDate : (startDate > today ? startDate : today);
      result = result.filter(function (e) { return lastDay(e) >= effectiveStart && e.date <= endDate; });
    }

    if (count > 0) result = result.slice(0, count);
    return result;
  }

  // ─── Render functions ───

  function parseDate(datum) {
    const parts = datum.split('-');
    return new Date(parseInt(parts[0]), parseInt(parts[1]) - 1, parseInt(parts[2]));
  }

  function formatTime(e, withSuffix) {
    const start = e.start_time || '', end = e.end_time || '';
    const time = start && end ? start + '\u2013' + end : (start || e.time || '');
    if (!time) return '';
    return withSuffix === false ? time : TIME_FORMAT.replace('%s', time);
  }


  function renderDate(e, d) {
    const span = function (part, text) { return '<span class="dcsve_csv_events__d-' + part + '">' + esc(text) + '</span>'; };
    const explode = function (date) { const x = parseDate(date); return [WDAYS[x.getDay()], String(x.getDate()), MONTHS_SHORT[x.getMonth()]]; };
    const a = explode(e.date);
    const hasEnd = !!e.end_date;
    if (!d.stacked) {
      const one = function (p) { return (d.weekday ? span('wday', p[0] + ',') + ' ' : '') + span('day', p[1] + '.') + ' ' + span('mon', p[2] + '.'); };
      let html = one(a);
      if (hasEnd) html += ' \u2013 ' + one(explode(e.end_date));
      return html;
    }
    const block = function (p) { return '<span class="dcsve_csv_events__d-block">' + (d.weekday ? span('wday', p[0]) : '') + span('day', p[1]) + span('mon', p[2]) + '</span>'; };
    let html = block(a);
    if (hasEnd) html += '<span class="dcsve_csv_events__d-sep" aria-hidden="true">\u2013</span>' + block(explode(e.end_date));
    return '<span class="dcsve_csv_events__d-stack">' + html + '</span>';
  }

  function badgeParts(e) {
    const d = parseDate(e.date);
    if (!e.end_date) return [String(d.getDate()), MONTHS_SHORT[d.getMonth()]];
    const ed = parseDate(e.end_date);
    if (d.getMonth() === ed.getMonth() && d.getFullYear() === ed.getFullYear()) {
      return [d.getDate() + '\u2013' + ed.getDate(), MONTHS_SHORT[d.getMonth()]];
    }
    if (d.getFullYear() !== ed.getFullYear()) {
      return [d.getDate() + '. ' + MONTHS_SHORT[d.getMonth()] + ' \u2013', ed.getDate() + '. ' + MONTHS_SHORT[ed.getMonth()]];
    }
    return [d.getDate() + '.\u2013' + ed.getDate() + '.', MONTHS_SHORT[d.getMonth()] + '\u2013' + MONTHS_SHORT[ed.getMonth()]];
  }

  const PIN_SVG = '<svg class="dcsve_csv_events__pin" viewBox="0 0 24 24" width="1em" height="1em" aria-hidden="true" focusable="false"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M12 21s-6-5.5-6-11a6 6 0 0 1 12 0c0 5.5-6 11-6 11z"/><circle cx="12" cy="10" r="2.2" fill="none" stroke="currentColor" stroke-width="2"/></svg>';

  function displayFlags(config, period) {
    const d = config.display || {};
    const on = function (k) { return d[k] === undefined ? true : !!d[k]; };
    return { empty: noEventsHtml(period, config), time: on('time'), location: on('location'), description: on('description'), link: on('link'), monthHeadings: on('monthHeadings'), tableHeader: on('tableHeader'), weekday: on('weekday'), stacked: !!d.stacked, linkLabel: d.linkLabel || LINK_LABEL };
  }

  function renderLocation(e) {
    if (!e.location) return '';
    return PIN_SVG + '<span class="dcsve_csv_events__location">' + esc(e.location) + '</span>';
  }

  function renderMeta(e, d) {
    let html = '';
    const t = d.time ? formatTime(e) : '';
    if (t) html += '<span class="dcsve_csv_events__meta-time">' + esc(t) + '</span>';
    if (d.location && e.location) html += '<span class="dcsve_csv_events__meta-loc">' + renderLocation(e) + '</span>';
    return html;
  }

  function renderLink(e, d) {
    if (!e.link) return '';
    if (d.linkAsUrl) {
      return '<a class="dcsve_csv_events__link dcsve_csv_events__link--url" href="' + esc(e.link) + '">' + esc(e.link) + '</a>';
    }
    return '<a class="dcsve_csv_events__link" href="' + esc(e.link) + '" target="_blank" rel="noopener noreferrer">' + esc(d.linkLabel) + '</a>';
  }

  function groupByMonth(events) {
    const grouped = {};
    const order = [];
    for (let i = 0; i < events.length; i++) {
      const d = parseDate(events[i].date);
      const key = MONTHS[d.getMonth()] + ' ' + d.getFullYear();
      if (!grouped[key]) { grouped[key] = []; order.push(key); }
      grouped[key].push(events[i]);
    }
    return { groups: grouped, order: order };
  }

  function esc(str) {
    const div = document.createElement('div');
    div.textContent = str || '';
    return div.innerHTML;
  }

  function renderList(events, d) {
    const g = groupByMonth(events);
    let html = '';
    for (let i = 0; i < g.order.length; i++) {
      const month = g.order[i];
      const items = g.groups[month];
      html += '<div class="dcsve_csv_events__group">';
      if (d.monthHeadings) html += '<div class="dcsve_csv_events__month dcsve_csv_events__el-month">' + esc(month) + '</div>';
      for (let j = 0; j < items.length; j++) {
        const e = items[j];
        html += '<div class="dcsve_csv_events__list-item">';
        html += '<div class="dcsve_csv_events__list-date dcsve_csv_events__el-date">' + renderDate(e, d);
        const t = d.time ? formatTime(e) : '';
        if (t) html += '<strong>' + esc(t) + '</strong>';
        html += '</div>';
        html += '<div class="dcsve_csv_events__list-body">';
        html += '<div class="dcsve_csv_events__list-title dcsve_csv_events__el-title">' + esc(e.title) + '</div>';
        if (d.location && e.location) html += '<div class="dcsve_csv_events__list-meta dcsve_csv_events__el-meta">' + renderLocation(e) + '</div>';
        if (d.description && e.description) html += '<div class="dcsve_csv_events__list-desc dcsve_csv_events__el-desc">' + esc(e.description) + '</div>';
        if (d.link) html += renderLink(e, d);
        html += '</div></div>';
      }
      html += '</div>';
    }
    return html || d.empty;
  }

  function renderCards(events, d) {
    const g = groupByMonth(events);
    let html = '';
    for (let i = 0; i < g.order.length; i++) {
      const month = g.order[i];
      const items = g.groups[month];
      html += '<div class="dcsve_csv_events__group">';
      if (d.monthHeadings) html += '<div class="dcsve_csv_events__month dcsve_csv_events__el-month">' + esc(month) + '</div>';
      html += '<div class="dcsve_csv_events__cards-grid">';
      for (let j = 0; j < items.length; j++) {
        const e = items[j], badge = badgeParts(e);
        html += '<div class="dcsve_csv_events__card">';
        html += '<div class="dcsve_csv_events__card-date dcsve_csv_events__el-date"><span class="dcsve_csv_events__card-day dcsve_csv_events__d-day">' + esc(badge[0]) + '</span>';
        html += '<span class="dcsve_csv_events__card-mon dcsve_csv_events__d-mon">' + esc(badge[1]) + '</span></div>';
        html += '<div class="dcsve_csv_events__card-body">';
        const meta = renderMeta(e, d);
        html += '<div class="dcsve_csv_events__card-title dcsve_csv_events__el-title">' + esc(e.title) + '</div>';
        if (meta) html += '<div class="dcsve_csv_events__card-meta dcsve_csv_events__el-meta">' + meta + '</div>';
        if (d.description && e.description) html += '<div class="dcsve_csv_events__card-desc dcsve_csv_events__el-desc">' + esc(e.description) + '</div>';
        if (d.link) html += renderLink(e, d);
        html += '</div></div>';
      }
      html += '</div></div>';
    }
    return html || d.empty;
  }

  function renderTable(events, d) {
    const showDetails = d.description || d.link;
    const columns = 2 + (d.time ? 1 : 0) + (d.location ? 1 : 0) + (showDetails ? 1 : 0);
    let html = '<div class="dcsve_csv_events__table-wrap"><table class="dcsve_csv_events__table">';
    if (d.tableHeader) {
      html += '<thead><tr><th>' + esc(I18N.colDate || 'Datum') + '</th>';
      if (d.time) html += '<th>' + esc(I18N.colTime || 'Uhrzeit') + '</th>';
      html += '<th>' + esc(I18N.colTitle || 'Veranstaltung') + '</th>';
      if (d.location) html += '<th>' + esc(I18N.colLocation || 'Ort') + '</th>';
      if (showDetails) html += '<th>' + esc(I18N.colDetails || 'Details') + '</th>';
      html += '</tr></thead>';
    }
    html += '<tbody>';
    let lastMonth = '';
    for (let i = 0; i < events.length; i++) {
      const e = events[i], dt = parseDate(e.date);
      const m = MONTHS[dt.getMonth()] + ' ' + dt.getFullYear();
      if (d.monthHeadings && m !== lastMonth) { html += '<tr class="dcsve_csv_events__table-month"><td class="dcsve_csv_events__el-month" colspan="' + columns + '">' + esc(m) + '</td></tr>'; lastMonth = m; }
      html += '<tr><td class="dcsve_csv_events__table-nowrap dcsve_csv_events__el-date">' + renderDate(e, d) + '</td>';
      if (d.time) html += '<td class="dcsve_csv_events__table-nowrap dcsve_csv_events__el-date">' + esc(formatTime(e, false)) + '</td>';
      html += '<td class="dcsve_csv_events__table-title dcsve_csv_events__el-title">' + esc(e.title) + '</td>';
      if (d.location) html += '<td class="dcsve_csv_events__el-meta">' + renderLocation(e) + '</td>';
      if (showDetails) {
        html += '<td class="dcsve_csv_events__table-desc dcsve_csv_events__el-desc">';
        if (d.description) html += esc(e.description);
        if (d.link) html += renderLink(e, d);
        html += '</td>';
      }
      html += '</tr>';
    }
    html += '</tbody></table></div>';
    if (events.length === 0) html = d.empty;
    return html;
  }

  function renderSlider(events, d) {
    const sliderId = 'dcsve-slider-' + Math.random().toString(36).substr(2, 8);
    let html = '<div class="dcsve_csv_events__slider-wrap">';
    html += '<div class="dcsve_csv_events__slider-track" id="' + sliderId + '">';
    for (let i = 0; i < events.length; i++) {
      const e = events[i], badge = badgeParts(e);
      html += '<div class="dcsve_csv_events__slider-card">';
      html += '<div class="dcsve_csv_events__slider-badge dcsve_csv_events__el-date">';
      html += '<div class="dcsve_csv_events__slider-badge-day dcsve_csv_events__d-day">' + esc(badge[0]) + '</div>';
      html += '<div class="dcsve_csv_events__slider-badge-mon dcsve_csv_events__d-mon">' + esc(badge[1]) + '</div>';
      html += '</div>';
      html += '<div class="dcsve_csv_events__slider-body">';
      const meta = renderMeta(e, d);
      html += '<div class="dcsve_csv_events__slider-title dcsve_csv_events__el-title">' + esc(e.title) + '</div>';
      if (meta) html += '<div class="dcsve_csv_events__slider-detail dcsve_csv_events__el-meta">' + meta + '</div>';
      if (d.description && e.description) html += '<div class="dcsve_csv_events__slider-desc dcsve_csv_events__el-desc">' + esc(e.description) + '</div>';
      if (d.link) html += renderLink(e, d);
      html += '</div></div>';
    }
    html += '</div>';
    html += '<button class="dcsve_csv_events__slider-nav dcsve_csv_events__slider-prev" data-slider="' + sliderId + '" aria-label="' + esc(I18N.prev || 'Zurück') + '">&lsaquo;</button>';
    html += '<button class="dcsve_csv_events__slider-nav dcsve_csv_events__slider-next" data-slider="' + sliderId + '" aria-label="' + esc(I18N.next || 'Weiter') + '">&rsaquo;</button>';
    html += '</div>';
    if (events.length === 0) html = d.empty;
    return html;
  }

  function renderAllViews(wrap, events, config) {
    const content = wrap.querySelector('.dcsve_csv_events__content');
    if (!content) return;

    const showViewSwitcher = config.showViewSwitcher;
    const fixedView = config.fixedView || '';

    // Determine which views to render.
    const views = showViewSwitcher ? ['list', 'cards', 'table', 'slider'] : (fixedView ? [fixedView] : ['list', 'cards', 'table', 'slider']);
    const defaultView = wrap._dcsveCurrentView || fixedView || 'list';
    const d = displayFlags(config, wrap._dcsvePeriod || config.period || 'year');

    let html = (wrap._dcsveNote && events.length) ? '<div class="dcsve_csv_events__no-events dcsve_csv_events__next-note">' + esc(wrap._dcsveNote) + '</div>' : '';
    for (let i = 0; i < views.length; i++) {
      const v = views[i];
      const display = (v === defaultView) ? '' : ' style="display:none"';
      html += '<div class="dcsve_csv_events__view" data-view="' + v + '"' + display + '>';
      if (v === 'list')   html += renderList(events, d);
      if (v === 'cards')  html += renderCards(events, d);
      if (v === 'table')  html += renderTable(events, d);
      if (v === 'slider') html += renderSlider(events, d);
      html += '</div>';
    }

    content.innerHTML = html;
  }

  // ─── Print ───

  const PRINT_CSS = [
    '@page{size:A4;margin:15mm}',
    'html,body{margin:0;padding:0;background:#fff;color:#000}',
    'body{font:11px/1.45 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;-webkit-print-color-adjust:exact;print-color-adjust:exact}',
    '.dcsve-print__logo{display:block;max-height:48px;max-width:220px;width:auto;height:auto;margin:0 0 8px}',
    '.dcsve-print__site{font-size:11px;color:#555;text-transform:uppercase;letter-spacing:.06em;margin:0 0 4px}',
    '.dcsve-print__title{font-size:18px;font-weight:700;margin:0 0 2px}',
    '.dcsve-print__meta{font-size:10px;color:#555;margin:0 0 12px}',
    '.dcsve_csv_events{font-size:11px;color:#000}',
    '.dcsve_csv_events__link--url{display:block;margin:2px 0 0;padding:0;border:0;background:none;font-size:9.5px;color:#333;text-decoration:none;word-break:break-all}',
    '.dcsve_csv_events__month{font-size:12px;margin:10px 0 4px;color:#000;break-after:avoid}',
    '.dcsve_csv_events__table{font-size:10.5px}',
    '.dcsve_csv_events__table th{font-size:10px;padding:4px 6px;color:#000;border-bottom:1px solid #000}',
    '.dcsve_csv_events__table td{padding:4px 6px;border-bottom:1px solid #ccc;vertical-align:top}',
    '.dcsve_csv_events__table-month td{font-size:11px;padding:8px 6px 3px;color:#000;border-bottom:1px solid #000}',
    '.dcsve_csv_events__table-desc{color:#333}',
    '.dcsve_csv_events__list-item{padding:5px 0;border-bottom:1px solid #ccc;gap:10px}',
    '.dcsve_csv_events__list-date{min-width:80px;font-size:10.5px;color:#000}',
    '.dcsve_csv_events__list-title{font-size:11.5px;color:#000}',
    '.dcsve_csv_events__list-meta,.dcsve_csv_events__list-desc{font-size:10.5px;color:#333}',
    '.dcsve_csv_events__cards-grid{grid-template-columns:repeat(2,1fr);gap:6px}',
    '.dcsve_csv_events__card{padding:8px 10px;border:1px solid #bbb;border-radius:4px;gap:8px}',
    '.dcsve_csv_events__card-date{background:#eee;color:#000;min-width:38px;height:38px}',
    '.dcsve_csv_events__card-title{font-size:11px;color:#000}',
    '.dcsve_csv_events__card-meta,.dcsve_csv_events__card-desc{font-size:10px;color:#333;white-space:normal}',
    'tr,.dcsve_csv_events__list-item,.dcsve_csv_events__card{break-inside:avoid}',
    '.dcsve_csv_events--date-stacked .dcsve_csv_events__d-day{font-size:1.4em}'
  ].join('\n');

  function fmtToday() {
    const n = new Date();
    return (n.getDate() < 10 ? '0' : '') + n.getDate() + '.' + (n.getMonth() < 9 ? '0' : '') + (n.getMonth() + 1) + '.' + n.getFullYear();
  }

  // Builds the standalone print document for the events currently shown.
  // Past events are always dropped, link buttons are hidden, the view comes from config.printView.
  function buildPrintDocument(config, events, period, stylesheetHref, note) {
    const today = isoDate(new Date());
    const upcoming = (events || []).filter(function (e) { return lastDay(e) >= today; });
    // Print always drops past events, so its empty text is the one for upcoming events.
    const d = displayFlags(Object.assign({}, config, { showPast: false }), period || config.period || 'year');
    const pd = config.printDisplay || {};
    const on = function (k, fallback) { return pd[k] === undefined ? fallback : !!pd[k]; };
    d.weekday = on('weekday', d.weekday);
    d.time = on('time', d.time);
    d.location = on('location', d.location);
    d.description = on('description', d.description);
    d.monthHeadings = on('monthHeadings', d.monthHeadings);
    d.link = on('linkUrl', false);
    d.tableHeader = on('tableHeader', d.tableHeader);
    d.linkAsUrl = true;
    const showLogo = on('logo', true) && !!config.logoUrl;
    const showSiteTitle = on('siteTitle', true) && !!config.siteTitle;
    const view = config.printView || 'table';
    let body;
    if (!upcoming.length) body = d.empty;
    else if (view === 'list') body = renderList(upcoming, d);
    else if (view === 'cards') body = renderCards(upcoming, d);
    else body = renderTable(upcoming, d);

    const periods = I18N.periods || {};
    const metaParts = [];
    if (periods[period]) metaParts.push(periods[period]);
    if (note) metaParts.push(note);
    metaParts.push((I18N.printedOn || 'Stand: %s').replace('%s', fmtToday()));
    const title = config.heading || '';
    const stackedClass = d.stacked ? ' dcsve_csv_events--date-stacked' : '';

    return '<!doctype html><html><head><meta charset="utf-8"><title>' + esc(title) + '</title>'
      + (stylesheetHref ? '<link rel="stylesheet" href="' + esc(stylesheetHref) + '">' : '')
      + '<style>' + PRINT_CSS + '</style></head><body>'
      + '<div class="dcsve_csv_events dcsve_csv_events--print"><div class="dcsve_csv_events__inner' + stackedClass + '" style="--dcsve-accent:#000">'
      + (showLogo ? '<img class="dcsve-print__logo" src="' + esc(config.logoUrl) + '" alt="">' : '')
      + (showSiteTitle ? '<div class="dcsve-print__site">' + esc(config.siteTitle) + '</div>' : '')
      + (title ? '<h1 class="dcsve-print__title">' + esc(title) + '</h1>' : '')
      + '<p class="dcsve-print__meta">' + esc(metaParts.join(' \u00b7 ')) + '</p>'
      + '<div class="dcsve_csv_events__content"><div class="dcsve_csv_events__view" data-view="' + esc(view) + '">' + body + '</div></div>'
      + '</div></div>'
      + '<script>window.addEventListener("load",function(){setTimeout(function(){window.print();},250);});<\/script>'
      + '</body></html>';
  }

  function printEvents(wrap) {
    const link = document.getElementById('divi-csv-events-bundle-style-css');
    const html = buildPrintDocument(wrap._dcsveConfig || {}, wrap._dcsveEvents || [], wrap._dcsvePeriod, link ? link.href : '', wrap._dcsveNote || '');
    const win = window.open('', '_blank');
    if (!win) return;
    win.document.open();
    win.document.write(html);
    win.document.close();
  }

  function switchView(wrap, targetView) {
    const views = wrap.querySelectorAll('.dcsve_csv_events__view');
    for (let i = 0; i < views.length; i++) {
      views[i].style.display = views[i].getAttribute('data-view') === targetView ? '' : 'none';
    }
  }

  // ─── Boot ───

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initAll);
  } else {
    initAll();
  }
})();
