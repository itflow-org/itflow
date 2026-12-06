<?php

/*
 * Template Usage - no page of its own: it opens the first of its tabs this
 * user may open (reportCatalog(), 'tabs') - ticket templates, canned responses,
 * then document, license and vendor templates. Each of those pages draws the tabs.
 */

require_once "includes/inc_report.php";
reportEnforce('template_usage');

header('Location: ' . array_key_first(reportTabsFor(reportFind('template_usage'))) . '.php', true, 302);
exit;
