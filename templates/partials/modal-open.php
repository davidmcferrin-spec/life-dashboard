<?php
/**
 * A dialog that opens from any [data-modal-open="<id>"]. Close it with [data-close].
 * Pair with modal-close.php.
 *
 * @var string $modalId
 * @var string $modalTitle
 */
?>
<div id="<?= e($modalId) ?>" class="app-modal g-form-modal hidden" role="dialog" aria-modal="true" aria-labelledby="<?= e($modalId) ?>-title">
    <div class="app-modal-backdrop" data-close aria-hidden="true"></div>
    <div class="app-modal-panel surface">
        <div class="g-modal-head">
            <h2 id="<?= e($modalId) ?>-title"><?= e($modalTitle) ?></h2>
            <button type="button" class="app-modal-close" data-close aria-label="Close"><?php readfile(PUBLIC_DIR . '/assets/vendor/lucide/x.svg'); ?></button>
        </div>
