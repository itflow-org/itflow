<?php

// Managed Instances moved to Support in 26.12.10 - an old link, like one in a notification or a problem ticket from before, lands there
header('Location: /agent/managed_instance.php' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : ''), true, 301);
