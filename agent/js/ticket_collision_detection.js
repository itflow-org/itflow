// Collision detection
// Adds a "view" entry of the current ticket every 2 mins into the database, and every 30 seconds
// shows beside its subject (ticket_collision_viewing) the faces of anyone else who looked at it in
// the last two mins - with a pen on those writing a reply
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
        }
    );
}
// Call on page load
ticket_collision_detection();

// Run every 30 seconds
setInterval(ticket_collision_detection, 30 * 1000);
