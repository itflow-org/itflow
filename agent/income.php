<?php

// Income is Payments since 26.12.10 - an old link or bookmark lands there
header('Location: /agent/payments.php' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : ''), true, 301);
