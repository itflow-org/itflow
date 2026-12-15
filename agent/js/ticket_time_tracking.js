/*
 * A ticket's timer, on its page (agent/ticket.php), kept in this browser's localStorage so it
 * runs on while you're elsewhere (the top bar's timers, js/ticket_timers.js, read the same keys).
 * With Start the timer on opening a ticket on, it starts by itself when you open the ticket.
 * Sending a reply or note puts the time on it and stops the timer: the page comes back with it
 * stopped, and stays so - reloading, or anything else done on the ticket - until you press play or
 * come to the ticket again from elsewhere, which starts a new one. Choosing On Hold, Resolved or
 * Closed for after the reply pauses it.
 *
 * One timer counts at a time (js/ticket_timers.js, started()): play here pauses any other, and
 * opening the ticket doesn't start this one while another counts - it says which, for play to
 * switch. While it counts the tab's title starts with its time, and once it has counted long
 * enough to have been left on, it says since when. Paused or started from another tab or the top
 * bar, this page follows. The time boxes take 1:15 or 1.5 hours, and 90 minutes, as well.
 */
(function() {
    document.addEventListener("DOMContentLoaded", function() {
        var timerInterval = null;
        var ticketID = getCurrentTicketID();
        var elapsedSecs = getElapsedSeconds();

        function getCurrentTicketID() {
            const urlParams = new URLSearchParams(window.location.search);
            return urlParams.get('ticket_id');
        }

        function getLocalStorageKey(suffix) {
            return ticketID + "-" + suffix;
        }

        // The top bar's timers (js/ticket_timers.js) - absent where there is no top bar
        var timers = window.itflowTicketTimers || null;

        function getElapsedSeconds() {
            let storedStartTime = parseInt(localStorage.getItem(getLocalStorageKey("startTime")) || "0");
            let pausedTime = parseInt(localStorage.getItem(getLocalStorageKey("pausedTime")) || "0");
            if (!storedStartTime) return pausedTime;
            let timeSinceStart = Math.floor((Date.now() - storedStartTime) / 1000);
            return pausedTime + timeSinceStart;
        }

        function pad(val) {
            return val < 10 ? "0" + val : val;
        }

        function displayTime() {

            // Show hrs, mins, sec input placeholders if auto-start is off
            if (elapsedSecs === 0) {
                document.getElementById("hours").value = "";
                document.getElementById("minutes").value = "";
                document.getElementById("seconds").value = "";
                return;
            }

            let totalSeconds = elapsedSecs;
            let hours = Math.floor(totalSeconds / 3600);
            totalSeconds %= 3600;
            let minutes = Math.floor(totalSeconds / 60);
            let seconds = totalSeconds % 60;

            let hoursEl = document.getElementById("hours");
            let minutesEl = document.getElementById("minutes");
            let secondsEl = document.getElementById("seconds");

            if (hoursEl && minutesEl && secondsEl) {
                hoursEl.value = pad(hours);
                minutesEl.value = pad(minutes);
                secondsEl.value = pad(seconds);
            } else {
                console.warn("Timer input elements not found");
            }
        }

        function countTime() {
            elapsedSecs = getElapsedSeconds();
            displayTime();
            showRunning();
        }

        /* While it counts: its time first in the tab's title, and since when once that's long - both gone once it stops */
        function showRunning() {
            var counting = timerInterval !== null;
            var base = document.title.replace(/^▶ \d+:\d{2} · /, "");
            var title = counting ? "▶ " + Math.floor(elapsedSecs / 3600) + ":" + pad(Math.floor((elapsedSecs % 3600) / 60)) + " · " + base : base;
            if (document.title !== title) {
                document.title = title;
            }
            var since = counting && timers ? timers.longSince(ticketID) : "";
            var hint = document.querySelector("[data-timer-long]");
            if (hint) {
                hint.hidden = !since;
                hint.querySelector("[data-timer-long-text]").textContent = since ? "Counting since " + since + " - was it left running?" : "";
            }
            var group = document.querySelector(".ticket-time-worked");
            if (group) {
                group.classList.toggle("is-long", !!since);
            }
        }

        // Another timer counts, so opening this ticket didn't start this one - play switches to it
        function showElsewhere(show) {
            var hint = document.querySelector("[data-timer-elsewhere]");
            if (!hint) {
                return;
            }
            if (!show) {
                hint.hidden = true;
                return;
            }
            timers.name(timers.running(ticketID)[0], function (name) {
                hint.querySelector("[data-timer-elsewhere-text]").textContent = name + " is counting - press play to switch to this ticket";
                hint.hidden = false;
            });
        }

        // Sent a reply or note here - the timer stays stopped while the page comes back from this ticket
        function repliedKey() {
            return "ticket-timer-replied-" + ticketID;
        }

        function forgetReplied() {
            try {
                sessionStorage.removeItem(repliedKey());
            } catch (e) {}
            let hint = document.querySelector("[data-timer-replied]");
            if (hint) hint.hidden = true;
        }

        /*
         * Whether this page is the ticket coming back after your reply - from its own form, a reload,
         * or another change made on it. Arriving from anywhere else forgets the reply, so the timer
         * starts again as it does on opening a ticket.
         */
        function cameBackAfterReply() {
            let at = 0;
            try {
                at = parseInt(sessionStorage.getItem(repliedKey()) || "0", 10);
            } catch (e) {
                return false;
            }
            if (!at) {
                return false;
            }
            let fromHere = false;
            try {
                let from = new URL(document.referrer);
                fromHere = from.origin === window.location.origin && from.pathname === window.location.pathname && from.searchParams.get("ticket_id") === String(ticketID);
            } catch (e) {}
            if (!fromHere) {
                forgetReplied();
            }
            return fromHere;
        }

        // Started by play or on opening the ticket (fresh), or carrying on with one already counting
        function startTimer(fresh) {
            forgetReplied();
            showElsewhere(false);
            if (!localStorage.getItem(getLocalStorageKey("startTime"))) {
                localStorage.setItem(getLocalStorageKey("startTime"), Date.now().toString());
            }
            timerInterval = setInterval(countTime, 1000);
            let btn = document.getElementById("startStopTimer");
            if (btn) btn.innerHTML = "<i class='fas fa-pause'></i>";
            localStorage.setItem("ticket-timer-running-" + ticketID, "true");
            if (fresh && timers) {
                timers.started(ticketID);
            }
            showRunning();
        }

        function pauseTimer() {
            if (timerInterval) {
                clearInterval(timerInterval);
                timerInterval = null;
            }
            let currentElapsed = getElapsedSeconds();
            localStorage.setItem(getLocalStorageKey("pausedTime"), currentElapsed.toString());
            localStorage.removeItem(getLocalStorageKey("startTime"));
            let btn = document.getElementById("startStopTimer");
            if (btn) btn.innerHTML = "<i class='fas fa-play'></i>";
            localStorage.setItem("ticket-timer-running-" + ticketID, "false");
            showRunning();
        }

        function clearTimeStorage() {
            localStorage.removeItem(getLocalStorageKey("startTime"));
            localStorage.removeItem(getLocalStorageKey("pausedTime"));
            localStorage.removeItem("ticket-timer-running-" + ticketID);
        }

        function resetTimer() {
            itflowConfirm({ title: 'Reset the timer?', text: 'The time on it goes back to zero.', button: 'Reset', danger: true }).then(function (confirmed) {
                if (!confirmed) {
                    return;
                }
                clearInterval(timerInterval);
                timerInterval = null;
                elapsedSecs = 0;
                clearTimeStorage();
                displayTime();
                let btn = document.getElementById("startStopTimer");
                if (btn) btn.innerHTML = "<i class='fas fa-play'></i>";
                localStorage.setItem("ticket-timer-running-" + ticketID, "false");
                showRunning();
            });
        }

        function forceResetTimer() {
            clearInterval(timerInterval);
            timerInterval = null;
            elapsedSecs = 0;
            clearTimeStorage();
            displayTime();
            let btn = document.getElementById("startStopTimer");
            if (btn) btn.innerHTML = "<i class='fas fa-play'></i>";
            showRunning();
        }

        function handleInputFocus() {
            pauseTimer();
            let hint = document.querySelector("[data-timer-replied]");
            if (hint) hint.hidden = true;
        }

        /*
         * A box's typing in seconds: 1:15 or 1:15:30 in any box is the whole time; otherwise a number
         * of the box's own unit, a part of one too - 1.5 (or 1,5) hours, 90 minutes
         */
        function typedSeconds(id, unit) {
            let text = (document.getElementById(id)?.value || "").trim().replace(",", ".");
            let clock = /^(\d+):(\d{1,2})(?::(\d{1,2}))?$/.exec(text);
            if (clock) {
                return { whole: parseInt(clock[1], 10) * 3600 + parseInt(clock[2], 10) * 60 + parseInt(clock[3] || "0", 10) };
            }
            let number = parseFloat(text);
            return { part: isNaN(number) || number < 0 ? 0 : Math.round(number * unit) };
        }

        function updateTimeFromInput() {
            let whole = null;
            let parts = 0;
            [["hours", 3600], ["minutes", 60], ["seconds", 1]].forEach(function (box) {
                let typed = typedSeconds(box[0], box[1]);
                if (typed.whole !== undefined && whole === null) {
                    whole = typed.whole;
                }
                parts += typed.part || 0;
            });
            elapsedSecs = whole !== null ? whole : parts;
            // Shown back as hours, minutes and seconds - 01:30:00 for 90 minutes - and said to what follows
            // the boxes (agent/js/ticket_work_times.js), which read them as they were typed
            displayTime();

            if (!timerInterval) {
                localStorage.setItem(getLocalStorageKey("pausedTime"), elapsedSecs.toString());
            } else {
                const newStartTime = Date.now() - (elapsedSecs * 1000);
                localStorage.setItem(getLocalStorageKey("startTime"), newStartTime.toString());
                localStorage.removeItem(getLocalStorageKey("pausedTime"));
            }
            document.getElementById("hours")?.dispatchEvent(new Event("input", { bubbles: true }));
        }

        // Update on tab visibility change to handle background sleep
        document.addEventListener('visibilitychange', function() {
            if (!document.hidden) {
                elapsedSecs = getElapsedSeconds();
                displayTime();
            }
        });

        // Started, paused, changed or thrown away in another tab or from the top bar - this page follows
        window.addEventListener("storage", function (e) {
            if (e.key && e.key !== getLocalStorageKey("startTime") && e.key !== getLocalStorageKey("pausedTime")) {
                return;
            }
            let counting = !!localStorage.getItem(getLocalStorageKey("startTime"));
            let btn = document.getElementById("startStopTimer");
            if (counting && timerInterval === null) {
                showElsewhere(false);
                timerInterval = setInterval(countTime, 1000);
                if (btn) btn.innerHTML = "<i class='fas fa-pause'></i>";
            } else if (!counting && timerInterval !== null) {
                clearInterval(timerInterval);
                timerInterval = null;
                if (btn) btn.innerHTML = "<i class='fas fa-play'></i>";
            }
            countTime();
        });

        // Attach input listeners with null checks
        const hoursEl = document.getElementById("hours");
        if (hoursEl) {
            hoursEl.addEventListener('change', updateTimeFromInput);
            hoursEl.addEventListener('focus', handleInputFocus);
        }

        const minutesEl = document.getElementById("minutes");
        if (minutesEl) {
            minutesEl.addEventListener('change', updateTimeFromInput);
            minutesEl.addEventListener('focus', handleInputFocus);
        }

        const secondsEl = document.getElementById("seconds");
        if (secondsEl) {
            secondsEl.addEventListener('change', updateTimeFromInput);
            secondsEl.addEventListener('focus', handleInputFocus);
        }

        const startStopBtn = document.getElementById("startStopTimer");
        if (startStopBtn) {
            startStopBtn.addEventListener('click', function() {
                if (timerInterval === null) {
                    startTimer(true);
                } else {
                    pauseTimer();
                }
            });
        }

        const resetBtn = document.getElementById("resetTimer");
        if (resetBtn) {
            resetBtn.addEventListener('click', function() {
                resetTimer();
            });
        }

        // Reset once the reply actually goes - not on a click of Send that is held back (the
        // composer shut, or a canned response's [word] still to fill in), which lost the time
        const addReplyBtn = document.getElementById("ticket_add_reply");
        if (addReplyBtn && addReplyBtn.form) {
            // Sent with Enter from a time box, it hasn't been read yet - first, before anything takes the form's time
            addReplyBtn.form.addEventListener('submit', function() {
                if (["hours", "minutes", "seconds"].indexOf(document.activeElement?.id) !== -1) {
                    updateTimeFromInput();
                }
            }, true);
            addReplyBtn.form.addEventListener('submit', function(e) {
                setTimeout(function() {
                    // Held back, unless that was to send it in the background (agent/js/ticket_live.js)
                    if (!e.defaultPrevented || e.itflowLiveSent) {
                        forceResetTimer();
                        // ... and it stays stopped when the page comes back, rather than starting again
                        try {
                            sessionStorage.setItem(repliedKey(), Date.now().toString());
                        } catch (err) {}
                    }
                }, 0);
            });
            // Sent without the page loading again (agent/js/ticket_live.js) - said there and then
            addReplyBtn.form.addEventListener('ticket:reply-sent', function() {
                let hint = document.querySelector("[data-timer-replied]");
                if (hint) hint.hidden = false;
            });
        }

        const closeBtn = document.getElementById("ticket_close");
        if (closeBtn) {
            closeBtn.addEventListener('click', function() {
                setTimeout(clearTimeStorage, 100);
            });
        }

        // Final initialization logic
        try {
            displayTime();

            // No time on it - a pausedTime of 0 left by an older version counts as none
            if (!localStorage.getItem(getLocalStorageKey("startTime")) && !(parseInt(localStorage.getItem(getLocalStorageKey("pausedTime")) || "0", 10) > 0)) {
                let autoStart = typeof ticketAutoStart !== "undefined" && ticketAutoStart === 1;
                if (autoStart && cameBackAfterReply()) {
                    // Stopped with the reply just sent - press play to time more
                    let hint = document.querySelector("[data-timer-replied]");
                    if (hint) hint.hidden = false;
                } else if (autoStart && timers && timers.running(ticketID).length) {
                    // Another timer counts - this one waits for play
                    showElsewhere(true);
                } else if (autoStart) {
                    startTimer(true);
                }
                localStorage.removeItem(getLocalStorageKey("pausedTime"));
            } else if (localStorage.getItem(getLocalStorageKey("startTime"))) {
                startTimer();
            }

        } catch (error) {
            console.error("There was an issue initializing the timer:", error);
        }
    });
})();
