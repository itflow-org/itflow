<?php
// Get Main Side Bar Badge Counts

// Active clients, open tickets, recurring tickets, active projects, open invoices, recurring invoices and open quotes -
// one statement, a count each
$row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT
    (SELECT COUNT(*) FROM clients WHERE client_archived_at IS NULL " . clientScopeSql('clients.client_id') . ") AS clients,
    (SELECT COUNT(*) FROM tickets WHERE ticket_archived_at IS NULL AND ticket_closed_at IS NULL AND ticket_status != 4 " . clientScopeSql('ticket_client_id') . projectTicketsServiceSql() . ") AS tickets,
    (SELECT COUNT(*) FROM recurring_tickets WHERE recurring_ticket_paused_at IS NULL " . clientScopeSql('recurring_ticket_client_id') . ") AS recurring_tickets,
    (SELECT COUNT(*) FROM projects WHERE project_archived_at IS NULL AND project_completed_at IS NULL " . clientScopeSql('project_client_id') . ") AS projects,
    (SELECT COUNT(*) FROM invoices WHERE (invoice_status = 'Sent' OR invoice_status = 'Viewed' OR invoice_status = 'Partial' OR invoice_status = 'Draft') AND invoice_archived_at IS NULL " . clientScopeSql('invoice_client_id') . ") AS invoices,
    (SELECT COUNT(*) FROM recurring_invoices WHERE recurring_invoice_archived_at IS NULL " . clientScopeSql('recurring_invoice_client_id') . ") AS recurring_invoices,
    (SELECT COUNT(*) FROM quotes WHERE (quote_status = 'Sent' OR quote_status = 'Viewed') AND quote_archived_at IS NULL " . clientScopeSql('quote_client_id') . ") AS quotes"));
$num_active_clients = $row['clients'];
$num_active_tickets = $row['tickets'];
$num_recurring_tickets = $row['recurring_tickets'];
$num_active_projects = $row['projects'];
$num_open_invoices = $row['invoices'];
$num_recurring_invoices = $row['recurring_invoices'];
$num_open_quotes = $row['quotes'];

// Contracts ending or renewing soon - within a month of their notice date
$num_contracts_soon = lookupUserPermission('module_sales') >= 1 && contractsReady()
    ? intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM contracts WHERE contract_archived_at IS NULL AND " . contractClientLiveSql() . " AND " . contractViews()['soon']['where'] . clientScopeSql('contract_client_id')))[0]) : 0;

// Unbilled tickets - billable, done and on no invoice (Invoices > Unbilled Time)
$num_unbilled_tickets = $config_module_enable_accounting == 1 && $config_module_enable_ticketing == 1 && lookupUserPermission('module_sales') >= 1 ? billingUnbilledCount() : 0;

// Expenses to bill on to clients - billable, on no invoice (Unbilled Time too)
$num_unbilled_expenses = $config_module_enable_accounting == 1 && lookupUserPermission('module_sales') >= 1 && lookupUserPermission('module_financial') >= 1 ? expenseUnbilledCount()['count'] : 0;
// ...and trips to bill
$num_unbilled_trips = $config_module_enable_accounting == 1 && lookupUserPermission('module_sales') >= 1 && lookupUserPermission('module_financial') >= 1 ? tripUnbilledCount()['count'] : 0;
// ...and parts used on tickets
$num_unbilled_parts = $config_module_enable_accounting == 1 && $config_module_enable_ticketing == 1 && lookupUserPermission('module_sales') >= 1 ? ticketPartsUnbilledCount()['count'] : 0;

// Purchasing - items waiting to be ordered, purchase orders waiting for this agent's approval, lines still to come in
$num_purchasing = poNavCounts();

// Products whose stock is at or under the reorder level, or out
$num_products_reorder = $config_module_enable_accounting == 1 && lookupUserPermission('module_sales') >= 1 ? productReorderCount() : 0;

// Knowledge Base articles due for review, or said not to help by readers
$num_kb_attention = kbCan(1) ? kbAttentionCount() : 0;

