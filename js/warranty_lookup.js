/*
 * Warranty lookup (functions/warranty.php, agent/ajax.php warranty_lookup and warranty_hp_check).
 *
 * The Look up button beside Warranty expires on the asset form ([data-warranty-lookup]) asks with
 * what the form has typed - make, model, serial - and fills its empty warranty and purchase dates;
 * for a date already there it offers the manufacturer's instead, as a button.
 *
 * Assets' Bulk Action > Look Up Warranty window (agent/modals/asset/asset_bulk_warranty.php) calls
 * warrantyLookupBulk(): a few assets at a time, each one's result on its row, their empty dates
 * filled by ITFlow. Closing the window stops it; the list is reloaded when anything was filled.
 *
 * HP answers as a job it works through: asked after every 10 seconds, for up to 15 minutes.
 */
(function () {
    'use strict';

    var HP_EVERY = 10000;
    var HP_FOR = 15 * 60 * 1000;
    var AT_ONCE = 5;

    function ask(data, done, failed) {
        itflowPost('ajax.php', data, function (text) {
            var json;
            try {
                json = JSON.parse(text);
            } catch (e) {
                failed('ITFlow sent back something unexpected.');
                return;
            }
            if (json.error) {
                failed(json.error);
                return;
            }
            done(json);
        }, function () {
            failed('ITFlow couldn\'t be reached.');
        });
    }

    // HP's job, asked after until it's done - then done(json); gave_up() after HP_FOR
    function waitOnHp(data, done, gave_up, failed, stopped) {
        var started = Date.now();
        (function again() {
            setTimeout(function () {
                if (stopped && stopped()) {
                    return;
                }
                ask(data, function (json) {
                    if (json.done) {
                        done(json);
                    } else if (Date.now() - started > HP_FOR) {
                        gave_up();
                    } else {
                        again();
                    }
                }, failed);
            }, HP_EVERY);
        })();
    }

    var icons = { success: 'fa-check-circle', secondary: 'fa-minus-circle', warning: 'fa-question-circle', danger: 'fa-exclamation-triangle', info: 'fa-circle-notch fa-spin' };

    function say(el, tone, text) {
        el.textContent = '';
        var icon = document.createElement('i');
        icon.className = 'fas fa-fw me-1 ' + (icons[tone] || icons.secondary) + ' text-' + (tone === 'secondary' ? 'body-secondary' : tone);
        el.appendChild(icon);
        el.appendChild(document.createTextNode(text));
    }

    // The asset form's Look up
    document.addEventListener('click', function (e) {
        var button = e.target.closest('[data-warranty-lookup]');
        if (!button) {
            return;
        }
        e.preventDefault();
        var form = button.closest('form');
        var field = function (name) {
            return form.querySelector('[name="' + name + '"]');
        };
        var note = form.querySelector('[data-warranty-note]');
        var serial = field('serial') ? field('serial').value.trim() : '';
        var csrf = field('csrf_token') ? field('csrf_token').value : '';
        if (serial === '') {
            say(note, 'warning', 'Put in its serial number first, on the Details tab.');
            return;
        }

        function fill(answer) {
            button.disabled = false;
            say(note, answer.tone, answer.text);
            if (!answer.found) {
                return;
            }
            var filled = [];
            var offers = [];
            [['warranty_expire', answer.end, 'Warranty expires'], ['purchase_date', answer.start, 'Purchased']].forEach(function (pair) {
                var input = field(pair[0]);
                if (!input || !pair[1]) {
                    return;
                }
                if (input.value === '') {
                    input.value = pair[1];
                    input.dispatchEvent(new Event('change', { bubbles: true }));
                    filled.push(pair[2]);
                } else if (input.value !== pair[1]) {
                    // A date already there stays - the manufacturer's is offered
                    var use = document.createElement('button');
                    use.type = 'button';
                    use.className = 'btn btn-link btn-sm p-0 ms-2 align-baseline';
                    use.textContent = 'Use ' + pair[1] + ' for ' + pair[2];
                    use.addEventListener('click', function () {
                        input.value = pair[1];
                        input.dispatchEvent(new Event('change', { bubbles: true }));
                        use.remove();
                    });
                    offers.push(use);
                }
            });
            if (filled.length) {
                note.appendChild(document.createTextNode(' - ' + filled.join(' and ') + ' filled in; save to keep ' + (filled.length > 1 ? 'them' : 'it') + '.'));
            }
            offers.forEach(function (use) {
                note.appendChild(use);
            });
        }

        button.disabled = true;
        say(note, 'info', 'Looking it up...');
        var failed = function (message) {
            button.disabled = false;
            say(note, 'danger', message);
        };
        ask({ csrf_token: csrf, warranty_lookup: 1, make: field('make') ? field('make').value : '', model: field('model') ? field('model').value : '', serial: serial }, function (json) {
            if (!json.answer.pending) {
                fill(json.answer);
                return;
            }
            say(note, 'info', json.answer.text);
            waitOnHp({ csrf_token: csrf, warranty_hp_check: json.answer.pending, serial: serial }, function (json) {
                fill(json.answer);
            }, function () {
                failed('HP is taking too long - try again later.');
            }, failed, function () {
                return !document.body.contains(button);
            });
        }, failed);
    });

    // Assets' bulk window
    window.warrantyLookupBulk = function (box) {
        var csrf = box.dataset.csrf;
        var waiting = Array.prototype.map.call(box.querySelectorAll('[data-warranty-asset]'), function (row) {
            return row.dataset.warrantyAsset;
        });
        var total = waiting.length;
        var progress = box.querySelector('[data-warranty-progress]');
        var finished = 0;
        var onHp = 0;
        var tally = { success: 0, secondary: 0, warning: 0, danger: 0 };
        var stopped = false;
        var modal = box.closest('.modal');
        if (modal) {
            modal.addEventListener('hidden.bs.modal', function () {
                stopped = true;
                if (tally.success) {
                    window.location.reload();
                }
            }, { once: true });
        }

        function mark(result, last) {
            var cell = box.querySelector('[data-warranty-asset="' + result.asset_id + '"] [data-warranty-result]');
            if (cell) {
                say(cell, result.tone, result.text);
            }
            if (last) {
                tally[result.tone] = (tally[result.tone] || 0) + 1;
                finished++;
            }
        }

        function count() {
            if (finished < total) {
                say(progress, 'info', finished + ' of ' + total + ' looked up' + (onHp ? ' - waiting on HP for ' + onHp : ''));
                return;
            }
            var parts = [];
            if (tally.success) {
                parts.push(tally.success + ' filled in');
            }
            if (tally.secondary) {
                parts.push(tally.secondary + ' left as they were');
            }
            if (tally.warning) {
                parts.push(tally.warning + ' not found');
            }
            if (tally.danger) {
                parts.push(tally.danger + ' couldn\'t be looked up');
            }
            say(progress, tally.danger ? 'warning' : 'success', 'Done - ' + parts.join(', ') + '.');
        }

        function watch(job, ids) {
            onHp += ids.length;
            var settle = function (results) {
                onHp -= ids.length;
                results.forEach(function (result) {
                    mark(result, true);
                });
                count();
            };
            waitOnHp({ csrf_token: csrf, warranty_hp_check: job, asset_ids: ids }, function (json) {
                settle(json.results);
            }, function () {
                settle(ids.map(function (id) {
                    return { asset_id: id, tone: 'danger', text: 'HP is taking too long - look it up again later' };
                }));
            }, function (message) {
                settle(ids.map(function (id) {
                    return { asset_id: id, tone: 'danger', text: message };
                }));
            }, function () {
                return stopped;
            });
        }

        function next() {
            if (stopped) {
                return;
            }
            var batch = waiting.splice(0, AT_ONCE);
            if (!batch.length) {
                return;
            }
            batch.forEach(function (id) {
                mark({ asset_id: id, tone: 'info', text: 'Looking it up...' }, false);
            });
            ask({ csrf_token: csrf, warranty_lookup: 1, asset_ids: batch }, function (json) {
                var jobs = {};
                json.results.forEach(function (result) {
                    if (result.pending) {
                        mark(result, false);
                        (jobs[result.pending] = jobs[result.pending] || []).push(result.asset_id);
                    } else {
                        mark(result, true);
                    }
                });
                // An asset ITFlow didn't answer for - one of a client you can't open, or gone
                batch.forEach(function (id) {
                    var answered = json.results.some(function (result) {
                        return String(result.asset_id) === String(id);
                    });
                    if (!answered) {
                        mark({ asset_id: id, tone: 'secondary', text: 'Not looked up - it isn\'t there, or is a client\'s you can\'t open' }, true);
                    }
                });
                Object.keys(jobs).forEach(function (job) {
                    watch(job, jobs[job]);
                });
                count();
                next();
            }, function (message) {
                batch.forEach(function (id) {
                    mark({ asset_id: id, tone: 'danger', text: message }, true);
                });
                count();
                next();
            });
        }

        count();
        next();
    };
})();
