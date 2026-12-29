<?php
/**
 * Vendored Lucide icon as a currentColor mask.
 *
 * @var string $glassIconName
 * @var string $glassIconClass
 */
$glassIconName = preg_replace('/[^a-z0-9-]/', '', (string) ($glassIconName ?? '')) ?? '';
$glassIconClass = trim('g-ic ' . (string) ($glassIconClass ?? ''));
if ($glassIconName !== '' && is_file(PUBLIC_DIR . '/assets/vendor/lucide/' . $glassIconName . '.svg')) {
    echo '<span class="' . e($glassIconClass) . '" style="--g-icon:url(/assets/vendor/lucide/' . e($glassIconName) . '.svg)" aria-hidden="true"></span>';
}
