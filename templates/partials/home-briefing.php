<?php
/**
 * Home briefing cards. Missing sources stay hidden or show an empty line.
 *
 * @var array<string, mixed> $homeBrief
 */
$glassIcon = $glassIcon ?? static function (string $name, string $class = '') : void {
    $glassIconName = $name;
    $glassIconClass = $class;
    require __DIR__ . '/glass-icon.php';
};
$rings = is_array($homeBrief['rings'] ?? null) ? $homeBrief['rings'] : [];
$needs = is_array($homeBrief['needs'] ?? null) ? $homeBrief['needs'] : [];
$coming = is_array($homeBrief['coming'] ?? null) ? $homeBrief['coming'] : [];
$trip = is_array($homeBrief['trip'] ?? null) ? $homeBrief['trip'] : null;
$money = is_array($homeBrief['money'] ?? null) ? $homeBrief['money'] : null;
$servers = is_array($homeBrief['servers'] ?? null) ? $homeBrief['servers'] : [];
$playing = is_array($homeBrief['playing'] ?? null) ? $homeBrief['playing'] : null;
$ringPct = static function (?array $ring): int {
    if ($ring === null) {
        return 0;
    }
    $total = (int) ($ring['total'] ?? $ring['goal'] ?? 0);
    $done = (int) ($ring['done'] ?? $ring['value'] ?? 0);
    if ($total <= 0) {
        return 0;
    }

    return (int) max(0, min(100, round(($done / $total) * 100)));
};
?>
<section class="g-home" id="home-briefing" data-needs="<?= e((string) ($homeBrief['needs_count'] ?? 0)) ?>">
    <div class="g-home-hero">
        <div>
            <h1 class="g-page-title"><?= e((string) ($homeBrief['greeting'] ?? 'Hello')) ?></h1>
            <p class="g-page-sub" id="home-needs-line"><?= e((string) ($homeBrief['needs_line'] ?? '')) ?></p>
        </div>
        <div class="g-home-rings">
            <?php
            $habit = is_array($rings['habits'] ?? null) ? $rings['habits'] : null;
            $todoRing = is_array($rings['todos'] ?? null) ? $rings['todos'] : null;
            $steps = is_array($rings['steps'] ?? null) ? $rings['steps'] : null;
            ?>
            <?php if ($habit !== null): ?>
            <div class="g-ring-stat">
                <div class="g-ring" style="--pct: <?= e((string) $ringPct($habit)) ?>"><div class="c"><b><?= e((string) $habit['label']) ?></b></div></div>
                <div class="lbl">Habits</div>
                <div class="dl"><?= e((string) $habit['left']) ?> left today</div>
            </div>
            <?php endif; ?>
            <?php if ($todoRing !== null): ?>
            <div class="g-ring-stat">
                <div class="g-ring" style="--pct: <?= e((string) $ringPct($todoRing)) ?>"><div class="c"><b><?= e((string) $todoRing['label']) ?></b></div></div>
                <div class="lbl">Todos</div>
                <div class="dl">done today</div>
            </div>
            <?php endif; ?>
            <?php if ($steps !== null): ?>
            <div class="g-ring-stat">
                <div class="g-ring" style="--pct: <?= e((string) $ringPct($steps)) ?>"><div class="c"><b><?= e((string) $steps['label']) ?></b></div></div>
                <div class="lbl">Steps</div>
                <div class="dl">of <?= e(number_format((int) $steps['goal'])) ?></div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="g-home-grid">
        <section class="g-panel">
            <div class="g-panel-head"><?php $glassIcon('bell'); ?><span class="g-panel-title">Needs you</span><button type="button" class="g-iconbtn g-settings-open" data-glass-settings aria-label="Home settings"><?php $glassIcon('sliders-horizontal'); ?></button></div>
            <div class="g-panel-body g-home-list" id="home-needs">
                <?php if ($needs === []): ?>
                <p class="g-page-sub">Nothing needs you right now.</p>
                <?php else: ?>
                <?php foreach ($needs as $row): ?>
                <div class="g-home-need">
                    <?php $glassIcon((string) ($row['icon'] ?? 'circle-alert')); ?>
                    <div>
                        <b><?= e((string) ($row['title'] ?? '')) ?></b>
                        <small><?= e((string) ($row['detail'] ?? '')) ?></small>
                    </div>
                    <?php if (($row['kind'] ?? '') === 'call' && (int) ($row['id'] ?? 0) > 0): ?>
                    <button type="button" class="g-btn" data-call-returned="<?= e((string) (int) $row['id']) ?>"><?= e((string) ($row['action'] ?? 'Mark returned')) ?></button>
                    <?php else: ?>
                    <a class="g-btn<?= (($row['tone'] ?? '') === 'bad') ? ' primary' : '' ?>" href="<?= e((string) ($row['href'] ?? '/')) ?>"><?= e((string) ($row['action'] ?? 'Open')) ?></a>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>

        <section class="g-panel">
            <div class="g-panel-head"><?php $glassIcon('calendar-days'); ?><span class="g-panel-title">Coming up</span><button type="button" class="g-iconbtn g-settings-open" data-glass-settings aria-label="Home settings"><?php $glassIcon('sliders-horizontal'); ?></button></div>
            <div class="g-panel-body g-home-list" id="home-coming">
                <?php if ($coming === []): ?>
                <p class="g-page-sub">Nothing is scheduled from todos, trips, or flights.</p>
                <?php else: ?>
                <?php foreach ($coming as $row): ?>
                <div class="g-home-coming"><span><?= e((string) ($row['when'] ?? '')) ?></span><b><?= e((string) ($row['title'] ?? '')) ?></b></div>
                <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>

        <?php if ($trip !== null): ?>
        <section class="g-panel" id="home-trip">
            <div class="g-panel-head"><?php $glassIcon('plane'); ?><span class="g-panel-title"><?= e((string) ($trip['name'] ?? 'Trip')) ?></span><button type="button" class="g-iconbtn g-settings-open" data-glass-settings aria-label="Home settings"><?php $glassIcon('sliders-horizontal'); ?></button></div>
            <div class="g-panel-body">
                <?php if (!empty($trip['leave_label'])): ?>
                <p class="g-home-trip-when"><?= e((string) $trip['leave_label']) ?> until you leave</p>
                <?php else: ?>
                <p class="g-home-trip-when"><?= ((int) ($trip['days'] ?? 0) === 0) ? 'Today' : (((int) $trip['days'] === 1) ? 'Tomorrow' : 'In ' . (int) $trip['days'] . ' days') ?></p>
                <?php endif; ?>
                <p class="g-page-sub"><?= e((string) ($trip['destination'] ?? '')) ?></p>
                <?php if (is_array($trip['flight'] ?? null)): ?>
                <p><?= e(trim((string) ($trip['flight']['ident'] ?? 'Flight') . ' ' . (string) ($trip['flight']['when'] ?? '') . (!empty($trip['flight']['gate']) ? ', gate ' . $trip['flight']['gate'] : ''))) ?></p>
                <p class="g-page-sub"><?= e((string) ($trip['flight']['status'] ?? '')) ?></p>
                <?php endif; ?>
                <a class="g-btn" href="/trips">Open</a>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($money !== null): ?>
        <section class="g-panel" id="home-money">
            <div class="g-panel-head"><?php $glassIcon('wallet'); ?><span class="g-panel-title">Money</span><button type="button" class="g-iconbtn g-settings-open" data-glass-settings aria-label="Home settings"><?php $glassIcon('sliders-horizontal'); ?></button></div>
            <div class="g-panel-body">
                <?php if (($money['left'] ?? null) !== null): ?>
                <p class="g-home-money-left">$<?= e(number_format((float) $money['left'], 0)) ?> left until payday<?= isset($money['days']) && $money['days'] !== null ? ', ' . (int) $money['days'] . ' days' : '' ?></p>
                <?php else: ?>
                <p class="g-page-sub">Payday is not set yet.</p>
                <?php endif; ?>
                <?php foreach (($money['bars'] ?? []) as $bar): ?>
                <?php
                    $planned = (float) ($bar['planned'] ?? 0);
                    $actual = (float) ($bar['actual'] ?? 0);
                    $pct = $planned > 0 ? (int) max(0, min(100, round(($actual / $planned) * 100))) : 0;
                ?>
                <div class="g-home-bar">
                    <span><?= e((string) ($bar['label'] ?? '')) ?></span>
                    <small>$<?= e(number_format($actual, 0)) ?> of $<?= e(number_format($planned, 0)) ?></small>
                    <i style="width: <?= e((string) $pct) ?>%"></i>
                </div>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <section class="g-panel" id="home-take">
            <div class="g-panel-head"><?php $glassIcon('sparkles'); ?><span class="g-panel-title">Assistant's take</span><button type="button" class="g-iconbtn g-settings-open" data-glass-settings aria-label="Home settings"><?php $glassIcon('sliders-horizontal'); ?></button></div>
            <div class="g-panel-body">
                <p id="home-take-text" class="g-page-sub">Reading the current sources.</p>
                <p id="home-take-sources" class="g-sources"></p>
            </div>
        </section>

        <?php if ($servers !== []): ?>
        <section class="g-panel" id="home-servers">
            <div class="g-panel-head"><?php $glassIcon('server'); ?><span class="g-panel-title">Servers</span><button type="button" class="g-iconbtn g-settings-open" data-glass-settings aria-label="Home settings"><?php $glassIcon('sliders-horizontal'); ?></button></div>
            <div class="g-panel-body g-home-list">
                <?php foreach ($servers as $row): ?>
                <div class="g-home-server"><i class="dot <?= e((string) ($row['tone'] ?? 'ok')) ?>"></i><span><?= e((string) ($row['name'] ?? '')) ?></span><small><?= e((string) ($row['detail'] ?? '')) ?></small></div>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($playing !== null): ?>
        <section class="g-panel" id="home-playing">
            <div class="g-panel-head"><?php $glassIcon('music'); ?><span class="g-panel-title">Now playing</span><button type="button" class="g-iconbtn g-settings-open" data-glass-settings aria-label="Home settings"><?php $glassIcon('sliders-horizontal'); ?></button></div>
            <div class="g-panel-body">
                <p><b><?= e((string) ($playing['title'] ?? '')) ?></b></p>
                <p class="g-page-sub"><?= e((string) ($playing['artist'] ?? '')) ?></p>
                <?php if (!empty($playing['playing'])): ?>
                <button type="button" class="g-btn" id="home-playing-pause">Pause</button>
                <?php else: ?>
                <a class="g-btn" href="/spotify">Open</a>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>
    </div>
</section>
