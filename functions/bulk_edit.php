<?php

/*
 * ITFlow - the Edit window of a list's Bulk Action menu: one window that sets
 * several things on the rows ticked, in place of a window for each. Every
 * field starts on "No change", and only the ones picked are set - each with
 * its own rules, as setting it alone did. An empty text or date box can't say
 * both "no change" and "empty it", so those have a Clear switch beside them
 * (js/bulk_actions.js greys the box while it is on).
 */

const BULK_EDIT_NO_CHANGE = '- No change -';
// A picker kept by name (an interface's type) empties the field with this - '' is "No change"
const BULK_EDIT_NONE = '__none__';

/** A picker's first option in an Edit window - left on it, the field stays as it is on each one. */
function bulkEditNoChangeOption(): string {
    return '<option value="">' . BULK_EDIT_NO_CHANGE . '</option>';
}

/*
 * A text or date field of an Edit window: left empty it stays as it is on each
 * one, and its Clear switch empties it on each one. $opts: type (text, tel or
 * date), maxlength, list (a datalist's id), hint (a line under it).
 */
function bulkEditTextHtml(string $name, string $label, string $icon, array $opts = []): string {
    $type = in_array($opts['type'] ?? 'text', ['text', 'tel', 'date'], true) ? ($opts['type'] ?? 'text') : 'text';
    $id = 'bulkEdit' . str_replace('_', '', ucwords($name, '_')) . bin2hex(random_bytes(3));
    return '<label class="form-label" for="' . $id . '">' . escapeHtml($label) . '</label>'
        . '<div class="input-group">'
        . '<span class="input-group-text"><i class="fas fa-fw ' . escapeHtml($icon) . '"></i></span>'
        . '<input type="' . $type . '" class="form-control" id="' . $id . '" name="' . escapeHtml($name) . '"'
        . ($type === 'date' ? ' max="2999-12-31"' : ' placeholder="' . BULK_EDIT_NO_CHANGE . '"')
        . (!empty($opts['maxlength']) ? ' maxlength="' . intval($opts['maxlength']) . '"' : '')
        . (!empty($opts['list']) ? ' list="' . escapeHtml($opts['list']) . '"' : '')
        . ' data-bulk-clear-box>'
        . '<input type="checkbox" class="btn-check" id="' . $id . 'Clear" name="' . escapeHtml($name) . '_clear" value="1" autocomplete="off" data-bulk-clear>'
        . '<label class="btn btn-outline-secondary" for="' . $id . 'Clear" title="Empty it on each one"><i class="fas fa-fw fa-eraser me-1"></i>Clear</label>'
        . '</div>'
        . (!empty($opts['hint']) ? '<div class="form-text">' . escapeHtml($opts['hint']) . '</div>' : '');
}

/** Whether an Edit window's picker was moved off "No change". */
function bulkEditPicked(string $name): bool {
    return isset($_POST[$name]) && !is_array($_POST[$name]) && (string) $_POST[$name] !== '';
}

/*
 * What an Edit window's text field asks for: null to leave it as it is, '' to
 * empty it (its Clear switch), else the text, trimmed and cut to $max.
 */
function bulkEditText(string $name, int $max = 200): ?string {
    if (!empty($_POST[$name . '_clear'])) {
        return '';
    }
    $value = trim((string) (is_array($_POST[$name] ?? null) ? '' : ($_POST[$name] ?? '')));
    return $value === '' ? null : mb_substr($value, 0, $max);
}

/*
 * The message after an Edit window: "Updated 3 tickets - priority High,
 * category Network", then a line for each note (what was left as it was). The
 * parts and notes are HTML - escapeHtml() any names in them.
 */
function bulkEditFlash(int $count, string $one, string $many, array $parts, array $notes = []): void {
    flashAlert("Updated <strong>$count</strong> " . ($count === 1 ? $one : $many) . ($parts ? ' - ' . implode(', ', $parts) : '')
        . ($notes ? '<br>' . implode('<br>', $notes) : ''), $notes ? 'warning' : 'success');
}
