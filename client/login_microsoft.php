<?php

/*
 * Client Portal - signing in with the Microsoft Entra app the portal used before identity
 * providers (functions/identity_provider.php). This is the address registered with that app, so
 * it stays, for the provider it became (database 4.2.5): login_provider.php, sending people back
 * here.
 */

require __DIR__ . '/../login_provider.php';
