/*
 * A timesheet (agent/timesheet.php, functions/timesheets.php): draws the week tabs and a row a day from #timesheetData,
 * opens a day on the side to fill in - blocks of work (start to end, any number, a meal break or a split shift between
 * them) on California rules, checked for meal periods as timesheetCaAnalyze() checks them; its ticket time with when
 * each note was worked; hours by charge code with notes - and saves it as it is typed (agent/ajax.php
 * timesheet_save_day), taking back what the server worked out. Submitting waits for the last save, and on California
 * rules opens the signing window first.
 */
(function () {
    'use strict';

    const dataEl = document.getElementById('timesheetData');
    if (!dataEl) {
        return;
    }
    const D = JSON.parse(dataEl.textContent);
    const hm = D.format === 'hm';
    const weeksEl = document.getElementById('timesheetWeeks');
    const daysEl = document.getElementById('timesheetDays');
    const panelEl = document.getElementById('timesheetDay');
    const panel = bootstrap.Offcanvas.getOrCreateInstance(panelEl);
    const body = panelEl.querySelector('[data-day-body]');
    const savedEl = document.getElementById('timesheetSaved');
    const readOnly = D.locked !== '';
    const ISSUES = {
        1: { missing: 'No meal period - one is due for a day over 5 hours', late: 'Meal period started after the 5th hour', short: 'Meal period was under 30 minutes' },
        2: { missing: 'No 2nd meal period - one is due for a day over 10 hours', late: '2nd meal period started after the 10th hour', short: '2nd meal period was under 30 minutes' },
    };
    let week = Math.min(D.open_week || 0, D.weeks.length - 1);
    let current = null;      // the date open on the side
    let codesAtOpen = null;  // hours on codes when it was opened - unaccounted time goes down from there
    let timer = null;        // the save waiting for typing to stop
    let saving = null;       // the save on its way
    let again = false;       // something changed while saving
    let removed = new Set(); // codes taken off the open day

    // ---------- small helpers ----------
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    function hours(m, zero) {
        m = Math.round(m || 0);
        if (!m) {
            return zero ? (hm ? '0:00' : '0') : '';
        }
        return hm ? Math.floor(m / 60) + ':' + String(m % 60).padStart(2, '0') : String(+(m / 60).toFixed(2));
    }
    // "7.5", "7:30", "7h30", "450m" -> minutes, as timesheetParseHours() reads them; null when it can't be read
    function parse(text) {
        text = String(text || '').trim().toLowerCase().replace(',', '.');
        if (text === '') {
            return 0;
        }
        let m = text.match(/^(\d{1,2}):(\d{1,2})$/) || text.match(/^(\d{1,2})h\s*(\d{1,2})?m?$/);
        if (m) {
            return +(m[2] || 0) < 60 ? +m[1] * 60 + +(m[2] || 0) : null;
        }
        m = text.match(/^(\d{1,4})\s*m(in)?$/);
        if (m) {
            return +m[1];
        }
        return text !== '.' && /^\d{0,2}(\.\d{1,2})?$/.test(text) ? Math.round(parseFloat(text) * 60) : null;
    }
    function clock(t) {
        if (!t) {
            return '';
        }
        const [h, m] = t.split(':').map(Number);
        return (h % 12 || 12) + ':' + String(m).padStart(2, '0') + (h < 12 ? ' AM' : ' PM');
    }
    function chip(color, label, m, tone) {
        return '<span class="itflow-timesheet-chip' + (tone ? ' itflow-timesheet-chip-' + tone : '') + '">' + (color ? '<i style="background:' + esc(color) + '"></i>' : '')
            + esc(label) + (m !== null ? ' <b>' + hours(m, true) + '</b>' : '') + '</span>';
    }
    function code(id) {
        return D.codes[id] || { name: 'Code ' + id, color: '#6c757d', kind: 'work', paid: 1, note: 0, max: 0, usable: false };
    }

    // ---------- the meal rules, as on the server ----------
    // A day's blocks [{start, end, gap}] as minutes [start, end, gap], past midnight rolled over - the rules of
    // timesheetCaParseBlocks(). {list, error}: no list, and why, when the blocks don't read.
    function read(blocks) {
        const rows = blocks.filter((b) => b.start || b.end);
        if (rows.some((b) => !b.start || !b.end)) {
            return { list: [], error: 'Each block needs a start and an end' };
        }
        if (rows.length > D.max_blocks) {
            return { list: [], error: 'At most ' + D.max_blocks + ' blocks a day' };
        }
        const minutes = (time) => { const [h, m] = time.split(':').map(Number); return h * 60 + m; };
        const list = [];
        let day = 0, first = null, lastEnd = null;
        for (const b of rows) {
            let start = minutes(b.start) + day * 1440;
            if (lastEnd !== null && start < lastEnd) {
                day++;
                start += 1440;
                if (start - lastEnd > 720) {
                    return { list: [], error: 'Blocks go in time order - ' + clock(b.start) + ' starts before the block above it ends' };
                }
            }
            let end = minutes(b.end) + day * 1440;
            if (end === start) {
                return { list: [], error: 'A block can\'t start and end at the same time' };
            }
            if (end < start) {
                day++;
                end += 1440;
            }
            first = first === null ? start : first;
            if (end - first > 1440 || day > 1) {
                return { list: [], error: 'The day spans more than 24 hours' };
            }
            list.push([start, end, list.length ? (b.gap === 'off' ? 'off' : 'meal') : '']);
            lastEnd = end;
        }
        return { list: list, error: '' };
    }
    function analyze(blocks) {
        let worked = 0, lastEnd = null;
        const gaps = [];
        read(blocks).list.forEach(function (p) {
            if (lastEnd !== null) {
                gaps.push({ before: worked, minutes: Math.max(0, p[0] - lastEnd), kind: p[2] });
            }
            worked += Math.max(0, p[1] - p[0]);
            lastEnd = p[1];
        });
        const meals = { 1: null, 2: null };
        let used = -1;
        [[1, 300], [2, 600]].forEach(function ([n, by]) {
            if (worked <= by) {
                return;
            }
            let status = 'missing';
            for (let i = used + 1; i < gaps.length; i++) {
                if (gaps[i].minutes >= 30 && gaps[i].before <= by) {
                    status = 'ok';
                    used = i;
                    break;
                }
            }
            if (status !== 'ok' && used + 1 < gaps.length) {
                used++;
                status = gaps[used].before <= by ? 'short' : 'late';
            }
            meals[n] = status;
        });
        return {
            worked: worked, meals: meals,
            mealMinutes: gaps.reduce((s, g) => s + (g.kind === 'off' ? 0 : g.minutes), 0),
            offMinutes: gaps.reduce((s, g) => s + (g.kind === 'off' ? g.minutes : 0), 0),
        };
    }

    // ---------- the week tabs and the day rows ----------
    function weekTotal(dates) {
        return dates.reduce((s, d) => s + (D.days[d] ? D.days[d].total : 0), 0);
    }
    function drawWeeks() {
        weeksEl.innerHTML = D.weeks.map(function (dates, i) {
            const first = D.days[dates[0]], last = D.days[dates[dates.length - 1]];
            const sameMonth = last.label.split(' ')[0] === first.label.split(' ')[0];
            const label = first.label + (dates.length > 1 ? ' - ' + (sameMonth ? last.label.split(' ')[1] : last.label) : '');
            const total = weekTotal(dates);
            return '<li class="nav-item"><button type="button" class="nav-link' + (i === week ? ' active' : '') + '" data-week="' + i + '">' + esc(label)
                + '<span class="itflow-timesheet-week-total">' + (total ? hours(total) + ' h' : '-') + '</span></button></li>';
        }).join('');
    }
    function dayRow(date) {
        const d = D.days[date];
        const parts = [];
        const flags = [];
        let times = '';
        if (d.ca) {
            const bl = d.ca.blocks || [];
            if (bl.length) {
                const a = analyze(bl);
                times = '<span class="fw-medium">' + clock(bl[0].start) + ' - ' + clock(bl[bl.length - 1].end) + '</span>'
                    + (a.mealMinutes || !a.offMinutes ? '<span class="text-body-secondary"> · ' + (a.mealMinutes ? a.mealMinutes + ' min meal' : 'no meal') + '</span>' : '')
                    + (a.offMinutes ? '<span class="text-body-secondary"> · split shift, ' + hours(a.offMinutes) + ' h off</span>' : '');
            }
            [1, 2].forEach(function (n) {
                const s = d.ca.meals[n];
                if (s && s !== 'ok') {
                    const answer = d.ca.answers['meal' + n];
                    flags.push(answer ? chip('', answer === 'chose' ? 'Meal ' + (n === 2 ? '2 ' : '') + s + ' - chose' : 'Meal premium', null, answer === 'chose' ? 'muted' : 'danger')
                        : chip('', 'Meal ' + (n === 2 ? '2 ' : '') + s + ' - say why', null, 'danger'));
                }
            });
            if (d.ca.answers.rest_missed) {
                flags.push(chip('', 'Rest premium', null, 'danger'));
            }
        } else if (d.rest_missed) {
            flags.push(chip('', 'Rest break missed', null, 'warning'));
        }
        if (d.tickets.billable + d.tickets.other) {
            parts.push(chip('#198754', 'Ticket time', d.tickets.billable + d.tickets.other));
        }
        Object.entries(d.codes).forEach(function ([id, e]) {
            if (e.m) {
                parts.push(chip(code(id).color, code(id).name, e.m));
            }
        });
        if (d.break_paid) {
            parts.push(chip('#20c997', 'Paid breaks', d.break_paid));
        }
        if (d.ca && d.ca.worked) {
            // The times are the hours worked - more than that on tickets and work codes is a mistake somewhere
            const spent = d.tickets.billable + d.tickets.other + Object.entries(d.codes).reduce((s, [id, e]) => s + (code(id).kind === 'leave' ? 0 : e.m), 0);
            if (spent > d.ca.worked) {
                flags.push(chip('', 'Codes over hours worked', null, 'warning'));
            }
        }
        Object.entries(d.filled || {}).forEach(function ([id, m]) {
            if (m) {
                parts.push(chip(code(id).color, code(id).name + ' (not on a code)', m));
            }
        });
        if (d.unallocated && (parts.length || d.ca)) {
            parts.push(chip('', 'Not on a code', d.unallocated, 'muted'));
        }
        if (d.auto_lost) {
            flags.push(chip('', 'Lost time (unaccounted)', d.auto_lost, 'warning'));
        }
        if (d.under && !d.auto_lost) {
            flags.push(chip('', 'Under ' + hours(d.expected) + ' h', null, 'warning'));
        }
        const overlaps = (d.entries || []).filter((e) => e.overlap).length;
        const outside = (d.entries || []).filter((e) => e.outside).length;
        if (overlaps) {
            flags.push(chip('', 'Ticket times overlap', null, 'warning'));
        }
        if (outside) {
            flags.push(chip('', outside + ' ticket ' + (outside === 1 ? 'entry' : 'entries') + ' outside your times', null, 'warning'));
        }
        const empty = !times && !parts.length;
        const off = !d.expected;
        return '<button type="button" class="list-group-item list-group-item-action itflow-timesheet-day' + (d.today ? ' is-today' : '') + (off ? ' is-off' : '') + (date === current ? ' is-open' : '') + '" data-date="' + date + '">'
            + '<div class="itflow-timesheet-day-date"><div class="itflow-timesheet-dow">' + d.dow + '</div><div class="fw-semibold">' + esc(d.label) + '</div></div>'
            + '<div class="flex-grow-1 min-w-0">'
            + (d.closure ? '<span class="badge rounded-pill bg-success-subtle text-success-emphasis me-2">' + esc(d.closure) + '</span>' : '')
            + (times ? '<div class="mb-1">' + times + '</div>' : '')
            + (parts.length || flags.length ? '<div class="itflow-timesheet-chips">' + parts.join('') + flags.join('') + '</div>' : '')
            + (empty && !d.closure ? '<span class="text-body-tertiary small">' + (d.future ? '' : (readOnly ? 'Nothing logged' : (off ? 'Day off' : 'Add your time'))) + '</span>' : '')
            + '</div>'
            + '<div class="itflow-timesheet-day-total">' + (d.total ? hours(d.total) : '<span class="text-body-tertiary">-</span>') + '</div>'
            + '<i class="fas fa-chevron-right text-body-tertiary ms-2"></i></button>';
    }
    function drawDays() {
        daysEl.innerHTML = D.weeks[week].map(dayRow).join('')
            + '<div class="list-group-item d-flex justify-content-between text-body-secondary"><span>Week total</span><b class="text-body pe-4">' + hours(weekTotal(D.weeks[week]), true) + ' h</b></div>';
    }
    function draw() {
        drawWeeks();
        drawDays();
    }

    // ---------- one day, on the side ----------
    function usableCodes(date, have) {
        const d = D.days[date];
        return Object.entries(D.codes).filter(function ([id, c]) {
            if (!c.usable || have.has(id) || (d.future && D.future === 'none')) {
                return false;
            }
            return !(d.future && D.future === 'leave') || c.kind === 'leave';
        });
    }
    function codeRow(id, e) {
        const c = code(id);
        const dis = readOnly ? ' disabled' : '';
        return '<div class="itflow-timesheet-code" data-code="' + id + '">'
            + '<div class="d-flex align-items-center gap-2"><span class="itflow-timesheet-dot" style="background:' + esc(c.color) + '"></span>'
            + '<span class="flex-grow-1">' + esc(c.name) + (c.paid ? '' : ' <span class="badge rounded-pill bg-body-tertiary text-body border">Unpaid</span>') + (c.kind === 'leave' ? ' <span class="badge rounded-pill bg-body-tertiary text-body border">Leave</span>' : '') + '</span>'
            + '<input type="text" inputmode="decimal" class="form-control form-control-sm text-end itflow-timesheet-hours" data-hours value="' + hours(e.m) + '" placeholder="0" aria-label="' + esc(c.name) + ' hours"' + dis + '>'
            + (readOnly ? '' : '<button type="button" class="btn btn-sm btn-link text-body-secondary px-1" data-note-toggle title="Note"><i class="far fa-comment-dots"></i></button>'
                + '<button type="button" class="btn btn-sm btn-link text-body-secondary px-1" data-remove title="Take it off"><i class="fas fa-times"></i></button>') + '</div>'
            // The note shows when there is one or the code needs one, else behind the note button
            + '<input type="text" class="form-control form-control-sm mt-1" data-note maxlength="255" value="' + esc(e.note) + '" placeholder="' + (c.note ? 'Note (needed)' : 'Note') + '"' + dis + (e.note || c.note ? '' : ' hidden') + '>'
            + '</div>';
    }
    function blockRow(b, i, dis) {
        return '<div data-block>'
            + (i ? '<div class="d-flex align-items-center gap-2 my-2 small"><span class="text-body-secondary">Then</span>'
                + '<select class="form-select select2 w-auto" data-gap aria-label="The time before this block"' + dis + '>'
                + '<option value="meal"' + (b.gap !== 'off' ? ' selected' : '') + '>a meal break</option>'
                + '<option value="off"' + (b.gap === 'off' ? ' selected' : '') + '>off between shifts (split shift)</option></select></div>' : '')
            + '<div class="row g-2 align-items-end">'
            + '<div class="col"><label class="form-label small mb-1">Start</label><div class="input-group"><span class="input-group-text"><i class="far fa-fw fa-clock"></i></span><input type="time" step="60" class="form-control" data-block-start value="' + esc(b.start) + '"' + dis + '></div></div>'
            + '<div class="col"><label class="form-label small mb-1">End</label><div class="input-group"><span class="input-group-text"><i class="far fa-fw fa-clock"></i></span><input type="time" step="60" class="form-control" data-block-end value="' + esc(b.end) + '"' + dis + '></div></div>'
            + (dis ? '' : '<div class="col-auto"><button type="button" class="btn btn-link text-body-secondary px-1" data-remove-block title="Take this block off"><i class="fas fa-times"></i></button></div>')
            + '</div></div>';
    }
    function entriesHtml(d) {
        if (!(d.entries || []).length) {
            return '';
        }
        return '<ul class="list-unstyled small mb-3">' + d.entries.map(function (e) {
            const when = e.start ? esc(clock(e.start)) + ' - ' + esc(clock(e.end)) : '<span class="text-body-tertiary" title="This note has no start and end - it counts as ending when it was posted">no times</span>';
            const warn = (e.overlap ? '<span class="badge rounded-pill text-bg-warning ms-1">Overlaps</span>' : '') + (e.outside ? '<span class="badge rounded-pill text-bg-warning ms-1">Outside your times</span>' : '');
            const name = e.url ? '<a href="' + esc(e.url) + '" target="_blank" rel="noopener">' + esc(e.ticket) + '</a>' : esc(e.ticket);
            return '<li class="d-flex gap-2 py-1 border-bottom align-items-center"><span class="text-nowrap font-monospace">' + when + '</span>'
                + '<span class="flex-grow-1 text-truncate">' + name + warn + '</span><span class="text-nowrap">' + hours(e.minutes) + '</span></li>';
        }).join('') + '</ul>';
    }
    function openDay(date) {
        flush();
        current = date;
        codesAtOpen = null;
        removed = new Set();
        const d = D.days[date];
        panelEl.querySelector('#timesheetDayTitle').textContent = d.long;
        panelEl.querySelector('[data-day-sub]').textContent = (d.closure ? d.closure + ' · ' : '') + (d.expected ? 'Normal day ' + hours(d.expected) + ' h' : 'Day off');
        let html = '';
        if (d.ca) {
            const bl = (d.ca.blocks || []).length ? d.ca.blocks : [{ start: '', end: '', gap: '' }];
            const timeDis = readOnly || (d.future && !(d.ca.blocks || []).length) ? ' disabled' : '';
            html += '<section class="mb-4"><h6 class="itflow-timesheet-section">Work times</h6><div data-blocks>' + bl.map((b, i) => blockRow(b, i, timeDis)).join('') + '</div>'
                + (timeDis ? '' : '<button type="button" class="btn btn-sm btn-link px-0" data-add-block><i class="fas fa-plus me-1"></i>Add another block <span class="text-body-secondary">(after a meal, or a split shift)</span></button>')
                + '<div class="d-flex justify-content-between align-items-center mt-2 small"><span class="text-body-secondary">Hours worked</span><b data-worked></b></div>'
                + '<div data-issues></div>'
                + '<div class="form-check mt-2"><input class="form-check-input" type="checkbox" data-answer="rest_missed" id="timesheetRest"' + (d.ca.answers.rest_missed ? ' checked' : '') + (readOnly || !D.own ? ' disabled' : '') + '>'
                + '<label class="form-check-label small" for="timesheetRest">I could not take a rest break this day</label></div>'
                + (!D.own && !readOnly ? '<div class="mt-3"><label class="form-label small mb-1">Why are you changing their times? <strong class="text-danger">*</strong></label>'
                    + '<div class="input-group input-group-sm"><span class="input-group-text"><i class="fas fa-fw fa-comment"></i></span><input type="text" class="form-control" data-reason maxlength="255" placeholder="They see this and are asked to acknowledge it"></div></div>' : '')
                + '</section>';
        }
        html += '<section><h6 class="itflow-timesheet-section">' + (d.ca ? 'What the time was spent on' : 'Hours') + '</h6>';
        if (d.tickets.billable || d.tickets.other) {
            html += '<a href="#" class="itflow-timesheet-auto ajax-modal" data-modal-url="modals/timesheet/timesheet_day.php?user_id=' + D.user_id + '&date=' + date + '">'
                + '<span>' + chip('#198754', 'Ticket time', d.tickets.billable + d.tickets.other) + '</span><span class="small ms-auto">The tickets <i class="fas fa-external-link-alt"></i></span></a>';
        }
        html += entriesHtml(d);
        html += '<div data-codes>' + Object.entries(d.codes).map(([id, e]) => codeRow(id, e)).join('') + '</div>';
        // Unaccounted time, beside the codes so it is plain what the day is charged with - it goes down as time is added
        if (d.auto_lost) {
            html += '<div class="itflow-timesheet-code" data-auto-lost><div class="d-flex align-items-center gap-2"><span class="itflow-timesheet-dot" style="background:#ffc107"></span>'
                + '<span class="flex-grow-1">Lost time <span class="badge rounded-pill text-bg-warning">Unaccounted</span>' + (D.lost_paid ? '' : ' <span class="badge rounded-pill bg-body-tertiary text-body border">Unpaid</span>')
                + '<span class="d-block small text-body-secondary">The part of the normal day not on ticket time or a code - it goes down as you add time</span></span>'
                + '<span class="fw-semibold text-end pe-2" data-auto-lost-hours>' + hours(d.auto_lost) + '</span></div></div>';
        }
        if (!readOnly) {
            html += '<div class="mt-2" data-add-wrap><select class="form-select select2" data-add data-placeholder="Add time to a charge code" aria-label="Add time to a charge code"></select></div>';
        }
        if (d.break_paid) {
            html += '<div class="small text-body-secondary mt-2"><i class="fas fa-coffee me-1"></i>Paid breaks, as approved: ' + hours(d.break_paid) + ' h</div>';
        }
        if (!d.ca && !d.future) {
            html += '<div class="form-check mt-3" data-rest-any><input class="form-check-input" type="checkbox" data-answer="rest_missed" id="timesheetRestAny"' + (d.rest_missed ? ' checked' : '') + (readOnly || !D.own ? ' disabled' : '') + '>'
                + '<label class="form-check-label small" for="timesheetRestAny">I could not take a rest break this day</label></div>';
        }
        body.innerHTML = html + '</section>';
        fillAdd();
        live();
        status(readOnly ? '<i class="fas fa-lock me-1"></i>Read only' : '');
        draw();
        panel.show();
    }
    function fillAdd() {
        const add = body.querySelector('[data-add]');
        if (!add) {
            return;
        }
        const have = new Set([...body.querySelectorAll('[data-code]')].map((r) => r.dataset.code));
        const options = usableCodes(current, have);
        add.innerHTML = '<option value=""></option>' + options.map(([id, c]) => '<option value="' + id + '" data-color="' + esc(c.color) + '"'
            + (c.kind === 'leave' || !c.paid ? ' data-description="' + [c.kind === 'leave' ? 'Leave' : '', c.paid ? '' : 'Unpaid'].filter(Boolean).join(' · ') + '"' : '') + '>' + esc(c.name) + '</option>').join('');
        body.querySelector('[data-add-wrap]').hidden = !options.length;
    }
    function blocks() {
        return [...body.querySelectorAll('[data-block]')].map(function (row) {
            const gap = row.querySelector('[data-gap]');
            return { start: row.querySelector('[data-block-start]').value, end: row.querySelector('[data-block-end]').value, gap: gap ? gap.value : '' };
        });
    }
    // What the day adds up to as it is typed - the server's figures take over after each save
    function live() {
        const d = D.days[current];
        let codes = 0;
        body.querySelectorAll('[data-code]').forEach(function (row) {
            const m = parse(row.querySelector('[data-hours]').value);
            const c = code(row.dataset.code);
            row.querySelector('[data-hours]').classList.toggle('is-invalid', m === null || (c.max > 0 && m > c.max));
            if (m && (!d.ca || c.kind === 'leave')) {
                codes += m;
            }
        });
        let total;
        if (d.ca) {
            const a = analyze(blocks());
            body.querySelector('[data-worked]').textContent = a.worked ? hours(a.worked, true) + ' h' : '-';
            const issues = [1, 2].map(function (n) {
                const s = a.meals[n];
                if (!s || s === 'ok') {
                    return '';
                }
                const given = d.ca.answers['meal' + n] || '';
                return '<div class="itflow-timesheet-issue mt-2"><div class="small mb-1"><i class="fas fa-exclamation-triangle me-1"></i>' + ISSUES[n][s] + '</div>'
                    + '<select class="form-select select2' + (given ? '' : ' is-invalid') + '" data-answer="meal' + n + '" data-placeholder="Why? - choose" aria-label="Why"' + (readOnly || !D.own ? ' disabled' : '') + '>'
                    + '<option value=""></option>' + Object.entries(D.answers).map(([v, l]) => '<option value="' + v + '"' + (v === given ? ' selected' : '') + '>' + esc(l) + '</option>').join('') + '</select></div>';
            }).join('');
            // Drawn again only when they change - one being answered isn't swapped out from under the picker
            const issuesEl = body.querySelector('[data-issues]');
            if (issuesEl.dataset.drawn !== issues) {
                issuesEl.innerHTML = issues;
                issuesEl.dataset.drawn = issues;
            }
            total = a.worked + codes;
        } else {
            total = d.tickets.billable + d.tickets.other + codes + d.break_paid;
        }
        const lostRow = body.querySelector('[data-auto-lost]');
        if (lostRow) {
            codesAtOpen = codesAtOpen === null ? codes : codesAtOpen;
            const lost = Math.max(0, d.auto_lost - Math.max(0, codes - codesAtOpen));
            lostRow.querySelector('[data-auto-lost-hours]').textContent = hours(lost);
            lostRow.hidden = !lost;
            total += lost;
        }
        panelEl.querySelector('[data-day-total]').textContent = hours(total, true) + ' h';
    }
    function status(html, tone) {
        const el = panelEl.querySelector('[data-day-status]');
        el.innerHTML = html;
        el.className = 'small me-auto ' + (tone === 'error' ? 'text-danger' : 'text-body-secondary');
    }
    function topStatus(html) {
        savedEl.innerHTML = html;
    }

    // ---------- saving ----------
    function changed() {
        if (readOnly || !current) {
            return;
        }
        live();
        clearTimeout(timer);
        topStatus('<i class="fas fa-circle-notch fa-spin me-1"></i>Saving...');
        status('Saving...');
        timer = setTimeout(save, 800);
    }
    // What would stop the day saving, worked out here first - '' when nothing
    function problem() {
        const bad = body.querySelector('[data-hours].is-invalid');
        if (bad) {
            const c = code(bad.closest('[data-code]').dataset.code);
            return 'Type hours as e.g. 7.5 or 7:30' + (c.max ? ' (at most ' + hours(c.max) + ' a day)' : '');
        }
        const note = [...body.querySelectorAll('[data-code]')].find(function (row) {
            return code(row.dataset.code).note && parse(row.querySelector('[data-hours]').value) > 0 && !row.querySelector('[data-note]').value.trim();
        });
        if (note) {
            return code(note.dataset.code).name + ' needs a note';
        }
        const bl = D.days[current].ca ? blocks() : [];
        const error = read(bl).error;
        if (error) {
            return error;
        }
        const reason = body.querySelector('[data-reason]');
        const filled = (list) => JSON.stringify(list.filter((b) => b.start || b.end).map((b, i) => [b.start, b.end, i ? (b.gap === 'off' ? 'off' : 'meal') : '']));
        if (reason && !reason.value.trim() && filled(bl) !== filled(D.days[current].ca.blocks || [])) {
            return 'Say why you are changing their times';
        }
        return '';
    }
    function refresh(r) {
        document.getElementById('timesheetSummary').innerHTML = r.summary;
        document.getElementById('timesheetLeave').innerHTML = r.leave;
        if (D.ca) {
            document.getElementById('timesheetChanges').innerHTML = r.changes;
            D.problems = r.problems;
            const list = document.querySelector('[data-timesheet-ca-problems]');
            if (list) {
                list.innerHTML = problemsHtml();
            }
        }
    }
    function save() {
        clearTimeout(timer);
        timer = null;
        if (!current) {
            return Promise.resolve();
        }
        if (saving) {
            again = true;
            return saving;
        }
        const why = problem();
        if (why) {
            status('<i class="fas fa-exclamation-circle me-1"></i>' + esc(why) + ' - not saved yet', 'error');
            topStatus('<i class="fas fa-exclamation-circle text-danger me-1"></i>Not saved - ' + esc(why));
            return Promise.resolve();
        }
        const date = current;
        const form = new URLSearchParams();
        form.append('timesheet_save_day', '1');
        form.append('csrf_token', D.csrf);
        form.append('user_id', D.user_id);
        form.append('start', D.start);
        form.append('date', date);
        if (D.days[date].ca) {
            blocks().forEach(function (b, i) {
                form.append('blocks[' + i + '][start]', b.start);
                form.append('blocks[' + i + '][end]', b.end);
                form.append('blocks[' + i + '][gap]', b.gap);
            });
            body.querySelectorAll('[data-answer]').forEach(function (el) {
                form.append('answers[' + el.dataset.answer + ']', el.type === 'checkbox' ? (el.checked ? '1' : '') : el.value);
            });
            const reason = body.querySelector('[data-reason]');
            if (reason) {
                form.append('reason', reason.value);
            }
        } else {
            const rest = body.querySelector('[data-rest-any] [data-answer]');
            if (rest && !rest.disabled) {
                form.append('answers[rest_missed]', rest.checked ? '1' : '');
            }
        }
        body.querySelectorAll('[data-code]').forEach(function (row) {
            form.append('cells[' + row.dataset.code + ']', row.querySelector('[data-hours]').value);
            form.append('notes[' + row.dataset.code + ']', row.querySelector('[data-note]').value);
        });
        removed.forEach((id) => form.append('cells[' + id + ']', ''));
        saving = new Promise(function (resolve) {
            itflowPost('ajax.php', form, function (text) {
                let r;
                try {
                    r = JSON.parse(text);
                } catch (e) {
                    r = { error: 'Could not save - reload the page' };
                }
                if (r.error) {
                    status('<i class="fas fa-exclamation-circle me-1"></i>' + esc(r.error), 'error');
                    topStatus('<i class="fas fa-exclamation-circle text-danger me-1"></i>Not saved');
                    resolve();
                    return;
                }
                if (r.day) {
                    D.days[date] = r.day;
                }
                removed = new Set();
                refresh(r);
                draw();
                const at = new Date().toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
                if (r.ok) {
                    status('<i class="fas fa-check-circle text-success me-1"></i>Saved ' + at);
                    topStatus('<i class="fas fa-check-circle text-success me-1"></i>All changes saved');
                    if (current === date && D.days[date].ca) {
                        live();
                    }
                } else {
                    status('<i class="fas fa-exclamation-circle me-1"></i>' + esc(r.message), 'error');
                    topStatus('<i class="fas fa-exclamation-circle text-danger me-1"></i>Not saved - ' + esc(r.message));
                }
                resolve();
            }, function () {
                status('<i class="fas fa-exclamation-circle me-1"></i>Could not save - check your connection', 'error');
                topStatus('<i class="fas fa-exclamation-circle text-danger me-1"></i>Not saved');
                resolve();
            });
        }).then(function () {
            saving = null;
            if (again) {
                again = false;
                return save();
            }
        });
        return saving;
    }
    // Save now what is waiting - before leaving a day or submitting
    function flush() {
        return timer ? save() : (saving || Promise.resolve());
    }
    function problemsHtml() {
        if (!D.problems.length) {
            return '';
        }
        return '<div class="alert alert-warning small"><strong>Before you can submit:</strong><ul class="mb-0">' + D.problems.map((p) => '<li>' + esc(p) + '</li>').join('') + '</ul></div>';
    }

    // ---------- events ----------
    weeksEl.addEventListener('click', function (e) {
        const b = e.target.closest('[data-week]');
        if (b) {
            week = +b.dataset.week;
            draw();
        }
    });
    daysEl.addEventListener('click', function (e) {
        const row = e.target.closest('[data-date]');
        if (row) {
            openDay(row.dataset.date);
        }
    });
    panelEl.querySelectorAll('[data-day-step]').forEach(function (b) {
        b.addEventListener('click', function () {
            const all = D.weeks.flat();
            const i = all.indexOf(current) + +b.dataset.dayStep;
            if (i >= 0 && i < all.length) {
                week = D.weeks.findIndex((w) => w.includes(all[i]));
                openDay(all[i]);
            }
        });
    });
    panelEl.addEventListener('hide.bs.offcanvas', flush);
    panelEl.addEventListener('hidden.bs.offcanvas', function () {
        current = null;
        draw();
    });
    body.addEventListener('input', function (e) {
        if (e.target.matches('[data-hours], [data-note], [data-block-start], [data-block-end], [data-reason]')) {
            changed();
        }
    });
    body.addEventListener('change', function (e) {
        if (e.target.matches('[data-gap]')) {
            changed();
        }
        if (e.target.matches('[data-answer]')) {
            if (e.target.dataset.answer !== 'rest_missed') {
                D.days[current].ca.answers[e.target.dataset.answer] = e.target.value;
                e.target.classList.toggle('is-invalid', e.target.value === '');
            }
            changed();
        }
        if (e.target.matches('[data-add]') && e.target.value) {
            const id = e.target.value;
            removed.delete(id);
            body.querySelector('[data-codes]').insertAdjacentHTML('beforeend', codeRow(id, { m: 0, note: '' }));
            body.querySelector('[data-code="' + id + '"] [data-hours]').focus();
            fillAdd();
        }
    });
    body.addEventListener('click', function (e) {
        if (e.target.closest('[data-remove]')) {
            const row = e.target.closest('[data-code]');
            removed.add(row.dataset.code);
            row.remove();
            fillAdd();
            changed();
        }
        if (e.target.closest('[data-note-toggle]')) {
            const note = e.target.closest('[data-code]').querySelector('[data-note]');
            note.hidden = false;
            note.focus();
        }
        if (e.target.closest('[data-add-block]')) {
            const list = body.querySelector('[data-blocks]');
            if (list.children.length < D.max_blocks) {
                list.insertAdjacentHTML('beforeend', blockRow({ start: '', end: '', gap: 'meal' }, list.children.length, ''));
                list.lastElementChild.querySelector('[data-block-start]').focus();
            }
        }
        if (e.target.closest('[data-remove-block]')) {
            const list = body.querySelector('[data-blocks]');
            const row = e.target.closest('[data-block]');
            if (list.children.length > 1) {
                row.remove();
                // The first block has no gap before it
                const gap = list.firstElementChild.querySelector('[data-gap]');
                if (gap) {
                    gap.closest('.d-flex').remove();
                }
            } else {
                row.querySelectorAll('input').forEach((input) => { input.value = ''; });
            }
            changed();
        }
    });
    window.addEventListener('beforeunload', function (e) {
        if (timer || saving) {
            flush();
            e.preventDefault();
            e.returnValue = '';
        }
    });
    const person = document.querySelector('[data-timesheet-person]');
    if (person) {
        person.addEventListener('change', function () {
            location.href = person.value;
        });
    }

    // Submitting: the last save first, then on California rules the signing window
    const form = document.getElementById('timesheetForm');
    const sign = document.getElementById('timesheetSign');
    form.addEventListener('submit', function (e) {
        const by = e.submitter;
        if (!by || !by.matches('[data-timesheet-submit]') || form.dataset.ready === '1') {
            return;
        }
        e.preventDefault();
        flush().then(function () {
            if (sign) {
                const list = sign.querySelector('[data-timesheet-ca-problems]');
                if (list) {
                    list.innerHTML = problemsHtml();
                }
                bootstrap.Modal.getOrCreateInstance(sign).show();
            } else {
                // Sent from the next task - the form ignores a submit asked for while its first is still being handled
                form.dataset.ready = '1';
                setTimeout(function () {
                    form.requestSubmit(by);
                });
            }
        });
    });

    draw();
})();
