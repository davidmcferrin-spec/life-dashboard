<?php
/**
 * Viewport notice. Errors stay in a dialog; success stays pinned to the top.
 * Both sit outside the scrolling settings column so a #hash cannot hide them.
 *
 * @var mixed $flash
 */
$settingsFlash = \Dashboard\Support\SettingsFlash::normalize($flash ?? null);
if ($settingsFlash === null) {
    return;
}
$settingsFlashText = $settingsFlash['text'];
if ($settingsFlash['kind'] === 'error'):
?>
<div id="settings-flash-error" class="settings-flash-dialog" role="alertdialog" aria-modal="true" aria-labelledby="settings-flash-title" aria-describedby="settings-flash-text">
    <button type="button" class="settings-flash-backdrop" data-flash-dismiss aria-label="Dismiss"></button>
    <div class="settings-flash-panel">
        <button type="button" class="app-modal-close settings-flash-x" data-flash-dismiss aria-label="Close"><?php readfile(__DIR__ . '/../../public/assets/vendor/lucide/x.svg'); ?></button>
        <div class="settings-flash-icon" aria-hidden="true"><?php readfile(__DIR__ . '/../../public/assets/vendor/lucide/circle-alert.svg'); ?></div>
        <h2 id="settings-flash-title" class="settings-flash-title">Error</h2>
        <p id="settings-flash-text" class="settings-flash-text"><?= e($settingsFlashText) ?></p>
        <div class="settings-flash-actions">
            <button type="button" class="btn-primary text-sm" data-flash-dismiss data-flash-ok>OK</button>
        </div>
    </div>
</div>
<?php else: ?>
<div id="settings-flash-ok" class="settings-flash-toast" role="status">
    <span class="settings-flash-icon" aria-hidden="true"><?php readfile(__DIR__ . '/../../public/assets/vendor/lucide/circle-check.svg'); ?></span>
    <p class="settings-flash-text"><?= e($settingsFlashText) ?></p>
    <button type="button" class="toast-dismiss" data-flash-dismiss>Dismiss</button>
</div>
<?php endif; ?>
<script>
(function () {
    function dismiss(node) {
        if (node && node.parentNode) node.parentNode.removeChild(node);
    }
    document.querySelectorAll('[data-flash-dismiss]').forEach(function (button) {
        button.addEventListener('click', function () {
            dismiss(button.closest('#settings-flash-error, #settings-flash-ok'));
        });
    });
    var dialog = document.getElementById('settings-flash-error');
    if (!dialog) return;
    var ok = dialog.querySelector('[data-flash-ok]');
    if (ok && ok.focus) ok.focus();
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && dialog.parentNode) dismiss(dialog);
    });
})();
</script>
