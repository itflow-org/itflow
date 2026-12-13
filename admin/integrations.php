<?php

/*
 * Admin > Integrations - what ITFlow connects to, one card each: payment providers, AI
 * providers, text messaging, RMM providers, network platforms, phone systems, warranty
 * lookup and identity providers, each saying whether it is set up and what with
 * (integrationsOverview(), functions/settings.php). Each card opens its page, a tab
 * here too (adminNavGroups()). One that belongs to a module that is off isn't here.
 */

require_once "includes/inc_all_admin.php";

$cards = integrationsOverview();
$tones = ['on' => 'text-bg-success', 'off' => 'text-bg-secondary', 'none' => 'bg-body-tertiary text-body border'];
$words = ['on' => 'Set up', 'off' => 'Off', 'none' => 'Not set up'];
$set_up = count(array_filter($cards, function ($card) {
    return $card['state'] === 'on';
}));

?>

<?= adminNavGroupTabsHtml('integrations') ?>

<div class="itflow-settings-head" data-integrations>
    <div class="itflow-settings-head-icon"><i class="fas fa-fw fa-plug"></i></div>
    <div class="flex-grow-1 min-w-0">
        <h1 class="h4 mb-1">Integrations</h1>
        <p class="text-body-secondary mb-0">What ITFlow connects to - <?= $set_up ?> of <?= count($cards) ?> set up. Each opens its page, also a tab above.</p>
    </div>
</div>

<div class="itflow-settings-tiles mb-4">
    <?php foreach ($cards as $card) { ?>
        <a href="<?= escapeHtml($card['file']) ?>" class="itflow-settings-tile" data-integration="<?= escapeHtml(basename($card['file'], '.php')) ?>" data-integration-state="<?= $card['state'] ?>">
            <span class="itflow-settings-tile-icon"><i class="fas fa-fw <?= escapeHtml($card['icon']) ?>"></i></span>
            <span class="min-w-0">
                <span class="itflow-settings-tile-title d-flex flex-wrap align-items-center gap-2">
                    <?= escapeHtml($card['label']) ?>
                    <span class="badge rounded-pill fw-normal <?= $tones[$card['state']] ?>"><?= $words[$card['state']] ?></span>
                </span>
                <span class="itflow-settings-tile-about"><?= escapeHtml($card['about']) ?></span>
                <?php if ($card['now'] !== '') { ?>
                    <span class="itflow-settings-tile-now"><?= escapeHtml($card['now']) ?></span>
                <?php } ?>
            </span>
        </a>
    <?php } ?>
</div>

<?php
require_once "../includes/footer.php";
