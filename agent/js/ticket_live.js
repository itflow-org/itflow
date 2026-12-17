/*
 * The ticket page as an app (agent/ticket.php): what is done on it is done in the background, and the page drawn again in
 * place rather than loaded again - it stays where it was scrolled to, on the tab it was on, with the reply box as it was.
 *
 * - A link to post.php - a task ticked, a reply pinned, something unlinked, Reopen, Undo on a message - after its "Are you
 *   sure?" when it has one
 * - A form posted to post.php - a window opened from the page (Edit Ticket, Add CC, Log a Trip...), the subject, the reply box
 * - window.itflowLive.refresh() - for a change made from script: a picker (js/quick_pick.js, js/link_picker.js)
 *
 * Asked with X-ITFlow-Live, redirect() answers {redirect} instead of sending the browser on (functions/request.php). Back to
 * this ticket, the page is fetched and its data-live parts - the header, the request and what's pinned, the work tabs, the
 * side - put in place of the ones here, with the message it would have shown. Anywhere else (a merged ticket, a new invoice,
 * the list after Delete) is gone to. A file comes down as a download; anything else, or no connection, the old way.
 *
 * The reply box is not drawn again - what is typed in it stays. After a reply has gone it is emptied for the next one
 * (ticket:reply-sent on its form, which its scripts reset on), and while nothing is picked in it, what it offers follows the
 * ticket: who it can email, the statuses, the canned responses. Reopening brings it back, so that one loads the page.
 *
 * ticket:before-refresh and ticket:refreshed on the document let the page's own script keep its tabs and fold what came in.
 */
(function () {
    'use strict';

    var layout = document.querySelector('.ticket-layout');
    var idField = document.getElementById('ticket_id');
    if (!layout || !idField || !window.fetch || !window.DOMParser) {
        return;
    }
    var ticketId = idField.value;
    var TOAST_KEY = 'itflow-live-toast';

    function url(href, base) {
        try {
            return new URL(href, base || location.href);
        } catch (e) {
            return null;
        }
    }

    function isThisTicket(href, base) {
        var u = url(href, base);
        return !!u && u.origin === location.origin && u.pathname === location.pathname && u.searchParams.get('ticket_id') === ticketId;
    }

    function isAction(href) {
        var u = url(href);
        return !!u && u.origin === location.origin && /\/agent\/post\.php$/.test(u.pathname);
    }

    // ---- Working - a thin line along the top of the screen

    var bar = document.createElement('div');
    bar.className = 'itflow-live-bar';
    bar.hidden = true;
    document.body.appendChild(bar);
    var busy = 0;
    function working(on) {
        busy = Math.max(0, busy + (on ? 1 : -1));
        bar.hidden = busy === 0;
    }

    // ---- The message the page would have shown

    function showToast(box) {
        var old = document.getElementById('itflowFlashToast');
        if (old) {
            (old.closest('.toast-container') || old).remove();
        }
        document.body.appendChild(box);
        var toast = box.querySelector('#itflowFlashToast') || box;
        toast.addEventListener('click', function (e) {
            var undo = e.target.closest('[data-undo]');
            if (undo) {
                return;
            }
            if (toast.classList.contains('itflow-toast-undo') && !e.target.closest('.btn-close')) {
                return;
            }
            box.remove();
        });
        toast.addEventListener('animationend', function (e) {
            if (e.animationName === 'itflow-toast-out') {
                box.remove();
            }
        });
    }

    function freshToast(fresh) {
        var toast = fresh.getElementById('itflowFlashToast');
        if (!toast) {
            return null;
        }
        var box = document.importNode(toast.closest('.toast-container') || toast, true);
        box.querySelectorAll('script').forEach(function (script) {
            script.remove();
        });
        return box;
    }

    // Shown once the page has loaded again, for a change that loads it (reopening)
    try {
        var kept = sessionStorage.getItem(TOAST_KEY);
        if (kept) {
            sessionStorage.removeItem(TOAST_KEY);
            var holder = document.createElement('div');
            holder.innerHTML = kept;
            if (holder.firstElementChild && !document.getElementById('itflowFlashToast')) {
                showToast(holder.firstElementChild);
            }
        }
    } catch (e) {}

    function reloadWith(fresh) {
        var box = freshToast(fresh);
        try {
            if (box) {
                sessionStorage.setItem(TOAST_KEY, box.outerHTML);
            }
        } catch (e) {}
        location.reload();
    }

    // ---- The reply box, kept - what it offers follows the ticket while nothing is picked in it

    function composerIdle() {
        var form = document.getElementById('ticketReplyForm');
        return !!form && !form.querySelector('input[name="public_reply_type"]:checked');
    }

    function copyInner(fresh, selector) {
        var here = document.querySelector(selector);
        var there = fresh.querySelector(selector);
        if (here && there && here.innerHTML !== there.innerHTML) {
            here.innerHTML = there.innerHTML;
        }
    }

    // False when it can't follow - an email reply possible now and not before, or the other way - and the page must load
    function followComposer(fresh) {
        var form = document.getElementById('ticketReplyForm');
        var next = fresh.getElementById('ticketReplyForm');
        if (!form || !next) {
            return true;
        }
        // Whether it is billed - the reply with no time asks, then
        form.dataset.billable = next.dataset.billable || '0';
        // The statuses on Send's arrow - Resolve leaves when tasks are open - and what Send alone sets, kept if one was picked and is still on it
        copyInner(fresh, '[data-send-status-menu]');
        var status = document.getElementById('ticket_reply_status');
        var freshStatus = fresh.getElementById('ticket_reply_status');
        if (status && freshStatus) {
            var picked = status.value !== status.dataset.default && document.querySelector('[data-send-status="' + status.value + '"]');
            status.dataset.default = freshStatus.dataset.default || '';
            status.dataset.stays = freshStatus.dataset.stays || '';
            if (!picked) {
                status.value = status.dataset.default;
            }
            status.dispatchEvent(new Event('change', { bubbles: true }));
        }
        if (!composerIdle()) {
            return true;
        }
        if (!document.getElementById('replyTo') !== !fresh.getElementById('replyTo')) {
            return false;
        }
        ['#replyTypePicker', '#replyToSelect', '[data-canned-list]'].forEach(function (selector) {
            copyInner(fresh, selector);
        });
        return true;
    }

    // ---- Drawing the page again from what the server sent

    function apply(html, hash) {
        var fresh = new DOMParser().parseFromString(html, 'text/html');
        if (!fresh.querySelector('.ticket-layout')) {
            location.reload();
            return;
        }
        var hadComposer = !!document.getElementById('ticketReplyForm');
        var hasComposer = !!fresh.getElementById('ticketReplyForm');
        // Reopened - the reply box comes back, with what runs it - or it can now email where it couldn't: the page loads
        if ((hasComposer && !hadComposer) || (hadComposer && hasComposer && !followComposer(fresh))) {
            reloadWith(fresh);
            return;
        }

        document.dispatchEvent(new CustomEvent('ticket:before-refresh'));

        // Who else is on it stays until it is next asked (agent/js/ticket_collision_detection.js)
        var viewers = document.getElementById('ticket_collision_viewing');
        var viewersHtml = viewers ? viewers.innerHTML : '';

        document.querySelectorAll('[data-live]').forEach(function (part) {
            var next = fresh.querySelector('[data-live="' + part.dataset.live + '"]');
            if (!next) {
                return;
            }
            part.querySelectorAll('[data-bs-toggle="popover"]').forEach(function (el) {
                var popover = window.bootstrap && bootstrap.Popover.getInstance(el);
                if (popover) {
                    popover.dispose();
                }
            });
            part.replaceWith(document.importNode(next, true));
        });

        var viewersNow = document.getElementById('ticket_collision_viewing');
        if (viewersNow && viewersHtml) {
            viewersNow.innerHTML = viewersHtml;
            viewersNow.hidden = false;
        }

        // Resolved from here - no reply box, and nothing on the phone bar to open it
        if (hadComposer && !hasComposer) {
            document.querySelectorAll('#ticketReplyForm, .ticket-phone-bar').forEach(function (el) {
                el.remove();
            });
        }

        // The tab's title - the page sets it from a script at its foot (includes/footer.php), which the fetched copy hasn't run
        var freshHead = fresh.querySelector('[data-live="head"][data-tab-title]');
        if (freshHead) {
            document.title = freshHead.dataset.tabTitle;
        }
        layout.querySelectorAll('[data-bs-toggle="popover"]').forEach(function (el) {
            bootstrap.Popover.getOrCreateInstance(el);
        });
        if (typeof prettyContent === 'function') {
            prettyContent();
        }
        if (typeof itflowRemoteImagesNotes === 'function') {
            itflowRemoteImagesNotes(layout);
        }
        var box = freshToast(fresh);
        if (box) {
            showToast(box);
        }

        document.dispatchEvent(new CustomEvent('ticket:refreshed', { detail: { fresh: fresh, hash: hash || '' } }));

        if (hash) {
            var target = document.getElementById(hash.replace(/^#/, ''));
            if (target) {
                target.scrollIntoView({ block: 'center', behavior: 'smooth' });
            }
        }
    }

    // Only the latest ask is drawn - each answer has the earlier changes in it too
    var drawn = 0;

    function refresh(hash) {
        var run = ++drawn;
        working(true);
        return fetch(location.pathname + location.search, { credentials: 'same-origin', cache: 'no-store' })
            .then(function (res) {
                return res.text();
            })
            .then(function (html) {
                working(false);
                if (run === drawn) {
                    apply(html, hash);
                }
            })
            .catch(function () {
                working(false);
                location.reload();
            });
    }

    // A file it sent, saved as the browser would have
    function download(res) {
        return res.blob().then(function (blob) {
            var match = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(res.headers.get('Content-Disposition') || '');
            var link = document.createElement('a');
            link.href = URL.createObjectURL(blob);
            link.download = match ? decodeURIComponent(match[1]) : 'download';
            document.body.appendChild(link);
            link.click();
            setTimeout(function () {
                URL.revokeObjectURL(link.href);
                link.remove();
            }, 1000);
        });
    }

    /*
     * Do it - fetch(href, options) with X-ITFlow-Live - and follow the answer. Resolves true once this ticket is drawn again,
     * false when it went elsewhere or did it the old way.
     */
    function act(href, options, fallback) {
        options = options || {};
        options.credentials = 'same-origin';
        options.headers = Object.assign({ 'X-ITFlow-Live': '1' }, options.headers || {});
        working(true);
        var answered = false;
        return fetch(href, options)
            .then(function (res) {
                answered = true;
                working(false);
                var type = res.headers.get('Content-Type') || '';
                if (/attachment/i.test(res.headers.get('Content-Disposition') || '')) {
                    return download(res).then(function () {
                        return false;
                    });
                }
                if (type.indexOf('application/json') !== -1) {
                    return res.json().then(function (answer) {
                        if (answer && answer.redirect) {
                            var to = url(answer.redirect, res.url);
                            if (to && isThisTicket(to.href)) {
                                return refresh(to.hash).then(function () {
                                    return true;
                                });
                            }
                            location.assign(to ? to.href : answer.redirect);
                            return false;
                        }
                        location.reload();
                        return false;
                    });
                }
                // Sent on without redirect() - followed by the browser, to here or elsewhere
                if (res.redirected && isThisTicket(res.url)) {
                    return res.text().then(function (html) {
                        apply(html, url(res.url).hash);
                        return true;
                    });
                }
                if (res.redirected) {
                    location.assign(res.url);
                    return false;
                }
                location.reload();
                return false;
            })
            .catch(function () {
                working(false);
                // Not done at all - the old way; done but not shown - the page as it is now
                if (answered) {
                    location.reload();
                } else if (fallback) {
                    fallback();
                }
                return false;
            });
    }

    // ---- Links

    function liveLink(link) {
        if (!link || link.target || link.hasAttribute('download') || link.dataset.live === 'off' || link.classList.contains('ajax-modal')) {
            return false;
        }
        var href = link.getAttribute('href');
        return !!href && href.charAt(0) !== '#' && isAction(href);
    }

    function followLink(link) {
        var href = link.href;
        var check = link.closest('.ticket-task-check');
        if (check) {
            check.innerHTML = '<span class="spinner-border spinner-border-sm text-secondary" role="status"><span class="visually-hidden">Saving</span></span>';
        }
        link.classList.add('disabled');
        act(href, {}, function () {
            location.assign(href);
        }).then(function () {
            link.classList.remove('disabled');
        });
    }

    // Ahead of everything else - js/confirm_modal.js leaves a link alone once this has taken it (defaultPrevented)
    document.addEventListener('click', function (e) {
        var link = e.target.closest('a[href]');
        if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || !liveLink(link)) {
            return;
        }
        e.preventDefault();
        if (!link.classList.contains('confirm-link') || typeof itflowConfirm !== 'function') {
            followLink(link);
            return;
        }
        var destructive = ['text-danger', 'btn-danger', 'btn-outline-danger'].some(function (cls) {
            return link.classList.contains(cls);
        });
        itflowConfirm({
            title: link.dataset.confirmTitle,
            text: link.dataset.confirmText,
            button: link.dataset.confirmButton || (typeof itflowConfirmLabel === 'function' ? itflowConfirmLabel(link) : ''),
            icon: link.dataset.confirmIcon,
            danger: destructive
        }).then(function (confirmed) {
            if (confirmed) {
                followLink(link);
            }
        });
    }, true);

    // ---- Forms - on the window, so every check on the way (the reply box's, Undo send's) has had its say

    function liveForm(form) {
        if (!form || form.dataset.live === 'off' || form.target) {
            return false;
        }
        var action = form.getAttribute('action');
        return !!action && isAction(action) && (form.method || 'get').toLowerCase() === 'post';
    }

    function submitForm(form, submitter) {
        var data;
        try {
            data = new FormData(form, submitter || undefined);
        } catch (e) {
            data = new FormData(form);
            if (submitter && submitter.name) {
                data.append(submitter.name, submitter.value);
            }
        }
        var modal = form.closest('.modal');
        var reply = form.id === 'ticketReplyForm';
        var lastReply = (document.querySelector('[data-last-reply-id]') || { dataset: {} }).dataset.lastReplyId;
        var buttons = form.querySelectorAll('button[type="submit"], input[type="submit"]');
        buttons.forEach(function (button) {
            button.disabled = true;
        });
        act(form.action, { method: 'POST', body: data }, function () {
            form.submit();
        }).then(function (here) {
            buttons.forEach(function (button) {
                button.disabled = false;
            });
            if (!here) {
                return;
            }
            if (modal && window.bootstrap) {
                bootstrap.Modal.getOrCreateInstance(modal).hide();
            }
            // The reply went - a newer one is on the ticket - so the box is emptied for the next
            if (reply) {
                var now = (document.querySelector('[data-last-reply-id]') || { dataset: {} }).dataset.lastReplyId;
                form.dispatchEvent(new CustomEvent(now !== lastReply ? 'ticket:reply-sent' : 'ticket:reply-kept'));
            }
        });
    }

    window.addEventListener('submit', function (e) {
        var form = e.target;
        if (e.defaultPrevented || !liveForm(form)) {
            return;
        }
        // Going, in the background - the reply box's scripts that check defaultPrevented after a tick see it went
        e.preventDefault();
        e.itflowLiveSent = true;
        submitForm(form, e.submitter);
    });

    window.itflowLive = { refresh: refresh, act: act };
})();
