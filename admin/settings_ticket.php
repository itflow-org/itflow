<?php

/*
 * Admin > Settings > Tickets - how tickets are numbered, made from email
 * (cron/ticket_email_parser.php, reading the mailbox in Mail > Receiving),
 * whether clients are emailed about theirs and who the emails about one go to
 * (functions/ticket_mail_thread.php) - the first was in Notifications until
 * 26.12.6 - made
 * from texts (functions/sms.php, once texting is set up in Text Messaging),
 * who hears about new ones, whether AI triages new tickets (functions/ai_ticket.php),
 * how a ticket is worked - who gets it, whether it bills, when a resolved one
 * closes (Assigning, Billing and Closing until 26.12.6) - and how projects
 * are numbered and whether their tickets are kept apart
 * (functions/project_tickets.php). The wording of the emails about a ticket
 * is in Mail > Previews. Saved by edit_ticket_settings
 * (admin/post/settings_ticket.php). Its tabs - Statuses, SLAs and Email Rules
 * - were Admin > Ticket Workflow until 26.12.6 (adminNavGroups()).
 */

require_once "includes/inc_all_admin.php";

echo settingsPageStart('ticket');

?>

<form action="post.php" method="post" autocomplete="off" data-settings-form>
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

    <div class="card itflow-settings-card">
        <div class="card-body">

            <?= settingsSectionStart('numbering', 'Numbering', 'Each ticket gets the next number, after its prefix. A reply by email finds its ticket by it.') ?>
                <?= settingsNumberingFields('ticket', $config_ticket_prefix, $config_ticket_next_number) ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('email', 'Email to ticket', 'An email to your support mailbox becomes a ticket, and a reply to one goes on it - read from the mailbox in <a href="settings_mail.php?tab=receiving">Mail &gt; Receiving</a> each time the Ticket Email Parser job in <a href="cron.php">Maintenance &gt; Cron</a> runs.') ?>
                <?php if ($config_ticket_email_parse && empty($config_imap_provider)) { ?>
                    <div class="alert alert-warning py-2 small" data-ticket-no-mailbox><i class="fas fa-exclamation-triangle me-2"></i>No mailbox is set up in Mail &gt; Receiving, so there is nothing to read.</div>
                <?php } ?>
                <?= settingsSwitch('config_ticket_email_parse', $config_ticket_email_parse) ?>
                <div data-settings-depends-on="config_ticket_email_parse">
                    <?= settingsSwitch('config_ticket_email_parse_unknown_senders', $config_ticket_email_parse_unknown_senders, ['help' => 'From someone who isn\'t a contact, at a domain no client has - otherwise ITFlow leaves those in the mailbox\'s inbox, flagged, so a mailbox shared with other email keeps them.']) ?>
                    <?php // What an email from someone with some subject would become, without sending one (functions/ticket_mail_try.php) ?>
                    <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary ajax-modal" data-modal-url="modals/ticket_mail/ticket_mail_try.php" data-ticket-mail-try><i class="fas fa-vial me-2"></i>Try an Email</button>
                        <span class="small text-body-secondary">What an email from someone would become - a reply, a ticket, or kept for your team to sort - and why. Uses the saved settings.</span>
                    </div>
                    <?php if (mailIgnoreReady() || mailRouteReady()) {
                        $rule_count = count(mailIgnoreRules()) + count(mailRouteRules()); ?>
                        <div class="d-flex flex-wrap align-items-center gap-2 mt-2" data-email-rules-link>
                            <a class="btn btn-sm btn-outline-secondary" href="email_rules.php"><i class="fas fa-route me-2"></i>Email Rules<?= $rule_count ? " ($rule_count)" : '' ?></a>
                            <span class="small text-body-secondary">Send an address's or a domain's new tickets to a client, with a category, priority, agent or template - alerts from a vendor's system, say - or set its email aside: no ticket, and no answer.</span>
                        </div>
                    <?php } ?>
                </div>
            <?= settingsSectionEnd() ?>

            <?php $ticket_mail = ticketMailThreadReady() ? ticketMailSettings() : null; ?>
            <?= settingsSectionStart('emails', 'Emails about a ticket', 'Each has the subject <code>[' . escapeHtml($config_ticket_prefix) . '123] Subject</code>, the same from the first to the last, and carries the headers a mail program keeps a conversation together by - so they stay together in the client\'s inbox, and a reply finds its ticket even when its subject was changed. What each says is in <a href="settings_mail.php?tab=previews">Mail &gt; Previews</a>.') ?>
                <?php if (empty($config_smtp_provider)) { ?>
                    <div class="alert alert-warning py-2 small" data-ticket-no-mail><i class="fas fa-exclamation-triangle me-2"></i>Mail sending is off, so none of these go. <a href="settings_mail.php?tab=sending">Set up sending</a></div>
                <?php } ?>
                <?= settingsSwitch('config_ticket_client_general_notifications', $config_ticket_client_general_notifications, ['help' => 'The contact and CCs on a ticket hear when it is raised, scheduled, resolved and closed, and colleagues when one is raised at their company. Off, they still get the replies an agent sends.']) ?>
                <?php if ($ticket_mail) { ?>
                    <?= settingsSwitch('config_ticket_email_copy', $ticket_mail['copy'] ? 1 : 0, ['help' => 'An email about a ticket goes to its contact with the CCs, and the colleagues who asked for every update, copied in - everyone sees who else has it, and a reply to all reaches them. Off, each gets an email of their own.']) ?>
                    <?= settingsSwitch('config_ticket_email_relay', $ticket_mail['relay'] ? 1 : 0, ['help' => 'When the client replies - by email, text or in the portal - the people an agent\'s reply would go to get it too, with its files, unless it was already to them. By email, only a reply to one of the ticket\'s emails: anyone can put a ticket number in a subject.']) ?>
                <?php } ?>
            <?= settingsSectionEnd() ?>

            <?php if (settingsColumnExists($mysqli, 'config_ticket_sms_parse')) {
                $sms_settings = smsTicketSettings(); ?>
                <?= settingsSectionStart('text', 'Text to ticket', 'A text to your number from one of your contacts becomes a ticket, and a text on a ticket goes on it - texts from anyone else, verification codes and spam wait in Texts instead. Texting is set up in <a href="text_messaging.php">Text Messaging</a>.') ?>
                    <?php if (!smsProvider()) { ?>
                        <div class="alert alert-light border py-2 small" data-ticket-no-texting><i class="fas fa-info-circle me-2"></i>Texting isn't set up yet, so no texts come in.</div>
                    <?php } elseif (smsReceiveOnly()) { ?>
                        <div class="alert alert-light border py-2 small" data-ticket-no-texting="receive-only"><i class="fas fa-info-circle me-2"></i>Texting is set to Receive only - texts come in as below, but nothing is texted back: not the ticket number, and no answer to STOP, START or HELP.</div>
                    <?php } ?>
                    <?= settingsSwitch('config_ticket_sms_parse', intval($sms_settings['config_ticket_sms_parse']), ['help' => 'Off, every text waits in Texts for an agent - STOP, START and HELP are still answered.']) ?>
                    <div data-settings-depends-on="config_ticket_sms_parse">
                        <?= settingsSwitch('config_ticket_sms_unknown_senders', intval($sms_settings['config_ticket_sms_unknown_senders']), ['help' => 'From a number that isn\'t a contact\'s, as a ticket for no client - otherwise those wait in Texts, where an agent opens a ticket from one. Codes and spam wait there either way.']) ?>
                    </div>
                <?= settingsSectionEnd() ?>
            <?php } ?>

            <?= settingsSectionStart('new', 'New tickets', 'Who hears about a ticket as it is raised - in the portal, by email or on a schedule - and whether AI sorts it.') ?>
                <?= settingsInput('config_ticket_new_ticket_notification_email', $config_ticket_new_ticket_notification_email, ['icon' => 'fa-bell', 'type' => 'email', 'maxlength' => 200,
                    'placeholder' => 'techs@company.com', 'help' => 'Each new ticket, and a client\'s reply on a ticket nobody is assigned. A team mailbox or list works best - not the one ITFlow reads tickets from, as each notice would come back as an email. Empty, nobody is emailed, and the admins get those replies in the bell.']) ?>
                <?php if (aiTriageReady()) { ?>
                    <?php if (!getAiModel('Tickets')) { ?>
                        <div class="alert alert-warning py-2 small" data-ticket-ai-no-model><i class="fas fa-exclamation-triangle me-2"></i>AI triage needs an AI model for Tickets, or one for everything - <a href="ai_providers.php">AI Providers</a>.</div>
                    <?php } ?>
                    <?= settingsSelect('config_ticket_ai_triage', aiTriageMode(), aiTriageModes(), ['icon' => 'fa-robot',
                        'help' => 'A ticket from email, the portal or the API is given a category and a priority by AI as it comes in, with a line on what the client needs - within a minute, by the AI Triage job in <a href="cron.php">Maintenance &gt; Cron</a>. Fill in sets the category when the ticket has none, and the priority of an emailed one, since nobody picked it; the rest is suggested. Any ticket can be triaged from its menu too.']) ?>
                <?php } ?>
            <?= settingsSectionEnd() ?>

            <?php // Who gets a ticket nobody has picked up, whether it bills, and when it closes - one section since 26.12.6, three before
            $working_assigns = version_compare((string) CURRENT_DATABASE_VERSION, '4.0.9', '>=');
            $working_bills = !empty($config_module_enable_accounting); ?>
            <?= settingsSectionStart('working', 'Working a ticket', implode(' ', array_filter([
                $working_assigns ? 'Who a ticket goes to when nobody has picked it up.' : '',
                $working_bills ? 'Whether its time bills - whether its timer runs from opening it is each agent\'s own, in their Preferences.' : '',
                'A resolved ticket waits for the client to say it isn\'t, then closes by itself, each night.',
            ]))) ?>
                <?php if ($working_assigns) { ?>
                    <?= settingsSwitch('config_ticket_reply_assigns', ticketReplyAssigns() ? 1 : 0, ['help' => 'The agent who replies to a ticket nobody is assigned to - by email, by text or as a public note - is assigned it, as Assign to me would. An internal note doesn\'t assign it, so a ticket can be looked at, or someone @mentioned on it, without taking it. A ticket already assigned keeps its agent.']) ?>
                <?php } ?>
                <?php if ($working_bills) { ?>
                    <?= settingsSwitch('config_ticket_default_billable', $config_ticket_default_billable, ['help' => 'A new ticket starts billable - each can be changed. How the time is billed is in <a href="settings_invoice.php#billing-time">Invoices and billing</a>.']) ?>
                <?php } ?>
                <?= settingsInput('config_ticket_autoclose_hours', intval($config_ticket_autoclose_hours), ['icon' => 'fa-clock', 'type' => 'number', 'min' => 24, 'max' => 8760, 'required' => true,
                    'suffix' => 'hours', 'help' => 'From when it was last changed. 72 is three days.']) ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('projects', 'Projects', 'Each project gets the next number, after its prefix - and its tickets can be kept apart from the service desk, its dates counting rather than an SLA.') ?>
                <?= settingsNumberingFields('project', $config_project_prefix, $config_project_next_number) ?>
                <?php if (projectTicketsReady()) {
                    $project_tickets = projectTicketsSettings(); ?>
                    <div class="mt-3">
                        <?= settingsSwitch('config_project_tickets_apart', $project_tickets['apart'] ? 1 : 0, ['label' => 'Keep project tickets apart',
                            'help' => 'A ticket in a project is left off the Tickets list\'s usual views - it has a Projects view of its own - the dashboard\'s unassigned count and the Dispatch queue, and has no SLA. Agents still see their own under Mine, in Dispatch\'s Workload and on the calendar. A ticket taken out of its project gets its SLA back, counted from then - and so do they all if this is switched off. On the calendar and Dispatch their bookings are purple, with a dot in the agent\'s own color beside their name.']) ?>
                    </div>
                <?php } ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSaveBar('edit_ticket_settings') ?>
        </div>
    </div>
</form>

<?php
require_once "../includes/footer.php";
