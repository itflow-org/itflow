/*
 * When a note's time was worked - the date, start and end under Time worked
 * in the reply box (agent/ticket.php; functions/ticket.php keeps them).
 *
 * Until they are typed they follow the timer (agent/js/ticket_time_tracking.js,
 * which writes #hours / #minutes / #seconds): the work ends now and started the
 * time worked ago. Typing a time pauses the timer and sets the time worked from
 * the start and end; changing the time worked after that moves the start, and
 * the end stays. "Use the timer" goes back to following it.
 *
 * The times are company time: "now" is the server's clock as the page was
 * drawn (#workTimes data-now), moved on by this browser's, so an agent whose
 * computer is in another time zone still gets the company's.
 *
 * A note with time worked needs a date, start and end that make sense to go -
 * checked as the form is sent, before the timer resets. Its start and end are
 * under a day apart (functions/ticket.php keeps the length between them), so a
 * day or more on the timer - one left running - has to be typed first.
 *
 * Until they're clicked, or something is wrong with them, they're said in one
 * line - "Today, 2:05 - 2:30 PM" - in place of the three boxes.
 */
document.addEventListener('DOMContentLoaded', function () {
    'use strict';

    const box = document.getElementById('workTimes');
    const h = document.getElementById('hours');
    const m = document.getElementById('minutes');
    const s = document.getElementById('seconds');
    const date = document.getElementById('work_date');
    const start = document.getElementById('work_start');
    const end = document.getElementById('work_end');
    const form = box ? box.closest('form') : null;
    if (!box || !h || !m || !date || !start || !end || !form) {
        return;
    }
    const mode = form.querySelector('[data-work-times-mode]');
    const problemLine = form.querySelector('[data-work-times-problem]');
    const when = form.querySelector('[data-work-when]');
    const whenText = form.querySelector('[data-work-when-text]');
    const whenEdit = form.querySelector('[data-work-when-edit]');

    // Company time: the page's clock, moved on by this browser's
    const drawn = Date.parse(box.dataset.now || '');
    const shift = isNaN(drawn) ? 0 : drawn - Date.now();
    const now = () => new Date(Date.now() + shift);

    let typed = false; // the agent set the times themselves

    const pad = (n) => String(n).padStart(2, '0');
    const ymd = (d) => d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
    const hm = (d) => pad(d.getHours()) + ':' + pad(d.getMinutes());

    // 14:05 as 2:05 PM
    function clock(value) {
        const [hours, minutes] = value.split(':').map(Number);
        return (hours % 12 || 12) + ':' + pad(minutes) + ' ' + (hours < 12 ? 'AM' : 'PM');
    }

    // The one line - the day, and from when to when once there is time worked; today's times go without the day
    function sayWhen() {
        if (!whenText) {
            return;
        }
        const today = now();
        const yesterday = now();
        yesterday.setDate(yesterday.getDate() - 1);
        let text = '';
        if (date.value === ymd(today)) {
            text = start.value && end.value ? '' : 'Today';
        } else if (date.value === ymd(yesterday)) {
            text = 'Yesterday';
        } else if (date.value) {
            text = new Date(date.value + 'T00:00').toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' });
        }
        if (start.value && end.value) {
            const from = clock(start.value);
            const to = clock(end.value);
            // One AM or PM when they're both the same
            text += (text ? ', ' : '') + (from.slice(-2) === to.slice(-2) ? from.slice(0, -3) : from) + ' - ' + to;
        }
        whenText.textContent = text || 'Not set';
    }

    // The three boxes in place of the line - clicked, or something to fix in them; the line again once it follows the timer
    function openWhen() {
        if (when && whenEdit) {
            when.hidden = true;
            whenEdit.hidden = false;
        }
    }

    function closeWhen() {
        if (when && whenEdit) {
            whenEdit.hidden = true;
            when.hidden = false;
        }
        sayWhen();
    }

    if (when) {
        when.addEventListener('click', function () {
            openWhen();
            start.focus();
        });
    }

    function worked() {
        return (parseInt(h.value, 10) || 0) * 3600 + (parseInt(m.value, 10) || 0) * 60 + (s ? parseInt(s.value, 10) || 0 : 0);
    }

    // The typed start to end in seconds - an end before the start runs past midnight - or null
    function typedLength() {
        if (!date.value || !start.value || !end.value) {
            return null;
        }
        const from = new Date(date.value + 'T' + start.value);
        const to = new Date(date.value + 'T' + end.value);
        if (to <= from) {
            // The next day by the calendar - adding a day's seconds is an hour out on the nights the clocks change
            to.setDate(to.getDate() + 1);
        }
        const secs = (to - from) / 1000;
        return secs > 0 && secs < 86400 ? secs : null;
    }

    function setWorked(secs) {
        h.value = pad(Math.floor(secs / 3600));
        m.value = pad(Math.floor((secs % 3600) / 60));
        if (s) {
            s.value = '00';
        }
        // The timer takes the new length from its fields
        [h, m, s].forEach((el) => el && el.dispatchEvent(new Event('change', { bubbles: true })));
    }

    function pauseTimer() {
        const button = document.getElementById('startStopTimer');
        if (button && button.querySelector('.fa-pause')) {
            button.click();
        }
    }

    // Following the timer: ends now, started the time worked ago
    function follow() {
        if (typed) {
            return;
        }
        const secs = worked();
        const to = now();
        if (!secs) {
            date.value = ymd(to);
            start.value = '';
            end.value = '';
        } else {
            // At least a minute, so a few seconds on the timer still has a start before its end
            const from = new Date(to.getTime() - Math.max(1, Math.round(secs / 60)) * 60000);
            date.value = ymd(from);
            start.value = hm(from);
            end.value = hm(to);
        }
        sayWhen();
    }

    function showMode() {
        mode.textContent = '';
        if (typed) {
            mode.append('Typed by you · ');
            const back = document.createElement('a');
            back.href = '#';
            back.textContent = 'use the timer';
            back.addEventListener('click', function (e) {
                e.preventDefault();
                typed = false;
                showMode();
                follow();
                showProblem('');
                closeWhen();
            });
            mode.append(back);
        }
    }

    function problem() {
        if (!worked()) {
            return '';
        }
        if (!date.value || !start.value || !end.value) {
            return 'Add the date and the start and end of this work.';
        }
        if (typedLength() === null) {
            return 'The end has to be after the start, within a day.';
        }
        return '';
    }

    function showProblem(text) {
        problemLine.textContent = text;
        problemLine.hidden = !text;
        if (text) {
            openWhen();
        }
        [date, start, end].forEach((el) => el.classList.toggle('is-invalid', !!text && !el.value));
    }

    [date, start, end].forEach(function (el) {
        el.addEventListener('input', function () {
            if (!typed) {
                typed = true;
                pauseTimer();
                showMode();
            }
            const secs = typedLength();
            if (secs !== null) {
                setWorked(secs);
            }
            showProblem('');
            sayWhen();
        });
    });

    // A new time worked once the times are typed: the end stays, the start moves
    [h, m, s].forEach(function (el) {
        if (!el) {
            return;
        }
        el.addEventListener('input', function () {
            [h, m, s].forEach((box) => box && box.classList.remove('is-invalid'));
            if (typed && date.value && end.value) {
                const to = new Date(date.value + 'T' + end.value);
                const from = new Date(to.getTime() - Math.round(worked() / 60) * 60000);
                date.value = ymd(from);
                start.value = hm(from);
                sayWhen();
            } else {
                follow();
            }
            showProblem('');
        });
    });

    // First, as the form goes - before the timer resets, which it does only for a reply that went
    form.addEventListener('submit', function (e) {
        if (worked() >= 86400) {
            e.preventDefault();
            e.stopImmediatePropagation();
            problemLine.textContent = 'Over a day is on the timer - type the time you worked, as one note holds less than a day.';
            problemLine.hidden = false;
            [h, m, s].forEach((box) => box && box.classList.add('is-invalid'));
            h.focus();
            return;
        }
        follow();
        const why = problem();
        if (why) {
            e.preventDefault();
            e.stopImmediatePropagation();
            showProblem(why);
            (date.value ? start : date).focus();
        }
    }, true);

    // Sent without the page loading again (agent/js/ticket_live.js) - the next one follows the timer again
    form.addEventListener('ticket:reply-sent', function () {
        typed = false;
        showMode();
        follow();
        showProblem('');
        closeWhen();
    });

    showMode();
    follow();
    // The timer writes its fields without events - follow it while it runs, and the clock
    setInterval(follow, 5000);
});
