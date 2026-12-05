<?php

// Role check failed wording
DEFINE("WORDING_ROLECHECK_FAILED", "You are not permitted to do that!");

// Ceiling on what the mail queue will attach to a single message. Uploads are
// allowed up to 500 MB, which no mail server will accept - anything over this is
// left on the ticket for the recipient to download instead of being emailed.
DEFINE("MAX_EMAIL_ATTACHMENT_BYTES", 10 * 1024 * 1024);

// functions.php is now a loader. Helper functions live in topical files
// under functions/ - see each file's header comment for scope.

require_once __DIR__ . '/functions/security.php';
require_once __DIR__ . '/functions/sanitize.php';
require_once __DIR__ . '/functions/format.php';
require_once __DIR__ . '/functions/request.php';
require_once __DIR__ . '/functions/request_fields.php';
require_once __DIR__ . '/functions/files.php';
require_once __DIR__ . '/functions/text_diff.php';
require_once __DIR__ . '/functions/markdown.php';
require_once __DIR__ . '/functions/markdown_upload.php';
require_once __DIR__ . '/functions/domain.php';
require_once __DIR__ . '/functions/certificate.php';
require_once __DIR__ . '/functions/network.php';
require_once __DIR__ . '/functions/user.php';
require_once __DIR__ . '/functions/picture.php';
require_once __DIR__ . '/functions/roles.php';
require_once __DIR__ . '/functions/api_keys.php';
require_once __DIR__ . '/functions/asset_interface.php';
require_once __DIR__ . '/functions/rack.php';
require_once __DIR__ . '/functions/asset.php';
require_once __DIR__ . '/functions/warranty.php';
require_once __DIR__ . '/functions/asset_type.php';
require_once __DIR__ . '/functions/asset_type_custom.php';
require_once __DIR__ . '/functions/archived.php';
require_once __DIR__ . '/functions/undo.php';
require_once __DIR__ . '/functions/contact.php';
require_once __DIR__ . '/functions/contact_bounce.php';
require_once __DIR__ . '/functions/contact_unsubscribe.php';
require_once __DIR__ . '/functions/software.php';
require_once __DIR__ . '/functions/software_template.php';
require_once __DIR__ . '/functions/location.php';
require_once __DIR__ . '/functions/vendor.php';
require_once __DIR__ . '/functions/vendor_template.php';
require_once __DIR__ . '/functions/credential.php';
require_once __DIR__ . '/functions/links.php';
require_once __DIR__ . '/functions/link_picker.php';
require_once __DIR__ . '/functions/auth.php';
require_once __DIR__ . '/functions/logging.php';
require_once __DIR__ . '/functions/log_forward.php';
require_once __DIR__ . '/functions/audit_log.php';
require_once __DIR__ . '/functions/sign_in.php';
require_once __DIR__ . '/functions/passkey.php';
require_once __DIR__ . '/functions/identity_provider.php';
require_once __DIR__ . '/functions/print_sheet.php';
require_once __DIR__ . '/functions/app_log.php';
require_once __DIR__ . '/functions/app.php';
require_once __DIR__ . '/functions/email.php';
require_once __DIR__ . '/functions/email_preview.php';
require_once __DIR__ . '/functions/payments.php';
require_once __DIR__ . '/functions/sla.php';
require_once __DIR__ . '/functions/ai.php';
require_once __DIR__ . '/functions/ai_ticket.php';
require_once __DIR__ . '/functions/ai_document.php';
require_once __DIR__ . '/functions/ai_client.php';
require_once __DIR__ . '/functions/ai_billing.php';
require_once __DIR__ . '/functions/export.php';
require_once __DIR__ . '/functions/import.php';
require_once __DIR__ . '/functions/import_kinds.php';
require_once __DIR__ . '/functions/calendar.php';
require_once __DIR__ . '/functions/calendar_reminders.php';
require_once __DIR__ . '/functions/backup.php';
require_once __DIR__ . '/functions/backup_restore.php';
require_once __DIR__ . '/functions/search.php';
require_once __DIR__ . '/functions/notifications.php';
require_once __DIR__ . '/functions/dashboard.php';
require_once __DIR__ . '/functions/reports.php';
require_once __DIR__ . '/functions/client.php';
require_once __DIR__ . '/functions/client_overview.php';
require_once __DIR__ . '/functions/tags.php';
require_once __DIR__ . '/functions/categories.php';
require_once __DIR__ . '/functions/custom_link.php';
require_once __DIR__ . '/functions/system_health.php';
require_once __DIR__ . '/functions/database_collation.php';
require_once __DIR__ . '/functions/ticket_fields.php';
require_once __DIR__ . '/functions/by_day.php';
require_once __DIR__ . '/functions/ticket.php';
require_once __DIR__ . '/functions/ticket_helpers.php';
require_once __DIR__ . '/functions/ticket_link.php';
require_once __DIR__ . '/functions/ticket_pictures.php';
require_once __DIR__ . '/functions/ticket_mail_thread.php';
require_once __DIR__ . '/functions/ticket_mail_forward.php';
require_once __DIR__ . '/functions/ticket_mail_decide.php';
require_once __DIR__ . '/functions/ticket_mail_auto.php';
require_once __DIR__ . '/functions/user_timezone.php';
require_once __DIR__ . '/functions/dispatch.php';
require_once __DIR__ . '/functions/project_tickets.php';
require_once __DIR__ . '/functions/offices.php';
require_once __DIR__ . '/functions/ticket_status.php';
require_once __DIR__ . '/functions/ticket_mail_try.php';
require_once __DIR__ . '/functions/ticket_template.php';
require_once __DIR__ . '/functions/ticket_template_transfer.php';
require_once __DIR__ . '/functions/canned_response.php';
require_once __DIR__ . '/functions/canned_response_transfer.php';
require_once __DIR__ . '/functions/document_template.php';
require_once __DIR__ . '/functions/document_template_transfer.php';
require_once __DIR__ . '/functions/software_template_transfer.php';
require_once __DIR__ . '/functions/vendor_template_transfer.php';
require_once __DIR__ . '/functions/project.php';
require_once __DIR__ . '/functions/service.php';
require_once __DIR__ . '/functions/client_export.php';
require_once __DIR__ . '/functions/share.php';
require_once __DIR__ . '/functions/billing.php';
require_once __DIR__ . '/functions/payment_method.php';
require_once __DIR__ . '/functions/contract.php';
require_once __DIR__ . '/functions/contract_signature.php';
require_once __DIR__ . '/functions/contract_hours.php';
require_once __DIR__ . '/functions/contract_billing.php';
require_once __DIR__ . '/functions/products.php';
require_once __DIR__ . '/functions/quote_pricing.php';
require_once __DIR__ . '/functions/quote_images.php';
require_once __DIR__ . '/functions/billing_email.php';
require_once __DIR__ . '/functions/billing_pay.php';
require_once __DIR__ . '/functions/invoice_actions.php';
require_once __DIR__ . '/functions/payment_provider.php';
require_once __DIR__ . '/functions/card_expiry.php';
require_once __DIR__ . '/functions/tax.php';
require_once __DIR__ . '/functions/expenses.php';
require_once __DIR__ . '/functions/expense_import.php';
require_once __DIR__ . '/functions/trips.php';
require_once __DIR__ . '/functions/income.php';
require_once __DIR__ . '/functions/income_import.php';
require_once __DIR__ . '/functions/accounts.php';
require_once __DIR__ . '/functions/reconcile.php';
require_once __DIR__ . '/functions/portal.php';
require_once __DIR__ . '/functions/portal_invite.php';
require_once __DIR__ . '/functions/agent_banner.php';
require_once __DIR__ . '/functions/user_invite.php';
require_once __DIR__ . '/functions/weekly_summary.php';
require_once __DIR__ . '/functions/sms.php';
require_once __DIR__ . '/functions/rmm.php';
require_once __DIR__ . '/functions/rmm_tactical.php';
require_once __DIR__ . '/functions/rmm_unifi.php';
require_once __DIR__ . '/functions/rmm_network.php';
require_once __DIR__ . '/functions/phone.php';
require_once __DIR__ . '/functions/client_onboarding.php';
require_once __DIR__ . '/functions/ticket_mention.php';
require_once __DIR__ . '/functions/ticket_reply_recipients.php';
require_once __DIR__ . '/functions/ticket_reply_draft.php';
require_once __DIR__ . '/functions/ticket_read.php';
require_once __DIR__ . '/functions/quick_ticket.php';
require_once __DIR__ . '/functions/getting_started.php';
require_once __DIR__ . '/functions/settings.php';
require_once __DIR__ . '/functions/mail_queue.php';
require_once __DIR__ . '/functions/mail_secret.php';
require_once __DIR__ . '/functions/mail_unprocessed.php';
require_once __DIR__ . '/functions/ticket_reply_send.php';
require_once __DIR__ . '/functions/guest_link.php';
require_once __DIR__ . '/functions/email_template.php';
require_once __DIR__ . '/functions/mail_ignore.php';
require_once __DIR__ . '/functions/mail_route.php';
require_once __DIR__ . '/functions/mail_graph.php';
require_once __DIR__ . '/functions/purchase_orders.php';
require_once __DIR__ . '/functions/kb.php';
require_once __DIR__ . '/functions/cron_health.php';
require_once __DIR__ . '/functions/labor_cost.php';
require_once __DIR__ . '/functions/service_account.php';
require_once __DIR__ . '/functions/managed.php';
require_once __DIR__ . '/functions/demo.php';
require_once __DIR__ . '/functions/dev_mode.php';

// The connection config.php opened takes the collation the tables have, so that a string the
// server makes (CAST(x AS CHAR), say) matches them - functions/database_collation.php
databaseConnectionCollation();

// What an editor held, sent beside the form as a file so web application firewalls don't take its
// HTML for an attack - back into $_POST before anything reads it (functions/request_fields.php)
requestFieldsRestore();
