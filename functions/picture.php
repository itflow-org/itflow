<?php

/*
 * Picture fields - a person's picture, or a photo of an asset, a location or
 * a rack, as a form shows it: the picture itself (their initials, or a camera,
 * when there isn't one) on a button with a camera badge. Clicking it opens the
 * Picture window (js/picture_field.js): drop, paste or choose a picture, crop
 * it to fit the shape it's shown in, and use it - or remove the one there is.
 * The form still posts a file field, and a field that is 1 to take the picture
 * off, as it always did, so nothing behind the forms changed.
 *
 * Also the company's logos (Admin > Settings > Company details) - the wide one
 * and the square one, each with a version for a dark background - their
 * fields, and the wide one as a page shows it.
 */

/**
 * The field, HTML. $name is the file field's name, $remove_name the field
 * posted as 1 to take the picture off ('' when there is none to take off),
 * $current what shows now and $empty what shows without a picture (HTML).
 * $opts:
 *   'round'   a person's picture - shown and cropped as a circle
 *   'title'   the window's title ('Picture', or 'Photo')
 *   'shapes'  the shapes a photo can be cropped to, the first to start with -
 *             square, 4:3, 3:4, 16:9, 4:1 and whole ('square') - or 'free', any
 *             shape, by dragging the frame's corners and edges
 *   'fit'     a logo - it starts fitted whole in the shape's frame and zooms
 *             in from there, see-through round it (white for a JPG)
 *   'max'     the longest side kept, in pixels (512 for a person, 2048)
 *   'class'   the classes of the <img> a new picture shows as - for a person
 *             the avatar's ('itflow-picture-photo' for a photo)
 *   'box'     a photo's box - 'square', 'wide' (4:3), 'tall' (3:4, a receipt),
 *             'logo' (wide, the picture fitted in it), 'mark' (a square logo)
 *             or 'product' (square, the picture fitted in it on white)
 *   'dark'    the box, and the crop, on a dark background - a logo's version
 *             for one
 *   'name'    the form field with the person's name - their initials follow it
 *   'accept'  the file types it takes (JPG, PNG, GIF and WebP) - with
 *             application/pdf a PDF is taken as it is
 *   'trim'    a Trim the Edges button - a logo
 *   'submit'  send the form once a picture is used - a form that is only it
 *   'id'      the button's id, for a <label for>
 */
function pictureField($name, $remove_name, $current, $empty, array $opts = []) {
    $round = !empty($opts['round']);
    $noun = $round ? 'picture' : 'photo';
    $attributes = [
        'data-picture-field' => '',
        'data-picture-title' => $opts['title'] ?? ucfirst($noun),
        'data-picture-class' => $opts['class'] ?? 'itflow-picture-photo',
        'data-picture-has' => $remove_name !== '' ? '1' : '',
        'data-crop' => $opts['shapes'] ?? 'square',
        'data-crop-fit' => !empty($opts['fit']) ? '1' : '',
        'data-crop-max' => (string) intval($opts['max'] ?? ($round ? 512 : 2048)),
        'data-crop-shape' => $round ? 'circle' : 'rect',
        'data-picture-name' => (string) ($opts['name'] ?? ''),
        'data-picture-trim' => !empty($opts['trim']) ? '1' : '',
        'data-picture-submit' => !empty($opts['submit']) ? '1' : '',
    ];
    $html = '';
    foreach ($attributes as $attribute => $value) {
        $html .= ' ' . $attribute . '="' . escapeHtml($value) . '"';
    }
    $box = $round ? 'is-round' : 'is-photo is-' . ($opts['box'] ?? 'square');
    if (!empty($opts['dark'])) {
        $box .= ' is-dark';
        $html .= ' data-bs-theme="dark"';
    }
    $label = escapeHtml("Change the $noun");
    $id = isset($opts['id']) ? ' id="' . escapeHtml($opts['id']) . '"' : '';
    return '<div class="itflow-picture-field ' . $box . '"' . $html . '>'
        . '<button type="button" class="itflow-picture-button"' . $id . ' data-picture-open title="' . $label . '" aria-label="' . $label . '">'
        . '<span class="itflow-picture-preview" data-picture-preview>' . $current . '</span>'
        . '<span class="itflow-picture-badge" aria-hidden="true"><i class="fas fa-camera"></i></span>'
        . '</button>'
        . '<template data-picture-empty>' . $empty . '</template>'
        . '<input type="file" class="d-none" name="' . escapeHtml($name) . '" accept="' . escapeHtml($opts['accept'] ?? 'image/jpeg,image/png,image/gif,image/webp') . '" tabindex="-1" aria-hidden="true" data-picture-input>'
        . ($remove_name !== '' ? '<input type="hidden" name="' . escapeHtml($remove_name) . '" value="" data-picture-remove>' : '')
        . '</div>';
}

/** A photo as a picture field shows it - $src already the page's path to it. HTML. */
function picturePhoto($src, $alt = '') {
    return '<img class="itflow-picture-photo" src="' . escapeHtml($src) . '" alt="' . escapeHtml($alt) . '">';
}

/** What a photo's field shows without one - a camera (or $icon) and $text. HTML. */
function picturePhotoEmpty($text = 'Add a photo', $icon = 'fa-camera') {
    return '<span class="itflow-picture-none"><i class="fas ' . escapeHtml($icon) . '"></i><span>' . escapeHtml($text) . '</span></span>';
}

/** A file a field has that isn't a picture - a PDF receipt - as it shows: its icon and $text. HTML. */
function pictureFile($text) {
    return '<span class="itflow-picture-none is-file"><i class="fas fa-file-pdf"></i><span class="text-truncate mw-100 px-2">' . escapeHtml($text) . '</span></span>';
}

/*
 * The company's logos, as uploaded on Settings > Company details - each a file in
 * uploads/settings, '' for one there isn't (or that has gone missing):
 *   'wide'         invoices, quotes and statements, emails and PDFs, the sign-in pages,
 *                  the client portal and the help center
 *   'wide_dark'    the wide one on a dark page - the portal, the help center, an invoice
 *                  or quote in dark mode (companyLogoImg()). Without it the wide one shows
 *                  there on a white tile; without the wide one it isn't used there.
 *   'square'       the sidebar's mark, beside the company's name - the sidebar is dark, so
 *                  it is on a white tile there
 *   'square_dark'  ... the one the sidebar shows, as it is
 * Without a square one the sidebar has the wide one (agent/includes/side_nav.php).
 */
function companyLogos() {
    global $mysqli;
    static $logos = null;
    if ($logos === null) {
        // The wide one alone until the database is at 4.7.9 - every page draws a logo, and the files are updated first
        $version = defined('CURRENT_DATABASE_VERSION') ? CURRENT_DATABASE_VERSION
            : (string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1")) ?: ['0'])[0];
        $columns = version_compare($version, '4.7.9', '>=') ? 'company_logo, company_logo_dark, company_logo_square, company_logo_square_dark' : 'company_logo';
        $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT $columns FROM companies WHERE company_id = 1")) ?: [];
        $logos = [];
        foreach (['wide' => 'company_logo', 'wide_dark' => 'company_logo_dark', 'square' => 'company_logo_square', 'square_dark' => 'company_logo_square_dark'] as $kind => $column) {
            $file = basename((string) ($row[$column] ?? ''));
            $logos[$kind] = $file !== '' && is_file(dirname(__DIR__) . "/uploads/settings/$file") ? $file : '';
        }
    }
    return $logos;
}

/*
 * The wide logo as a page shows it, each <img> with $class - '' without one. With its
 * version for a dark background both are drawn and the page's colour shows one
 * (.itflow-logo-light / .itflow-logo-dark, css/itflow_custom.css), so the portal's light
 * and dark switch changes it too; printed, it is the light one.
 */
function companyLogoImg($class, $alt = '') {
    $logos = companyLogos();
    if ($logos['wide'] === '') {
        return '';
    }
    $img = function ($file, $more) use ($class, $alt) {
        return '<img class="' . escapeHtml(trim("$class $more")) . '" src="/uploads/settings/' . escapeHtml(rawurlencode($file)) . '" alt="' . escapeHtml($alt) . '">';
    };
    if ($logos['wide_dark'] === '') {
        return $img($logos['wide'], '');
    }
    return $img($logos['wide'], 'itflow-logo-light') . $img($logos['wide_dark'], 'itflow-logo-dark');
}

/*
 * A logo's field - $kind 'wide' (cropped to 4:1) or 'square', $dark for its version for a
 * dark background. $file is the one there is in uploads/settings ('' for none); Remove in
 * the window then posts $name_remove as 1 to take it off. A picture that isn't the shape
 * starts fitted whole in the frame, to zoom in on or trim.
 */
function companyLogoField($name, $file, $kind, $dark = false, $id = '') {
    $square = $kind === 'square';
    $title = ($square ? 'Square logo' : 'Wide logo') . ($dark ? ' for dark backgrounds' : '');
    $empty = picturePhotoEmpty($square ? 'Add one' : 'Add your logo', 'fa-image');
    $shows = $file !== '' ? '<img class="itflow-picture-logo" src="/uploads/settings/' . escapeHtml(rawurlencode($file)) . '" alt="' . escapeHtml($title) . '">' : $empty;
    return pictureField($name, $file !== '' ? "{$name}_remove" : '', $shows, $empty, [
        'title' => $title, 'shapes' => $square ? 'square' : '4:1', 'fit' => true, 'trim' => true, 'box' => $square ? 'mark' : 'logo', 'dark' => $dark,
        'max' => $square ? 512 : 1200, 'accept' => 'image/png,image/jpeg', 'class' => 'itflow-picture-logo', 'id' => $id !== '' ? $id : "settings_$name",
    ]);
}
