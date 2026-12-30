<?php
/**
 * An automation's web address, opened in a browser. It says the same for an address that is not
 * known until the button is pressed.
 *
 * @var bool|null $ran null before the button, then whether an automation took it
 */
$pageTitle = 'Run an automation';
$themePref = 'dark';
$themeLocalOnly = true;
require __DIR__ . '/partials/head.php';
$say = match ($ran) {
    null => ['Run this automation?', 'This address sets off an automation. Apps and devices call it with POST. Opening it here runs nothing until you press the button.'],
    true => ['It was called', 'It runs unless its Only if says no, it is still running, or it is resting after the last run. The Automations page shows what it did.'],
    false => ['Nothing ran', 'No automation that is turned on has this address. It may be turned off, or its address may have been replaced.'],
};
?>
<body class="page min-h-screen flex items-center justify-center px-4">
    <main class="w-full max-w-md surface p-8">
        <h1 class="text-lg font-semibold mb-2"><?= e($say[0]) ?></h1>
        <p class="text-sm mb-6"<?= $ran === null ? '' : ' role="status"' ?>><?= e($say[1]) ?></p>
        <form method="POST" class="flex gap-2">
            <?php if ($ran === null): ?>
            <button type="submit" name="_button" value="1" class="btn-primary">Run it</button>
            <?php endif; ?>
            <a class="btn" href="/automations">Automations</a>
        </form>
    </main>
</body>
</html>
