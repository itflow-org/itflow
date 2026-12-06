<?php

/*
 * Admin > Settings > Notifications - the emails and notices ITFlow sends
 * agents about their tickets, the weekly summary, and the emails
 * it sends clients by itself: about their tickets - and the texts, to those
 * who agreed (functions/sms.php). Payment reminders and statements are set
 * with their schedule in Invoices and billing, and whether a recurring
 * invoice emails what it makes on the recurring invoice - both shown here,
 * not set. Saved by
 * edit_notification_settings (admin/post/settings_notification.php).
 */

require_once "includes/inc_all_admin.php";

echo settingsPageStart('notification');

?>

<form action="post.php" method="post" autocomplete="off" data-settings-form>
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

    <div class="card itflow-settings-card">
        <div class="card-body">

            <?php if ($config_module_enable_ticketing && version_compare(CURRENT_DATABASE_VERSION, '3.9.1', '>=')) { ?>
                <?= settingsSectionStart('team', 'Emails and notices to your team', 'What ITFlow tells your agents about their tickets by itself. An agent someone else assigns a ticket or recurring ticket to is told in the bell. The new-ticket address is set in <a href="settings_ticket.php">Tickets</a>.') ?>
                    <?= settingsSwitch('config_notify_assigned_email', ticketTeamNotifyOn('assigned_email') ? 1 : 0, ['help' => 'An email to the agent a ticket is assigned to, with the ticket - or a list of them, when several are assigned at once.']) ?>
                    <?= settingsSwitch('config_notify_helper_replies', ticketTeamNotifyOn('helper_replies') ? 1 : 0, ['help' => 'The agent a ticket is assigned to is always emailed the client\'s replies - on a ticket nobody has, the new-ticket address in Tickets is, or the admins get a notice in the bell. This is the copy to the other agents helping on it.']) ?>
                <?= settingsSectionEnd() ?>
            <?php } ?>

            <?php if (weeklySummaryReady()) {
                $weekly = weeklySummarySettings(); ?>
                <?= settingsSectionStart('weekly', 'Weekly summary', 'An email on how the last week went beside the week before - tickets opened and resolved, SLAs missed, ratings, time logged, new clients, what was invoiced and paid - and what needs a look: open tickets nobody has, overdue invoices, domains and certificates running out. It goes early each Monday.') ?>
                    <?php if (empty($config_smtp_provider)) { ?>
                        <div class="alert alert-warning py-2 small" data-weekly-no-mail><i class="fas fa-exclamation-triangle me-2"></i>Mail sending is off, so it can't go. <a href="settings_mail.php?tab=sending">Set up sending</a></div>
                    <?php } ?>
                    <?= settingsSwitch('config_weekly_summary', $weekly['on'], ['help' => 'Sent by the nightly job in <a href="cron.php">Maintenance &gt; Cron</a>.']) ?>
                    <div data-settings-depends-on="config_weekly_summary">
                        <?= settingsInput('config_weekly_summary_to', $weekly['to'], ['icon' => 'fa-envelope', 'maxlength' => 500, 'placeholder' => 'Every admin',
                            'help' => 'Addresses, separated by commas. Empty, every admin gets it.']) ?>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                        <button type="submit" form="weeklySummaryNow" class="btn btn-sm btn-outline-secondary" <?= empty($config_smtp_provider) ? 'disabled' : '' ?> data-weekly-now><i class="fas fa-paper-plane me-2"></i>Send Me One Now</button>
                        <span class="small text-body-secondary">The last seven days, to <?= escapeHtml($session_email ?? 'you') ?> - to see what it looks like.</span>
                    </div>
                <?= settingsSectionEnd() ?>
            <?php } ?>

            <?= settingsSectionStart('clients', 'Emails to clients', 'What ITFlow emails your clients by itself. What an agent sends - a reply, an invoice, a quote - goes whatever is set here.') ?>
                <?php if (empty($config_smtp_provider)) { ?>
                    <div class="alert alert-warning py-2 small" data-notification-no-mail><i class="fas fa-exclamation-triangle me-2"></i>Mail sending is off, so none of these go. <a href="settings_mail.php?tab=sending">Set up sending</a></div>
                <?php } ?>
                <?php if ($config_module_enable_ticketing) { ?>
                    <?= settingsSwitch('config_ticket_client_general_notifications', $config_ticket_client_general_notifications, ['help' => 'The contact and CCs on a ticket hear when it is raised, scheduled, resolved and closed, and colleagues when one is raised at their company. Off, they still get the replies an agent sends.']) ?>
                <?php } ?>
                <?php if ($config_module_enable_accounting) { ?>
                    <div class="itflow-settings-field" data-notification-recurring>
                        <div class="d-flex align-items-center gap-2"><i class="fas fa-fw fa-redo-alt text-body-secondary"></i><span>Invoices recurring invoices make</span></div>
                        <div class="form-text">Each recurring invoice says whether what it makes is emailed to the client's primary and billing contacts or left as a draft to check - "When it is made", in its Edit window.</div>
                    </div>
                    <?php $reminders_on = billingReminderRules()['enabled']; ?>
                    <div class="itflow-settings-field" data-setting="config_invoice_reminder_days" data-notification-reminders>
                        <div class="d-flex align-items-center gap-2">
                            <span class="badge rounded-pill <?= $reminders_on ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= $reminders_on ? 'On' : 'Off' ?></span>
                            <span>Payment reminders and statements</span>
                        </div>
                        <div class="form-text">On their own schedule, in <a href="settings_invoice.php#reminders">Invoices and billing</a>.</div>
                    </div>
                <?php } ?>
            <?= settingsSectionEnd() ?>

            <?php if (smsColumnExists('settings', 'config_sms_client_tickets')) {
                $sms_client = smsClientSettings(); ?>
                <?= settingsSectionStart('texts', 'Texts to clients', 'What ITFlow texts your clients by itself - only to contacts who agreed to texts, on their contact or in the client portal. Texts that would land between ' . date('g A', mktime(SMS_QUIET_FROM, 0)) . ' and ' . date('g A', mktime(SMS_QUIET_UNTIL, 0)) . ' wait for the morning. A reply to one about a ticket goes on the ticket.') ?>
                    <?php if (smsReceiveOnly()) { ?>
                        <div class="alert alert-light border py-2 small" data-notification-no-texting="receive-only"><i class="fas fa-info-circle me-2"></i>Texting is set to Receive only, so none of these go. <a href="text_messaging.php">Text Messaging</a></div>
                    <?php } elseif (!smsReady()) { ?>
                        <div class="alert alert-light border py-2 small" data-notification-no-texting><i class="fas fa-info-circle me-2"></i>Texting isn't set up, so none of these go. <a href="text_messaging.php">Set up texting</a></div>
                    <?php } ?>
                    <?php if ($config_module_enable_ticketing) { ?>
                        <?= settingsSelect('config_sms_client_tickets', $sms_client['config_sms_client_tickets'], settingsFields()['config_sms_client_tickets']['options'], ['icon' => 'fa-life-ring']) ?>
                        <?= settingsSwitch('config_sms_client_visits', $sms_client['config_sms_client_visits'], ['help' => 'When a visit or remote work is booked on their ticket, when it is cancelled, and a reminder the day before.']) ?>
                    <?php } ?>
                    <?php if ($config_module_enable_accounting) { ?>
                        <?= settingsSwitch('config_sms_client_invoices', $sms_client['config_sms_client_invoices'], ['help' => 'Texted with the email, to the people it is emailed to who agreed to texts.']) ?>
                    <?php } ?>
                <?= settingsSectionEnd() ?>
            <?php } ?>

            <?= settingsSaveBar('edit_notification_settings') ?>
        </div>
    </div>
</form>

<?php if (weeklySummaryReady()) { ?>
    <!-- Send me one now - its own form, so the settings above aren't saved with it -->
    <form id="weeklySummaryNow" action="post.php" method="post" hidden>
        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
        <input type="hidden" name="send_weekly_summary_now" value="1">
    </form>
<?php } ?>

<?php
require_once "../includes/footer.php";
