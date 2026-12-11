<?php

// Managed Instances moved to Support in 26.12.10 - an old link or bookmark lands there
header('Location: /agent/managed_instances.php' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : ''), true, 301);
