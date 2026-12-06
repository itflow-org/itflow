<?php

/*
 * Admin > Settings > Invoices and billing - how invoices and recurring
 * invoices are numbered, the rates and terms a client is billed on without a
 * contract, what each invoice shows, late fees, invoices paid
 * online, who hears of one paid or a quote answered, payment reminders and
 * statements (cron/nightly_tasks.php),
 * how ticket time, billable expenses and trips are billed, what agents
 * are paid back for driving, and the accounts payments and expenses start
 * with - Rates and terms and Accounts were the Defaults page until 26.12.6. The
 * payment methods they start with are made the default in Admin > Payment
 * Methods. Saved by edit_invoice_settings
 * (admin/post/settings_invoice.php). The sections the rest of ITFlow links
 * to keep their anchors - #rates, #accounts, #reminders, #billing-time,
 * #billable-expenses and #mileage.
 */

require_once "includes/inc_all_admin.php";

$company = settingsCurrent(['company_tax_id'], 'companies');

$reminder_rules = billingReminderRules();
$reminder_before = implode(', ', array_reverse(array_map('abs', array_filter($reminder_rules['days'], function ($day) { return $day < 0; }))));
$reminder_after = implode(', ', array_filter($reminder_rules['days'], function ($day) { return $day > 0; }));
$reminder_on_due = settingsChecked('reminder_on_due', in_array(0, $reminder_rules['days'], true));

$time_rules = billingTimeRules();
$trip_rules = tripRules();

// Accounts in use, and any saved one since archived - so saving doesn't lose it
$saved_accounts = array_map('intval', [$config_default_payment_account, $config_default_expense_account]);
$accounts = [0 => '- None -'];
$sql = mysqli_query($mysqli, "SELECT account_id, account_name, account_archived_at FROM accounts
    WHERE account_archived_at IS NULL OR account_id IN (" . implode(',', $saved_accounts) . ") ORDER BY account_name ASC");
while ($row = mysqli_fetch_assoc($sql)) {
    $accounts[intval($row['account_id'])] = $row['account_name'] . ($row['account_archived_at'] ? ' (archived)' : '');
}
$method_defaults = paymentMethodDefaults();

$decimal = function ($value, $places) {
    return $value > 0 ? rtrim(rtrim(number_format($value, $places, '.', ''), '0'), '.') : '';
};

echo settingsPageStart('invoice');

?>

<form action="post.php" method="post" autocomplete="off" data-settings-form>
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

    <div class="card itflow-settings-card">
        <div class="card-body">

            <?= settingsSectionStart('numbering', 'Numbering', 'Each invoice gets the next number, after its prefix - one a recurring invoice makes too. Recurring invoices are numbered on their own.') ?>
                <div class="fw-semibold small mb-2">Invoices</div>
                <?= settingsNumberingFields('invoice', $config_invoice_prefix, $config_invoice_next_number) ?>
                <div class="fw-semibold small mt-4 mb-2">Recurring invoices</div>
                <?= settingsNumberingFields('recurring_invoice', $config_recurring_invoice_prefix, $config_recurring_invoice_next_number) ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('rates', 'Rates and terms', 'What a client is billed on when no contract in force sets it - a client has no rates or terms of its own; its contract\'s apply.'
                . ($config_module_enable_ticketing ? ' The SLAs are in <a href="sla.php">SLAs</a>.' : '')) ?>
                <div class="row g-3">
                    <div class="col-md-6"><?= settingsSelect('config_default_net_terms', intval($config_default_net_terms), settingsNetTerms(), ['icon' => 'fa-calendar-check',
                        'help' => 'When an invoice is due.']) ?></div>
                    <div class="col-md-6"><?= settingsInput('config_default_hourly_rate', number_format(floatval($config_default_hourly_rate), 2, '.', ''), ['icon' => 'fa-clock', 'inputmode' => 'decimal',
                        'placeholder' => '0.00', 'suffix' => escapeHtml($session_company_currency) . ' an hour', 'help' => 'What time bills at.']) ?></div>
                    <?php if (billingAfterHoursReady()) {
                        $after_hours_saved = billingDefaults()['after_hours']; ?>
                        <div class="col-md-6"><?= settingsInput('config_default_after_hours_rate', $after_hours_saved > 0 ? number_format($after_hours_saved, 2, '.', '') : '', ['icon' => 'fa-moon', 'inputmode' => 'decimal',
                            'placeholder' => 'The hourly rate', 'suffix' => escapeHtml($session_company_currency) . ' an hour',
                            'help' => 'What time bills at on a ticket opened outside the business days and hours in SLAs. Empty, the hourly rate.']) ?></div>
                    <?php } ?>
                </div>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('invoice', 'On the invoice', 'What every invoice shows - on the page, the PDF and the client portal.') ?>
                <?= settingsTextarea('config_invoice_footer', $config_invoice_footer, ['rows' => 5, 'maxlength' => 65000, 'help' => 'Plain text - each new line is kept. Payment terms, bank details, the late fee.']) ?>
                <div class="itflow-settings-note mt-2" data-tax-id-note><i class="fas fa-fw fa-balance-scale me-1 text-body-secondary"></i><?= trim((string) $company['company_tax_id']) !== ''
                    ? 'Your tax ID, ' . escapeHtml($company['company_tax_id']) . ', is under your address - from <a href="settings_company.php#setting=company_tax_id">Company details</a>, where it is changed or taken off.'
                    : 'Your tax ID goes under your address once there is one in <a href="settings_company.php#setting=company_tax_id">Company details</a>.' ?></div>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('late-fees', 'Late fees', 'A percent of what is still owed, added as a line of its own every 30 days late - by the nightly job, while there are payment reminders.') ?>
                <?php if (floatval($config_invoice_late_fee_percent) > 0 && !$reminder_rules['enabled']) { ?>
                    <div class="alert alert-warning py-2 small" data-late-fee-no-reminders><i class="fas fa-exclamation-triangle me-2"></i>There are no payment reminders, so no late fee is added.</div>
                <?php } ?>
                <?= settingsInput('config_invoice_late_fee_percent', $decimal(floatval($config_invoice_late_fee_percent), 2) ?: '0', ['icon' => 'fa-percent', 'type' => 'number', 'min' => 0, 'max' => 100, 'step' => '0.01',
                    'label' => 'Each late fee', 'suffix' => '% of what is owed', 'help' => '0 for none. Say so in the footer above, so a client knows before it comes.']) ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('paid', 'Paid online', 'When a client pays an invoice by card - in the client portal or from the link in its email - through a provider in <a href="payment_providers.php">Payment providers</a>. A lead that pays an invoice in full, however it is paid, becomes a client, and a ticket linked to it that is On Hold opens again. A month before a card on autopay runs out, and again in the month it does, the client is emailed a link to add their new card.') ?>
                <div class="itflow-settings-field">
                    <div class="itflow-settings-note" data-card-payments><?= paymentProviderSummaryHtml() ?></div>
                </div>
                <?php if (settingsColumnExists($mysqli, 'config_invoice_offer_autopay')) { ?>
                    <?= settingsSwitch('config_invoice_offer_autopay', settingsCurrent(['config_invoice_offer_autopay'])['config_invoice_offer_autopay'],
                        ['help' => 'An invoice from a recurring invoice without autopay gets a Set up autopay button, in its email and on its page. The client agrees, adds a card through Stripe with no sign-in, and each invoice after that is charged on its due date. Turn it off for one recurring invoice on its page.']) ?>
                <?php } ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('notices', 'Billing notices', 'Your team is emailed when a client pays an invoice online, or accepts or declines a quote - in the client portal, or from the link in its email.') ?>
                <?= settingsInput('config_billing_notification_email', billingNoticeEmail('paid') ?: billingNoticeEmail('quote'), ['icon' => 'fa-bell', 'type' => 'email', 'maxlength' => 200,
                    'placeholder' => 'billing@company.com', 'help' => 'A shared mailbox or list works best. Empty, nobody is emailed - the payment is still recorded, and the quote still shows the answer.']) ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('reminders', 'Reminders and statements', 'Reminders go to each client\'s primary and billing contacts while an invoice is still owed, with a button to view and pay it, and its PDF. After the last day below they go every ' . BILLING_REMINDER_REPEAT . ' days until it is paid. No days, no reminders. A client can be left out of reminders and statements on the Billing tab of its Edit window.', 'reminders') ?>
                <div class="itflow-settings-field" data-reminder-fields>
                    <div class="row g-3">
                        <div class="col-md-6"><?= settingsInput('reminder_before', $reminder_before, ['icon' => 'fa-hourglass-start', 'maxlength' => 60, 'label' => 'Before it is due', 'suffix' => 'days',
                            'placeholder' => 'None - or 3, or 3, 7', 'help' => 'Up to 60 days before.']) ?></div>
                        <div class="col-md-6"><?= settingsInput('reminder_after', $reminder_after, ['icon' => 'fa-exclamation-circle', 'maxlength' => 120, 'label' => 'After it is due', 'suffix' => 'days late',
                            'placeholder' => 'None - or 7, 14, 30']) ?></div>
                        <div class="col-md-6">
                            <div class="itflow-settings-field" data-setting="reminder_on_due" id="setting-reminder_on_due">
                                <div class="form-check form-switch mb-0">
                                    <input type="checkbox" class="form-check-input" role="switch" name="reminder_on_due" value="1" id="settingsReminderOnDue"<?= $reminder_on_due ? ' checked' : '' ?>>
                                    <label class="form-check-label" for="settingsReminderOnDue">And on the due date</label>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="itflow-settings-note mt-3"><i class="fas fa-fw fa-bell me-1 text-body-secondary"></i>Reminders go <strong data-reminder-summary><?= escapeHtml(billingReminderScheduleText($reminder_rules)) ?></strong>. An invoice a recurring autopay charges on its due date isn't reminded before then. A client with more than one invoice late gets one reminder listing all they owe, on the days of the oldest.</div>
                </div>

                <?= settingsSwitch('config_statement_monthly', $reminder_rules['statement_monthly'], ['id' => 'settingsStatements',
                    'label' => 'Email a statement on the 1st of each month to every client with a balance', 'help' => 'Their open invoices, how late each is and what is owed, as a PDF too.']) ?>

                <script>
                (function () {
                    // The schedule in words as it is typed - the same as billingReminderScheduleText()
                    var form = document.currentScript.closest('form');
                    var summary = form.querySelector('[data-reminder-summary]');
                    function days(name) {
                        var seen = {};
                        return String(form.querySelector('[name="' + name + '"]').value).split(/[\s,;]+/).map(Number).filter(function (n) {
                            var ok = n > 0 && n <= 365 && Math.floor(n) === n && !seen[n];
                            seen[n] = true;
                            return ok;
                        }).sort(function (a, b) { return a - b; });
                    }
                    function list(numbers) {
                        return numbers.length > 1 ? numbers.slice(0, -1).join(', ') + ' and ' + numbers[numbers.length - 1] : String(numbers[0]);
                    }
                    function update() {
                        var before = days('reminder_before').filter(function (n) { return n <= 60; });
                        var after = days('reminder_after');
                        var onDue = form.querySelector('[name="reminder_on_due"]').checked;
                        var repeat = <?= BILLING_REMINDER_REPEAT ?>;
                        var parts = [];
                        if (before.length) {
                            parts.push(list(before) + ' day' + (before.length === 1 && before[0] === 1 ? '' : 's') + ' before it is due');
                        }
                        if (onDue) {
                            parts.push('on the due date');
                        }
                        if (after.length) {
                            parts.push(list(after) + ' day' + (after.length === 1 && after[0] === 1 ? '' : 's') + ' late');
                        }
                        if (parts.length) {
                            parts.push((parts.length ? 'then ' : '') + 'every ' + repeat + ' day' + (repeat === 1 ? '' : 's') + (after.length || onDue ? '' : ' after it is due') + ' until it is paid');
                        }
                        summary.textContent = parts.length ? parts.join(', ') : 'never';
                    }
                    form.addEventListener('input', update);
                    form.addEventListener('change', update);
                    form.addEventListener('settings:reset', update);
                    update();
                })();
                </script>
            <?= settingsSectionEnd() ?>

            <?php if ($config_module_enable_ticketing) { ?>
            <?= settingsSectionStart('time', 'Billing time', 'How the time logged on a billable ticket becomes hours on an invoice - in Unbilled Time, a ticket\'s Invoice window and Add Tickets. Each ticket\'s time is rounded once, as a whole, and billed at the client\'s hourly rate, or the one in <a href="#setting=config_default_hourly_rate">Rates and terms</a> when the client has none.', 'billing-time') ?>
                <div class="row g-3">
                    <div class="col-md-6"><?= settingsSelect('config_time_increment', $time_rules['increment'], billingTimeIncrements(), ['icon' => 'fa-stopwatch', 'label' => 'Round to']) ?></div>
                    <div class="col-md-6"><?= settingsSelect('config_time_rounding', $time_rules['rounding'], ['nearest' => 'To the nearest - under half a step rounds down', 'up' => 'Always up - any part of a step bills the whole step'],
                        ['icon' => 'fa-sort-amount-up']) ?></div>
                    <div class="col-md-6"><?= settingsSelect('config_time_minimum', $time_rules['minimum'], [0 => 'No minimum', 15 => '15 minutes', 30 => '30 minutes', 60 => '1 hour', 120 => '2 hours'],
                        ['icon' => 'fa-arrow-down', 'help' => 'Once it has any time logged. A ticket with none bills nothing unless the hours are typed.']) ?></div>
                    <div class="col-md-6"><?= settingsInput('config_time_item_name', $time_rules['item_name'], ['icon' => 'fa-cube', 'maxlength' => 200, 'required' => true, 'label' => 'Invoice line',
                        'placeholder' => 'Support [Hourly]', 'help' => 'The ticket number, subject and date go in its description.']) ?></div>
                </div>
            <?= settingsSectionEnd() ?>
            <?php } ?>

            <?= settingsSectionStart('expenses', 'Billable expenses', 'An expense for a client can be billed on to them - it waits in Unbilled Time and goes on their invoice at what it cost, less any refund, plus a markup. A recurring expense can be billed on each time it records one.', 'billable-expenses') ?>
                <div class="row g-3">
                    <div class="col-md-6"><?= settingsInput('config_expense_markup', rtrim(rtrim(number_format(expenseMarkupDefault(), 2, '.', ''), '0'), '.'), ['icon' => 'fa-percent', 'inputmode' => 'decimal', 'label' => 'Markup to start with',
                        'placeholder' => '0', 'suffix' => '%', 'help' => '0 bills it at cost. Each expense can have its own.']) ?></div>
                </div>
            <?= settingsSectionEnd() ?>

            <?php if (moduleOn('trips')) { ?>
            <?= settingsSectionStart('mileage', 'Trips and mileage', 'An agent driving their own vehicle is paid back for the distance: Pay Mileage on the Trips page makes their trips a mileage expense they paid personally, to pay back with Reimburse - under the expense category Mileage and the vendor Mileage, made the first time if you have neither. A trip for a client can be billed to them from Unbilled Time, beside their tickets and expenses.', 'mileage') ?>
                <div class="row g-3">
                    <div class="col-md-6"><?= settingsSelect('config_mileage_unit', $trip_rules['unit'], ['mi' => 'Miles', 'km' => 'Kilometers'], ['icon' => 'fa-ruler',
                        'help' => 'For every trip, the rates below and the reports. Distances already logged aren\'t converted.']) ?></div>
                    <div class="col-md-6"><?= settingsInput('config_mileage_rate', $decimal($trip_rules['rate'], 4), ['icon' => 'fa-hand-holding-usd', 'inputmode' => 'decimal', 'label' => 'Paid back a ' . tripUnitOne(),
                        'placeholder' => '0.70', 'help' => 'For driving their own vehicle - your reimbursement rate, such as the IRS standard mileage rate. Empty turns paying back off.']) ?></div>
                </div>

                <div class="fw-semibold small mt-4 mb-2">Billing trips</div>
                <div class="row g-3">
                    <div class="col-md-6"><?= settingsInput('config_trip_charge', $trip_rules['charge'] > 0 ? number_format($trip_rules['charge'], 2, '.', '') : '', ['icon' => 'fa-dollar-sign', 'inputmode' => 'decimal',
                        'placeholder' => '0.00', 'help' => 'What each billable trip bills to start with.']) ?></div>
                    <div class="col-md-6"><?= settingsInput('config_trip_bill_rate', $decimal($trip_rules['bill_rate'], 4), ['icon' => 'fa-road', 'inputmode' => 'decimal', 'label' => 'Billed a ' . tripUnitOne(),
                        'placeholder' => '0.00', 'help' => 'For the whole trip, there and back.']) ?></div>
                    <div class="col-md-6"><?= settingsInput('config_trip_included', $decimal($trip_rules['included'], 1), ['icon' => 'fa-route', 'inputmode' => 'decimal', 'label' => 'The charge covers the first',
                        'placeholder' => '0', 'suffix' => tripUnit(true), 'help' => 'The rate bills only the distance beyond it. Empty bills all of it.']) ?></div>
                    <div class="col-md-6"><?= settingsInput('config_trip_item_name', $trip_rules['item_name'], ['icon' => 'fa-cube', 'maxlength' => 200, 'required' => true, 'label' => 'Invoice line',
                        'placeholder' => 'Travel', 'help' => 'What it was for, the route, date and distance go in its description.']) ?></div>
                </div>
                <div class="itflow-settings-note mt-3" data-trip-rule><?= tripBillingOn() ? 'A trip bills ' . escapeHtml(tripBillRuleText()) . '.' : 'With no charge and no rate, trips aren\'t billed.' ?> The price can be changed in Unbilled Time before it goes on.</div>
            <?= settingsSectionEnd() ?>
            <?php } ?>

            <?= settingsSectionStart('accounts', 'Accounts', 'The account a payment goes into and an expense comes out of, to start with - each can be changed as it is entered. A transfer starts with the accounts of the last one.') ?>
                <div class="row g-3">
                    <div class="col-md-6"><?= settingsSelect('config_default_payment_account', intval($config_default_payment_account), $accounts, ['icon' => 'fa-piggy-bank', 'search' => true]) ?></div>
                    <div class="col-md-6"><?= settingsSelect('config_default_expense_account', intval($config_default_expense_account), $accounts, ['icon' => 'fa-shopping-cart', 'search' => true]) ?></div>
                </div>
                <div class="form-text mt-2" data-default-methods>
                    <?php if (!moduleOn('bookkeeping')) { ?>With Bookkeeping off, payments go into the payment account and expenses come out of the expense account. <?php } ?>
                    <?= $method_defaults['in'] !== '' ? 'Payments start as <strong>' . escapeHtml($method_defaults['in']) . '</strong>' : 'No payment method is picked for payments to start with' ?>,
                    <?= $method_defaults['out'] !== '' ? 'expenses as <strong>' . escapeHtml($method_defaults['out']) . '</strong>' : 'none for expenses' ?> -
                    make one the default for either in <a href="payment_methods.php">Payment Methods</a>.
                </div>
            <?= settingsSectionEnd() ?>

            <?= settingsSaveBar('edit_invoice_settings') ?>
        </div>
    </div>
</form>

<?php
require_once "../includes/footer.php";
