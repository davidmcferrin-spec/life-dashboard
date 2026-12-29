<?php
$glassIcon = $glassIcon ?? static function (string $name, string $class = '') : void {
    $glassIconName = $name;
    $glassIconClass = $class;
    require __DIR__ . '/glass-icon.php';
};
?>
        </div>
    </div>
    <nav class="g-tabbar" aria-label="Primary">
        <a class="g-tab<?= (($glassPath ?? '') === '/') ? ' active' : '' ?>" href="/"><?php $glassIcon('house', 's20'); ?><span>Home</span></a>
        <a class="g-tab<?= str_starts_with((string) ($glassPath ?? ''), '/todos') ? ' active' : '' ?>" href="/todos"><?php $glassIcon('list-checks', 's20'); ?><span>Todos</span></a>
        <a class="g-tab<?= str_starts_with((string) ($glassPath ?? ''), '/money') ? ' active' : '' ?>" href="/money"><?php $glassIcon('wallet', 's20'); ?><span>Money</span></a>
        <a class="g-tab<?= str_starts_with((string) ($glassPath ?? ''), '/brain') ? ' active' : '' ?>" href="/brain"><?php $glassIcon('vault', 's20'); ?><span>Vault</span></a>
        <a class="g-tab" href="/settings"><?php $glassIcon('ellipsis', 's20'); ?><span>More</span></a>
    </nav>
</div>
