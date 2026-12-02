<?php

/*
 * Admin > Settings > Tickets - how tickets are numbered, made from email
 * (cron/ticket_email_parser.php, reading the mailbox in Mail > Receiving), who
 * the emails about one go to (functions/ticket_mail_thread.php), made
 * from texts (functions/sms.php, once texting is set up in Text Messaging),
 * timed and billed, who hears about new ones, when resolved ones close, and
 * how the tickets page opens, and whether AI triages new tickets
 * (functions/ai_ticket.php). Saved by edit_ticket_settings
 * (admin/post/settings_ticket.php).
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
                    <?php if (mailIgnoreReady()) {
                        $ignored_count = count(mailIgnoreRules()); ?>
                        <div class="d-flex flex-wrap align-items-center gap-2 mt-2" data-ignored-senders-link>
                            <a class="btn btn-sm btn-outline-secondary" href="email_ignored_senders.php"><i class="fas fa-eye-slash me-2"></i>Ignored Senders<?= $ignored_count ? " ($ignored_count)" : '' ?></a>
                            <span class="small text-body-secondary">Addresses and domains whose email is set aside - no ticket, and no answer.</span>
                        </div>
                    <?php } ?>
                    <?php if (mailRouteReady()) {
                        $route_count = count(mailRouteRules()); ?>
                        <div class="d-flex flex-wrap align-items-center gap-2 mt-2" data-routing-rules-link>
                            <a class="btn btn-sm btn-outline-secondary" href="email_routing_rules.php"><i class="fas fa-route me-2"></i>Email Routing<?= $route_count ? " ($route_count)" : '' ?></a>
                            <span class="small text-body-secondary">Send an address's or a domain's new tickets to a client, with a category, priority, agent or template - alerts from a vendor's system, say.</span>
                        </div>
                    <?php } ?>
                </div>
            <?= settingsSectionEnd() ?>

            <?php if (ticketMailThreadReady()) {
                $ticket_mail = ticketMailSettings(); ?>
                <?= settingsSectionStart('emails', 'Emails about a ticket', 'Each has the subject <code>[' . escapeHtml($config_ticket_prefix) . '123] Subject</code>, the same from the first to the last, and carries the headers a mail program keeps a conversation together by - so they stay together in the client\'s inbox, and a reply finds its ticket even when its subject was changed.') ?>
                    <?= settingsSwitch('config_ticket_email_copy', $ticket_mail['copy'] ? 1 : 0, ['help' => 'An email about a ticket goes to its contact with the CCs, and the colleagues who asked for every update, copied in - everyone sees who else has it, and a reply to all reaches them. Off, each gets an email of their own.']) ?>
                    <?= settingsSwitch('config_ticket_email_relay', $ticket_mail['relay'] ? 1 : 0, ['help' => 'When the client replies - by email, text or in the portal - the people an agent\'s reply would go to get it too, with its files, unless it was already to them. By email, only a reply to one of the ticket\'s emails: anyone can put a ticket number in a subject.']) ?>
                    <?php if (ticketReplySendReady()) {
                        $reply_send = ticketReplySendSettings();
                        $ticket_from = strtolower(trim((string) emailFrom('ticket')['email']));
                        if (!$reply_send['parse'] || $reply_send['reads'] === '') {
                            $reply_to_help = 'Nothing to do now - email to ticket isn\'t reading a mailbox.';
                        } elseif ($reply_send['reads'] === $ticket_from) {
                            $reply_to_help = 'Nothing to do now - ticket emails are from <strong>' . escapeHtml($ticket_from) . '</strong>, the mailbox ITFlow reads.';
                        } else {
                            $reply_to_help = 'Ticket emails are from <strong>' . escapeHtml($ticket_from ?: 'the system mailbox') . '</strong>. On, they ask for replies at <strong>' . escapeHtml($reply_send['reads'])
                                . '</strong>, the mailbox ITFlow reads (Reply-To), so a reply isn\'t lost on an address nobody reads. Turn it off if ' . escapeHtml($ticket_from ?: 'that address') . ' already comes to that mailbox and you\'d rather clients only saw it.';
                        } ?>
                        <?= settingsSelect('config_ticket_reply_undo_seconds', ticketReplyUndoSeconds(), TICKET_REPLY_UNDO_CHOICES, ['icon' => 'fa-undo-alt',
                            'help' => 'An emailed or texted reply waits this long on the ticket page, with Undo, before it goes - Undo leaves it in the reply box to change. Nothing about it happens until then.']) ?>
                        <?= settingsSwitch('config_ticket_reply_to_read', $reply_send['reply_to_read'] ? 1 : 0, ['help' => $reply_to_help]) ?>
                    <?php } ?>
                <?= settingsSectionEnd() ?>
            <?php } ?>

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
                        <?= settingsSwitch('config_ticket_sms_acknowledge', intval($sms_settings['config_ticket_sms_acknowledge']), ['help' => 'The first text of a new ticket is answered with its number, so they know it landed and that replying adds to it.']) ?>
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

            <?php if (version_compare((string) CURRENT_DATABASE_VERSION, '4.0.9', '>=')) { ?>
                <?= settingsSectionStart('assigning', 'Assigning', 'Who a ticket goes to when nobody has picked it up.') ?>
                    <?= settingsSwitch('config_ticket_reply_assigns', ticketReplyAssigns() ? 1 : 0, ['help' => 'The agent who replies to a ticket nobody is assigned to - by email, by text or as a public note - is assigned it, as Assign to me would. An internal note doesn\'t assign it, so a ticket can be looked at, or someone @mentioned on it, without taking it. A ticket already assigned keeps its agent.']) ?>
                <?= settingsSectionEnd() ?>
            <?php } ?>

            <?= settingsSectionStart('time', 'Time and billing', 'How time on a ticket starts, and whether it bills.') ?>
                <?= settingsSwitch('config_ticket_timer_autostart', $config_ticket_timer_autostart, ['help' => 'The timer runs from opening a ticket, rather than from pressing start. A reply or note puts the time on it and stops the timer - press start to time more, and it starts again the next time the ticket is opened.']) ?>
                <?php if ($config_module_enable_accounting) { ?>
                    <?= settingsSwitch('config_ticket_default_billable', $config_ticket_default_billable, ['help' => 'A new ticket starts billable - each can be changed. How the time is billed is in <a href="settings_invoice.php#billing-time">Invoices and billing</a>.']) ?>
                <?php } ?>
            <?= settingsSectionEnd() ?>

            <?php if (quickTicketReady()) {
                $quick = quickTicketSettings(); ?>
                <?= settingsSectionStart('quick', 'Quick tickets', 'The <i class="fas fa-plus-circle"></i> in the top bar - the client, the contact and the issue, for a call or a walk-up. It shows the contact\'s tickets still open first, so the same problem isn\'t raised twice. These are what a quick ticket starts with.', 'quick') ?>
                    <?= settingsSwitch('config_quick_ticket_on', $quick['on'] ? 1 : 0, ['help' => 'For everyone who can make tickets.']) ?>
                    <div data-settings-depends-on="config_quick_ticket_on">
                        <?= settingsSelect('config_quick_ticket_assign', $quick['assign'], quickTicketAssignChoices(), ['icon' => 'fa-user-check', 'search' => true,
                            'help' => 'The window has an "Assign it to ..." switch, to change it for one ticket.']) ?>
                        <?= settingsSelect('config_quick_ticket_status', $quick['status'], quickTicketStatusChoices(), ['icon' => 'fa-info-circle']) ?>
                        <?= settingsSelect('config_quick_ticket_priority', $quick['priority'], ['Low' => 'Low', 'Medium' => 'Medium', 'High' => 'High', 'Urgent' => 'Urgent'], ['icon' => 'fa-thermometer-half',
                            'help' => 'The window can change it for one ticket. Its SLA follows the priority, as any ticket\'s does.']) ?>
                        <?= settingsSelect('config_quick_ticket_category', $quick['category'], [], ['icon' => 'fa-layer-group', 'search' => true,
                            'options_html' => '<option value="0"' . ($quick['category'] ? '' : ' selected') . '>- Not categorized -</option>' . categoryOptionsHtml('Ticket', $quick['category'] ?: null)]) ?>
                        <?php if ($config_module_enable_accounting) { ?>
                            <?= settingsSelect('config_quick_ticket_billable', $quick['billable'], QUICK_TICKET_BILLABLE, ['icon' => 'fa-dollar-sign']) ?>
                        <?php } ?>
                        <?= settingsSelect('config_quick_ticket_timer', $quick['timer'], QUICK_TICKET_TIMER, ['icon' => 'fa-stopwatch',
                            'help' => 'It runs on the ticket page, as a ticket\'s timer does, until the time goes on a reply.']) ?>
                        <?= settingsSwitch('config_quick_ticket_primary', $quick['primary'] ? 1 : 0, ['help' => 'Off, the contact starts empty, to be picked.']) ?>
                        <?= settingsSwitch('config_quick_ticket_open_tickets', $quick['open_tickets'] ? 1 : 0, ['help' => 'Not resolved or closed - with Work on this one, to go to one instead.']) ?>
                        <?= settingsSwitch('config_quick_ticket_email_client', $quick['email_client'] ? 1 : 0, ['help' => 'The "ticket created" email, as New Ticket sends it.'
                            . (intval($config_ticket_client_general_notifications) === 1 ? '' : ' Emails to clients are off in <a href="settings_notification.php">Notifications</a>, so none goes either way.')]) ?>
                    </div>
                <?= settingsSectionEnd() ?>
            <?php } ?>

            <?php if (ticketStatusReplyReady()) {
                // The statuses that send it now (Admin > Ticket Statuses)
                $assigned_sent_by = array_column(array_filter(ticketStatusesAll(), function ($status) {
                    return intval($status['ticket_status_first_response']) === 2 && intval($status['ticket_status_active']) === 1;
                }), 'ticket_status_name'); ?>
                <?= settingsSectionStart('messages', 'Messages to clients', 'Sent for you as a ticket moves along. Words in square brackets are filled in from the ticket - <code>[Ticket]</code>, <code>[Subject]</code>, <code>[Contact]</code>, <code>[First Name]</code>, <code>[Client]</code>, <code>[Agent]</code>, <code>[Ticket Link]</code>, <code>[Date]</code> and the others canned responses take. The email greets each person by name, so the message needn\'t.', 'messages') ?>
                    <?= settingsTextarea('config_ticket_assigned_message', ticketAssignedMessage(), ['rows' => 5, 'maxlength' => 5000,
                        'help' => 'Emailed to the contact and CCs when an agent moves a ticket nobody has answered yet into a status that counts as the first response by emailing the client - set in <a href="ticket_statuses.php">Ticket Statuses</a>. It is kept on the ticket as a public note. <code>[Agent]</code> is who it is assigned to. '
                            . ($assigned_sent_by ? 'Sent on moving into <strong>' . escapeHtml(implode(', ', $assigned_sent_by)) . '</strong>.' : 'No status sends it yet.')]) ?>
                    <?php if (ticketNoResponseReady()) { ?>
                        <?= settingsTextarea('config_ticket_no_response_message', ticketNoResponseMessage(), ['rows' => 7, 'maxlength' => 5000,
                            'help' => 'For a client who never answered: the arrow beside a ticket\'s Resolve button has <strong>Resolve - No Response</strong>, which sends this - changed for the ticket first, if need be - in place of the usual "resolved" words, resolves it, and closes it later without asking how we did. <code>[Agent]</code> is whoever sends it.']) ?>
                    <?php } ?>
                <?= settingsSectionEnd() ?>
            <?php } ?>

            <?= settingsSectionStart('closing', 'Closing', 'A resolved ticket waits for the client to say it isn\'t, then closes by itself, each night.') ?>
                <?= settingsInput('config_ticket_autoclose_hours', intval($config_ticket_autoclose_hours), ['icon' => 'fa-clock', 'type' => 'number', 'min' => 24, 'max' => 8760, 'required' => true,
                    'suffix' => 'hours', 'help' => 'From when it was last changed. 72 is three days.']) ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('page', 'The tickets page', 'How it opens for everyone, and what the board lets them do.') ?>
                <?= settingsSelect('config_ticket_default_view', intval($config_ticket_default_view), [0 => 'A list', 1 => 'A compact list', 2 => 'A board (kanban)'], ['icon' => 'fa-eye']) ?>
                <?= settingsSwitch('config_ticket_ordering', $config_ticket_ordering, ['help' => 'Tickets are dragged into order in a column. Off, a column is in order of priority, then number.']) ?>
                <?= settingsSwitch('config_ticket_moving_columns', $config_ticket_moving_columns, ['help' => 'The board\'s columns are dragged into another order.']) ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSaveBar('edit_ticket_settings') ?>
        </div>
    </div>
</form>

<?php
require_once "../includes/footer.php";
