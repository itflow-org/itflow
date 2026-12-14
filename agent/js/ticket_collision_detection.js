// Collision detection
// Adds a "view" entry of the current ticket every 2 mins into the database, and every 30 seconds
// shows beside its subject (ticket_collision_viewing) the faces of anyone else who looked at it in
// the last two mins - with a pen on those writing a reply. A reply from anyone else since the page was
// opened, or a change made elsewhere, shows a bar at the foot of the screen, and Show It draws the page again with it
var ticket_collision_last_view = 0;
function ticket_collision_detection() {
    // Get the page ticket id
    var ticket_id = document.getElementById("ticket_id").value;
    if (Date.now() - ticket_collision_last_view >= 115 * 1000) {
        ticket_collision_last_view = Date.now();
        //Send a GET request to ajax.php as ajax.php?ticket_add_view=true&ticket_id=NUMBER
        itflowGet(
            "ajax.php",
            {ticket_add_view: 'true', ticket_id: ticket_id},
            function(data) {
                // We don't care about a response
            }
        );
    }
    //Send a GET request to ajax.php as ajax.php?ticket_query_views=true&ticket_id=NUMBER
    itflowGet(
        "ajax.php",
        {ticket_query_views: 'true', ticket_id: ticket_id},
        function(data) {
            //If we get a response from ajax.php, parse it as JSON
            const ticket_view_data = JSON.parse(data);
            const viewing = document.getElementById("ticket_collision_viewing");
            if (viewing) {
                viewing.innerHTML = ticket_view_data.html !== undefined ? ticket_view_data.html : ticket_view_data.message;
                viewing.hidden = viewing.innerHTML === '';
            }
            ticket_collision_new_reply(ticket_view_data);
        }
    );
}
function ticket_collision_new_reply(data) {
    const work = document.querySelector('[data-last-reply-id]');
    const bar = document.querySelector('[data-new-reply]');
    if (!work || !bar) {
        return;
    }
    let said = '';
    if (data.last_reply_id && !data.last_reply_mine && data.last_reply_id > parseInt(work.dataset.lastReplyId, 10)) {
        said = (data.last_reply_internal ? 'New internal note from ' : 'New reply from ') + data.last_reply_by;
    } else if (data.last_change_id && data.last_change_id > parseInt(work.dataset.lastChangeId || '0', 10)) {
        // Changed somewhere else - by someone else, or this agent in another tab: what it was, as History says it
        said = data.last_change;
    }
    if (said === '') {
        return;
    }
    bar.querySelector('[data-new-reply-text]').textContent = said;
    bar.hidden = false;
}
document.addEventListener('click', function (e) {
    if (!e.target.closest('[data-new-reply-show]')) {
        return;
    }
    // Drawn again in place, the reply box as it is (agent/js/ticket_live.js) - or loaded again, which keeps it as a draft
    if (window.itflowLive) {
        window.itflowLive.refresh();
    } else {
        location.reload();
    }
});
// The page drawn again has it - the bar goes
document.addEventListener('ticket:refreshed', function () {
    const bar = document.querySelector('[data-new-reply]');
    if (bar) {
        bar.hidden = true;
    }
});

// Call on page load
ticket_collision_detection();

// Run every 30 seconds
setInterval(ticket_collision_detection, 30 * 1000);
