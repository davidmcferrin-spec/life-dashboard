<?php
/**
 * Tabs for pages that share one sidebar entry, such as Investing and Stocks.
 *
 * @var string $glassPath
 */
$glassTabs = \Dashboard\Shell\NavMap::tabs()[\Dashboard\Shell\NavMap::parent($glassPath)] ?? [];
$glassTabs = array_values(array_filter($glassTabs, static fn (array $tab): bool => !str_contains($tab['href'], '#')));
if ($glassTabs === []) {
    return;
}
?>
<nav class="g-seg g-page-tabs" aria-label="Pages in this section">
    <?php foreach ($glassTabs as $glassTab): ?>
    <a class="<?= $glassTab['href'] === $glassPath ? 'on' : '' ?>" href="<?= e($glassTab['href']) ?>"<?= $glassTab['href'] === $glassPath ? ' aria-current="page"' : '' ?>><?= e($glassTab['tab'] ?? $glassTab['label']) ?></a>
    <?php endforeach; ?>
</nav>
