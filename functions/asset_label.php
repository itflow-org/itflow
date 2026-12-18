<?php

/*
 * Asset labels - a tag to stick on a device: its name and serial number, a QR code that opens it
 * in ITFlow or a barcode of its label code (ASSET-12, which search finds), and what Admin > Settings
 * > Company details > Branding puts on every label - your logo, name, phone and support email
 * (database 4.8.7). A PDF of a sheet of labels, or of one label a page for a label printer -
 * Print Label on the asset and Bulk Action > Print Labels on the assets list
 * (agent/modals/asset/asset_labels.php, print_asset_labels in agent/post/asset.php).
 */

/*
 * What it prints on, in millimetres. A sheet's labels are counted across, then down, from its
 * margin (left, top), a pitch apart (across, down); a label printer's are a page each.
 */
const ASSET_LABEL_FORMATS = [
    'letter_30' => ['name' => 'Letter sheet of 30', 'size' => '2⅝ × 1 in', 'fits' => 'Avery 5160',
        'page' => [215.9, 279.4], 'label' => [66.675, 25.4], 'across' => 3, 'down' => 10, 'margin' => [4.7625, 12.7], 'pitch' => [69.85, 25.4]],
    'a4_21' => ['name' => 'A4 sheet of 21', 'size' => '63.5 × 38.1 mm', 'fits' => 'Avery L7160',
        'page' => [210, 297], 'label' => [63.5, 38.1], 'across' => 3, 'down' => 7, 'margin' => [7.21, 15.15], 'pitch' => [66.04, 38.1]],
    'roll_57x32' => ['name' => 'Label printer', 'size' => '57 × 32 mm', 'fits' => 'Dymo 30334', 'label' => [57, 32]],
    'roll_62x29' => ['name' => 'Label printer', 'size' => '62 × 29 mm', 'fits' => 'Brother DK-1209', 'label' => [62, 29]],
];

const ASSET_LABEL_CODES = ['qr' => 'QR code', 'barcode' => 'Barcode', 'none' => 'No code'];

const ASSET_LABEL_FONT = 'dejavusanscondensed';

/* Line height, as a share of the type size */
const ASSET_LABEL_LINE = 1.15;

/** Whether the 4.8.7 update has run - the switches for what goes on every label. */
function assetLabelsReady() {
    return defined('CURRENT_DATABASE_VERSION') && version_compare(CURRENT_DATABASE_VERSION, '4.8.7', '>=');
}

/** What an asset's barcode holds - ASSET-12. Searched for, it finds the asset (assetLabelCodeId()). */
function assetLabelCode($asset_id) {
    return 'ASSET-' . intval($asset_id);
}

/** The asset a search is for when it is a label's code, as a scanner types it - 12 for ASSET-12 - else 0. */
function assetLabelCodeId($text) {
    return preg_match('/^\s*asset-(\d{1,10})\s*$/i', (string) $text, $match) ? intval($match[1]) : 0;
}

/** The support email on a label - the address tickets come in on, where they come in by email, else the company's. */
function assetLabelSupportEmail() {
    global $config_ticket_email_parse, $config_ticket_from_email;
    $mailbox = trim((string) $config_ticket_from_email);
    return intval($config_ticket_email_parse) === 1 && $mailbox !== '' ? $mailbox : trim((string) (billingCompany()['company_email'] ?? ''));
}

/** What goes on every label beside the asset - the wide logo's file, the company's name, phone and support email - each '' when switched off or not there. */
function assetLabelCompany() {
    $on = assetLabelsReady() ? settingsCurrent(['config_asset_label_logo', 'config_asset_label_name', 'config_asset_label_phone', 'config_asset_label_email']) : [];
    $company = billingCompany();
    return [
        'logo' => !empty($on['config_asset_label_logo']) ? $company['logo_path'] : '',
        'name' => !empty($on['config_asset_label_name']) ? trim((string) ($company['company_name'] ?? '')) : '',
        'phone' => !empty($on['config_asset_label_phone']) ? $company['phone_display'] : '',
        'email' => !empty($on['config_asset_label_email']) ? assetLabelSupportEmail() : '',
    ];
}

/**
 * Labels for $assets (each with asset_id, asset_name, asset_serial and asset_client_id), in that
 * order, as a PDF for billingPdfSend(): on $format (ASSET_LABEL_FORMATS) with $code
 * (ASSET_LABEL_CODES), a sheet's labels before $start left for a sheet already used.
 */
function assetLabelsPdf(array $assets, $format, $code, $start = 1) {
    require_once dirname(__DIR__) . '/libs/TCPDF/tcpdf.php';
    require_once dirname(__DIR__) . '/libs/TCPDF/tcpdf_barcodes_1d.php';

    $paper = ASSET_LABEL_FORMATS[$format];
    [$width, $height] = $paper['label'];
    $sheet = isset($paper['page']);
    $per_page = $sheet ? $paper['across'] * $paper['down'] : 1;
    $company = assetLabelCompany();

    $pdf = new TCPDF($sheet ? 'P' : 'L', 'mm', $sheet ? $paper['page'] : [$width, $height], true, 'UTF-8', false);
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(0, 0, 0);
    $pdf->SetAutoPageBreak(false);
    $pdf->setCellPaddings(0, 0, 0, 0);
    $pdf->setCellHeightRatio(ASSET_LABEL_LINE);
    $pdf->SetCreator('ITFlow');
    $pdf->SetTitle(count($assets) === 1 ? 'Label - ' . $assets[0]['asset_name'] : 'Asset labels');
    // At its own size - a sheet shrunk to fit the paper misses its labels
    $pdf->setViewerPreferences(['PrintScaling' => 'None']);
    $pdf->SetTextColor(0, 0, 0);

    $slot = $sheet ? max(0, min($per_page - 1, intval($start) - 1)) : 0;
    $pdf->AddPage();
    foreach ($assets as $asset) {
        if ($slot === $per_page) {
            $pdf->AddPage();
            $slot = 0;
        }
        $x = $sheet ? $paper['margin'][0] + ($slot % $paper['across']) * $paper['pitch'][0] : 0;
        $y = $sheet ? $paper['margin'][1] + intdiv($slot, $paper['across']) * $paper['pitch'][1] : 0;
        assetLabelDraw($pdf, $asset, $company, $code, $x, $y, $width, $height);
        $slot++;
    }

    $name = sanitizeFilename(count($assets) === 1 ? 'Label ' . $assets[0]['asset_name'] : 'Asset labels');
    return ['name' => "$name.pdf", 'data' => $pdf->Output("$name.pdf", 'S')];
}

/*
 * One label at $x, $y, $w by $h: the asset at the top and your company at the foot - beside a QR code
 * at the left, or across the label with no code; or side by side above a barcode along the foot.
 * The words are as large as the label is tall, made smaller to fit.
 */
function assetLabelDraw(TCPDF $pdf, array $asset, array $company, $code, $x, $y, $w, $h) {
    global $config_base_url;

    $pad = min(2.5, $h * 0.07);
    $scale = min(1.25, $h / 25.4);
    $x += $pad;
    $y += $pad;
    $w -= 2 * $pad;
    $h -= 2 * $pad;

    $serial = trim((string) $asset['asset_serial']);
    $about = [['text' => trim((string) $asset['asset_name']), 'size' => 9, 'bold' => true, 'lines' => 2]];
    if ($serial !== '') {
        $about[] = ['text' => "S/N $serial", 'size' => 7];
    }
    $ours = [];
    if ($company['logo'] !== '') {
        $ours[] = ['image' => $company['logo'], 'height' => 4.5];
    }
    if ($company['name'] !== '') {
        $ours[] = ['text' => $company['name'], 'size' => 6.5, 'bold' => true];
    }
    foreach (['phone', 'email'] as $key) {
        if ($company[$key] !== '') {
            $ours[] = ['text' => $company[$key], 'size' => 6.5];
        }
    }

    if ($code === 'qr') {
        // Opens it here - the address on the spec sheet (functions/print_sheet.php)
        $url = "https://$config_base_url/agent/asset.php?client_id=" . intval($asset['asset_client_id']) . '&asset_id=' . intval($asset['asset_id']);
        $side = min($h, $w * 0.4);
        $pdf->write2DBarcode($url, 'QRCODE,M', $x, $y + ($h - $side) / 2, $side, $side, ['border' => false, 'padding' => 0, 'fgcolor' => [0, 0, 0], 'bgcolor' => false], 'N');
        $gap = 2.5;
        assetLabelStack($pdf, $about, $ours, $x + $side + $gap, $y, $w - $side - $gap, $h, $scale);
        return;
    }

    if ($code === 'barcode') {
        // Code 128, its bars a whole number of a label printer's dots wide where it fits, ten bars' room each side
        $value = assetLabelCode($asset['asset_id']);
        $bars = (new TCPDFBarcode($value, 'C128'))->getBarcodeArray();
        $module = 0.19;
        foreach ([0.375, 0.25] as $try) {
            if ($try * ($bars['maxw'] + 20) <= $w) {
                $module = $try;
                break;
            }
        }
        $text_size = 6.5 * $scale;
        $code_h = 6 * $scale + $text_size * 25.4 / 72 * ASSET_LABEL_LINE;
        $pdf->write1DBarcode($value, 'C128', $x, $y + $h - $code_h, $w, $code_h, $module, ['text' => true, 'font' => ASSET_LABEL_FONT, 'fontsize' => $text_size,
            'stretchtext' => 0, 'padding' => 0, 'fitwidth' => true, 'cellfitalign' => 'C', 'fgcolor' => [0, 0, 0], 'bgcolor' => false, 'border' => false], 'N');
        $h -= $code_h + 1;
    }

    if ($code === 'barcode' && $ours) {
        // Above the barcode there's room for two or three lines, so the two side by side - the asset as wide as it
        // needs on a line, leaving yours room for its longest line at its smallest, so the email is never cut
        $widest = function (array $rows, $scale) use ($pdf) {
            $widest = 0;
            foreach (assetLabelRows($pdf, $rows, 1000, $scale) as $row) {
                if (isset($row['text'])) {
                    $pdf->SetFont(ASSET_LABEL_FONT, $row['style'], $row['size']);
                    $widest = max($widest, $pdf->GetStringWidth($row['text']) + 0.5);
                }
            }
            return $widest;
        };
        $room = $w - 2.5;
        $left = max(min($widest($about, $scale), $room - $widest($ours, $scale * 0.6), $room * 0.6), $room * 0.3);
        assetLabelStack($pdf, $about, [], $x, $y, $left, $h, $scale);
        assetLabelStack($pdf, $ours, [], $x + $left + 2.5, $y, $w - $left - 2.5, $h, $scale);
    } else {
        assetLabelStack($pdf, $about, $ours, $x, $y, $w, $h, $scale);
    }
}

/*
 * Rows of words (and the logo) in a box, $top from its top and $bottom down to its foot, all made
 * smaller together until they fit - to 70% - then the last rows left off; each row on its own
 * smaller to fit across - the name to 85% on one line, else three quarters on two; the rest to
 * 60% - then cut short with an ellipsis.
 */
function assetLabelStack(TCPDF $pdf, array $top, array $bottom, $x, $y, $w, $h, $scale) {
    $gap = $top && $bottom ? 1.2 : 0;
    foreach ([1, 0.92, 0.85, 0.78, 0.7] as $fit) {
        $top_rows = assetLabelRows($pdf, $top, $w, $scale * $fit);
        $bottom_rows = assetLabelRows($pdf, $bottom, $w, $scale * $fit);
        $height = array_sum(array_column($top_rows, 'h')) + array_sum(array_column($bottom_rows, 'h')) + $gap;
        if ($height <= $h) {
            break;
        }
    }
    while ($height > $h && ($bottom_rows || count($top_rows) > 1)) {
        $dropped = $bottom_rows ? array_pop($bottom_rows) : array_pop($top_rows);
        $height -= $dropped['h'];
    }

    $bottom_height = array_sum(array_column($bottom_rows, 'h'));
    foreach ([[$top_rows, $y], [$bottom_rows, $y + $h - $bottom_height]] as [$rows, $row_y]) {
        foreach ($rows as $row) {
            if (isset($row['image'])) {
                $pdf->Image($row['image'], $x, $row_y, $w, $row['h'], '', '', '', false, 300, '', false, false, 0, 'LT');
            } else {
                $pdf->SetFont(ASSET_LABEL_FONT, $row['style'], $row['size']);
                $pdf->MultiCell($w, 0, $row['text'], 0, 'L', false, 1, $x, $row_y, true, 0, false, false);
            }
            $row_y += $row['h'];
        }
    }
}

/* Each row's type size, its words as they fit across $w, and its height in millimetres - at $scale. */
function assetLabelRows(TCPDF $pdf, array $rows, $w, $scale) {
    $laid = [];
    foreach ($rows as $row) {
        if (isset($row['image'])) {
            $laid[] = ['image' => $row['image'], 'h' => $row['height'] * $scale];
            continue;
        }
        $text = $row['text'];
        $style = empty($row['bold']) ? '' : 'B';
        // On one line if a little smaller does it, before a second
        foreach (empty($row['lines']) ? [[1, 0.6]] : [[1, 0.85], [$row['lines'], 0.75]] as [$lines, $smallest]) {
            $size = $row['size'] * $scale;
            $smallest *= $size;
            $pdf->SetFont(ASSET_LABEL_FONT, $style, $size);
            while ($size > $smallest && $pdf->getNumLines($text, $w, false, false) > $lines) {
                $size = max($smallest, $size - 0.25);
                $pdf->SetFont(ASSET_LABEL_FONT, $style, $size);
            }
            if ($pdf->getNumLines($text, $w, false, false) <= $lines) {
                break;
            }
        }
        if ($pdf->getNumLines($text, $w, false, false) > $lines) {
            while (mb_strlen($text) > 1 && $pdf->getNumLines($text . '…', $w, false, false) > $lines) {
                $text = mb_substr($text, 0, -1);
            }
            $text = rtrim($text) . '…';
        }
        $laid[] = ['text' => $text, 'style' => $style, 'size' => $size, 'h' => $pdf->getNumLines($text, $w, false, false) * $size * 25.4 / 72 * ASSET_LABEL_LINE];
    }
    return $laid;
}
