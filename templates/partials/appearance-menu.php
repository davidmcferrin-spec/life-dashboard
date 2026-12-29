<?php
/**
 * The palette button in the top bar: light, dark, or system, and the background colors.
 * theme.js applies and saves a choice as it is picked.
 *
 * @var callable(string, string=): void $glassIcon
 */
?>
<details class="g-look">
    <summary class="g-iconbtn" aria-label="Colors and light or dark mode" title="Colors and light or dark mode"><?php $glassIcon('palette'); ?></summary>
    <div class="g-look-panel">
        <div class="g-look-modes" role="group" aria-label="Mode">
            <button type="button" data-theme-pick="light" aria-pressed="false"><?php $glassIcon('sun', 's14'); ?>Light</button>
            <button type="button" data-theme-pick="dark" aria-pressed="false"><?php $glassIcon('moon', 's14'); ?>Dark</button>
            <button type="button" data-theme-pick="system" aria-pressed="false"><?php $glassIcon('monitor', 's14'); ?>System</button>
        </div>
        <div class="g-schemes" role="group" aria-label="Colors">
            <?php foreach (\Dashboard\Settings\PreferenceService::SCHEMES as $schemeKey => $schemeLabel): ?>
            <button type="button" class="g-scheme" data-swatch="<?= e($schemeKey) ?>" data-scheme-pick="<?= e($schemeKey) ?>" aria-pressed="false"><i aria-hidden="true"></i><span><?= e($schemeLabel) ?></span></button>
            <?php endforeach; ?>
        </div>
        <a class="g-link" href="/settings/appearance">Accent and star field</a>
    </div>
</details>
