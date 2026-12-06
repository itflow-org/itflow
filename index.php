<?php

// Check if the app is set up
if (file_exists("config.php")) {
    require_once "config.php";

    // Check if setup is enabled (not completed)
    if (!isset($config_enable_setup) || $config_enable_setup == 1) {
        header("Location: /setup");
        exit();
    }

    // Start the session
    require_once "includes/session_init.php";

    // If user is a client - asked first, as a portal sign-in sets 'logged' too, and an agent page signs them out
    if (!empty($_SESSION['client_logged_in'])) {
        header("Location: /client/");
        exit();

    // If user is an agent
    } elseif (isset($_SESSION['logged'])) {
        require_once "functions.php";
        require_once "includes/load_global_settings.php";
        // Where this agent opens ITFlow (functions/user.php)
        header("Location: /agent/" . userStartPage($_SESSION['user_id'] ?? 0));
        exit();

    // Not logged in
    } else {
        header("Location: /login.php");
        exit();
    }

} else {
    // If config.php doesn't exist, redirect to setup
    header("Location: /setup");
    exit();
}
