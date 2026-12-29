<?php
/**
 * Home briefing cards. Missing sources stay hidden or show an empty line.
 *
 * @var array<string, mixed> $homeBrief
 */
use Dashboard\Home\Privacy;

$glassIcon = $glassIcon ?? static function (string $name, string $class = '') : void {
    $glassIconName = $name;
    $glassIconClass = $class;
    require __DIR__ . '/glass-icon.php';
};
$rings = is_array($homeBrief['rings'] ?? null) ? $homeBrief['rings'] : [];
$needs = is_array($homeBrief['needs'] ?? null) ? $homeBrief['needs'] : [];
$coming = is_array($homeBrief['coming'] ?? null) ? $homeBrief['coming'] : [];
$comingMore = is_array($homeBrief['coming_more'] ?? null) ? $homeBrief['coming_more'] : [];
$trip = is_array($homeBrief['trip'] ?? null) ? $homeBrief['trip'] : null;
$money = is_array($homeBrief['money'] ?? null) ? $homeBrief['money'] : null;
$servers = is_array($homeBrief['servers'] ?? null) ? $homeBrief['servers'] : [];
$playing = is_array($homeBrief['playing'] ?? null) ? $homeBrief['playing'] : null;
$habitRows = is_array($homeBrief['habits'] ?? null) ? $homeBrief['habits'] : [];
$log = is_array($homeBrief['log'] ?? null) ? $homeBrief['log'] : null;
$shopping = is_array($homeBrief['shopping'] ?? null) ? $homeBrief['shopping'] : null;
$notes = is_array($homeBrief['notes'] ?? null) ? $homeBrief['notes'] : [];
$panelHead = static function (string $icon, string $title, string $href = '', string $link = 'Open') use ($glassIcon): void {
    echo '<div class="g-panel-head">';
    $glassIcon($icon);
    echo '<h2 class="g-panel-title">' . e($title) . '</h2>';
    if ($href !== '') {
        echo '<a class="g-head-link" href="' . e($href) . '" aria-label="' . e($link . ' ' . $title) . '">' . e($link) . '</a>';
    }
    echo '</div>';
};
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
    <div class="g-home-hero" data-live="hero">
        <div>
            <h1 class="g-page-title" id="home-greeting"><?= e((string) ($homeBrief['greeting'] ?? 'Hello')) ?></h1>
            <p class="g-page-sub" id="home-needs-line"><?= e((string) ($homeBrief['needs_line'] ?? '')) ?></p>
        </div>
        <div class="g-home-rings">
            <?php
            $habit = is_array($rings['habits'] ?? null) ? $rings['habits'] : null;
            $todoRing = is_array($rings['todos'] ?? null) ? $rings['todos'] : null;
            $steps = is_array($rings['steps'] ?? null) ? $rings['steps'] : null;
            ?>
            <?php if ($habit !== null): ?>
            <div class="g-ring-stat" data-private="trackers" id="home-ring-habits" data-total="<?= e((string) $habit['total']) ?>">
                <div class="g-ring" style="--pct: <?= e((string) $ringPct($habit)) ?>"><div class="c"><b><?= e((string) $habit['label']) ?></b></div></div>
                <div class="lbl">Habits</div>
                <div class="dl"><?= e((string) $habit['left']) ?> left today</div>
            </div>
            <?php endif; ?>
            <?php if ($todoRing !== null): ?>
            <div class="g-ring-stat" data-private="todos">
                <div class="g-ring" style="--pct: <?= e((string) $ringPct($todoRing)) ?>"><div class="c"><b><?= e((string) $todoRing['label']) ?></b></div></div>
                <div class="lbl">Todos</div>
                <div class="dl"><?= e((string) ($todoRing['left'] ?? 0)) ?> left today</div>
            </div>
            <?php endif; ?>
            <?php if ($steps !== null): ?>
            <div class="g-ring-stat" data-private="health">
                <div class="g-ring" style="--pct: <?= e((string) $ringPct($steps)) ?>"><div class="c"><b><?= e((string) $steps['label']) ?></b></div></div>
                <div class="lbl">Steps</div>
                <div class="dl">of <?= e(number_format((int) $steps['goal'])) ?></div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="g-home-grid" id="home-grid">
        <section class="g-panel w4" data-live="needs">
            <?php $panelHead('bell', 'Needs you'); ?>
            <div class="g-home-list" id="home-needs">
                <?php if ($needs === []): ?>
                <p class="g-empty">Nothing needs you right now.</p>
                <?php endif; ?>
                <?php foreach ($needs as $row): ?>
                <div class="g-row g-home-need <?= e((string) ($row['tone'] ?? '')) ?>" data-private="<?= e(Privacy::forRow((string) ($row['href'] ?? ''))) ?>">
                    <?php $glassIcon((string) ($row['icon'] ?? 'circle-alert')); ?>
                    <div>
                        <b><?= e((string) ($row['title'] ?? '')) ?></b>
                        <small><?= e((string) ($row['detail'] ?? '')) ?></small>
                    </div>
                    <?php if (($row['kind'] ?? '') === 'call' && (int) ($row['id'] ?? 0) > 0): ?>
                    <button type="button" class="g-btn" data-call-returned="<?= e((string) (int) $row['id']) ?>"><?= e((string) ($row['action'] ?? 'Mark returned')) ?></button>
                    <?php else: ?>
                    <a class="g-btn" href="<?= e((string) ($row['href'] ?? '/')) ?>"><?= e((string) ($row['action'] ?? 'Open')) ?></a>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <?php if ($needs !== []): ?>
                <p class="g-empty" data-when-bare hidden>Nothing needs you right now.</p>
                <?php endif; ?>
            </div>
        </section>

        <section class="g-panel" data-live="coming">
            <?php $panelHead('calendar-days', 'Coming up'); ?>
            <div class="g-home-list" id="home-coming">
                <?php if ($coming === []): ?>
                <p class="g-empty">Nothing scheduled this week.</p>
                <?php endif; ?>
                <?php foreach (array_merge($coming, $comingMore) as $at => $row): ?>
                <a class="g-row g-home-coming"<?= $at >= count($coming) ? ' data-spare hidden' : '' ?> data-private="<?= e(Privacy::forRow((string) ($row['href'] ?? ''))) ?>" href="<?= e((string) ($row['href'] ?? '/')) ?>"><span class="when"><?= e((string) ($row['when'] ?? '')) ?></span><div><b><?= e((string) ($row['title'] ?? '')) ?></b></div></a>
                <?php endforeach; ?>
                <?php if ($coming !== []): ?>
                <p class="g-empty" data-when-bare hidden>Nothing scheduled this week.</p>
                <?php endif; ?>
            </div>
        </section>

        <section class="g-panel" id="home-timers" hidden>
            <?php $panelHead('timer', 'Timers', '/clock#timers', 'Clock'); ?>
            <div class="g-home-list" id="home-timer-list"></div>
        </section>

        <?php if ($trip !== null): ?>
        <section class="g-panel" id="home-trip" data-private="trips" data-live="trip">
            <?php $panelHead('plane', (string) ($trip['name'] ?? 'Trip'), '/trips'); ?>
            <div class="g-panel-body">
                <?php if (!empty($trip['leave_label'])): ?>
                <p class="g-big"><?= e((string) $trip['leave_label']) ?></p>
                <p class="g-cap">until you leave</p>
                <?php else: ?>
                <p class="g-big"><?= ((int) ($trip['days'] ?? 0) === 0) ? 'Today' : (((int) $trip['days'] === 1) ? 'Tomorrow' : 'In ' . (int) $trip['days'] . ' days') ?></p>
                <p class="g-cap"><?= e((string) ($trip['destination'] ?? '')) ?></p>
                <?php endif; ?>
                <?php if (is_array($trip['flight'] ?? null)): ?>
                <p><?= e(trim('Flight ' . (string) ($trip['flight']['ident'] ?? '') . ' at ' . (string) ($trip['flight']['when'] ?? '') . (!empty($trip['flight']['gate']) ? ', gate ' . $trip['flight']['gate'] : ''))) ?></p>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($habitRows !== []): ?>
        <section class="g-panel" id="home-habits" data-private="trackers" data-live="habits">
            <?php $panelHead('list-checks', 'Habits today', '/settings/trackers', 'Edit'); ?>
            <div class="g-home-list">
                <?php foreach ($habitRows as $row): ?>
                <div class="g-row<?= $row['done'] ? ' done' : '' ?>" data-habit="<?= e((string) $row['id']) ?>">
                    <button type="button" class="g-tick" aria-pressed="<?= $row['done'] ? 'true' : 'false' ?>" aria-label="<?= e($row['name']) ?>"<?= $row['count'] ? ' data-count="1"' : '' ?>><?php $glassIcon($row['count'] && !$row['done'] ? 'plus' : 'check', 's14'); ?></button>
                    <div><b><?= e(trim($row['name'] . ' ' . $row['emoji'])) ?></b></div>
                    <small><?= e($row['detail']) ?></small>
                </div>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($log !== null): ?>
        <section class="g-panel" id="home-log" data-private="health" data-live="log">
            <?php $panelHead('activity', 'Quick log', '/health', 'Health'); ?>
            <div class="g-panel-body">
                <?php if (is_array($log['mood'] ?? null)): ?>
                <p class="g-cap">How is today going?</p>
                <div class="g-mood" data-metric="<?= e((string) $log['mood']['id']) ?>" role="group" aria-label="Mood">
                    <?php for ($n = $log['mood']['min']; $n <= $log['mood']['max']; $n++): ?>
                    <button type="button" data-value="<?= $n ?>" aria-pressed="<?= $log['mood']['value'] === $n ? 'true' : 'false' ?>" title="<?= e((string) ($log['mood']['labels'][$n] ?? $n)) ?>" aria-label="<?= e($n . ' ' . (string) ($log['mood']['labels'][$n] ?? '')) ?>"><?= $n ?></button>
                    <?php endfor; ?>
                </div>
                <?php endif; ?>
                <?php if (is_array($log['water'] ?? null)): $water = $log['water']; ?>
                <div id="home-water" data-key="<?= e($water['key']) ?>">
                    <div class="g-bar-row">
                        <div><span>Water</span><small><?= e($water['text']) ?></small></div>
                        <div class="g-bar"><i style="width: <?= e((string) (int) min(100, $water['goal'] > 0 ? round($water['value'] / $water['goal'] * 100) : 0)) ?>%"></i></div>
                    </div>
                    <div class="g-actions">
                        <?php foreach ($water['buttons'] as $button): ?>
                        <button type="button" class="g-btn" data-water="<?= $button['amount'] ?>">+<?= e($button['label']) ?></button>
                        <?php endforeach; ?>
                    </div>
                    <?php if (is_array($water['drinks'] ?? null)): $drinks = $water['drinks']; ?>
                    <div class="g-actions">
                        <button type="button" class="g-btn" data-drink="ag1" aria-pressed="<?= $drinks['ag1'] !== null ? 'true' : 'false' ?>"<?= $drinks['ag1'] !== null ? ' disabled' : '' ?>><?php $glassIcon($drinks['ag1'] !== null ? 'check' : 'leaf', 's14'); ?><?= $drinks['ag1'] !== null ? 'AG1 at ' . e((string) $drinks['ag1']['time']) : 'AG1' ?></button>
                        <button type="button" class="g-btn" data-drink="coffee"><?php $glassIcon('coffee', 's14'); ?>Coffee<?= $drinks['coffees'] > 0 ? ', ' . (int) $drinks['coffees'] . ' today' : '' ?></button>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>

        <section class="g-panel" id="home-money" data-private="money" data-live="money">
            <?php $panelHead('wallet', 'Money', '/money'); ?>
            <div class="g-panel-body">
                <?php if ($money !== null && ($money['left'] ?? null) !== null): ?>
                <p class="g-big<?= (float) $money['left'] < 0 ? ' neg' : '' ?>"><?= (float) $money['left'] < 0 ? '−' : '' ?>$<?= e(number_format(abs((float) $money['left']), 0)) ?></p>
                <p class="g-cap">safe to spend<?php if (($money['days'] ?? null) !== null): ?>, payday <?= (int) $money['days'] === 0 ? 'today' : ((int) $money['days'] === 1 ? 'tomorrow' : 'in ' . (int) $money['days'] . ' days') ?><?php endif; ?></p>
                <?php else: ?>
                <p class="g-page-sub">Set your payday and paycheck to see what is safe to spend.</p>
                <p class="g-actions"><a class="g-btn" href="/money?payday=1">Set payday</a></p>
                <?php endif; ?>
                <?php foreach (($money['bars'] ?? []) as $bar): ?>
                <?php $pct = (float) $bar['planned'] > 0 ? (int) max(0, min(100, round(((float) $bar['actual'] / (float) $bar['planned']) * 100))) : 0; ?>
                <div class="g-bar-row">
                    <div><span><?= e((string) $bar['label']) ?></span><small>$<?= e(number_format((float) $bar['actual'], 0)) ?> of $<?= e(number_format((float) $bar['planned'], 0)) ?></small></div>
                    <div class="g-bar<?= (float) $bar['actual'] > (float) $bar['planned'] ? ' over' : '' ?>"><i style="width: <?= e((string) $pct) ?>%"></i></div>
                </div>
                <?php endforeach; ?>
            </div>
        </section>

        <section class="g-panel" id="home-take">
            <div data-private="assistant"><?php $panelHead('sparkles', "Assistant's take"); ?></div>
            <div class="g-panel-body">
                <p id="home-take-text" class="g-page-sub" data-private="assistant">Reading today’s numbers…</p>
                <p class="g-page-sub" id="home-take-bare" data-private="assistant" hidden>Nothing to add right now.</p>
                <p id="home-take-sources" class="g-sources" data-private="assistant"></p>
                <div data-live="notes" data-private="notes">
                <?php if ($notes !== []): ?>
                <p class="g-cap">Recent notes</p>
                <?php foreach ($notes as $note): ?>
                <a class="g-row" href="<?= e($note['href']) ?>"><?php $glassIcon('file-text', 's14'); ?><div><b><?= e($note['title']) ?></b></div></a>
                <?php endforeach; ?>
                <?php endif; ?>
                </div>
            </div>
        </section>

        <?php if ($shopping !== null): ?>
        <section class="g-panel" id="home-shopping" data-private="shopping" data-live="shopping">
            <?php $panelHead('shopping-cart', 'Shopping', '/shopping', $shopping['open'] > 0 ? $shopping['open'] . ' to buy' : 'Open'); ?>
            <div class="g-home-list" id="home-shopping-list">
                <?php if ($shopping['items'] === []): ?>
                <p class="g-empty">Nothing to buy.</p>
                <?php endif; ?>
                <?php foreach ($shopping['items'] as $item): ?>
                <div class="g-row" data-shop="<?= e((string) $item['id']) ?>">
                    <button type="button" class="g-tick" aria-pressed="false" aria-label="<?= e('Bought ' . $item['text']) ?>"><?php $glassIcon('check', 's14'); ?></button>
                    <div><b><?= e($item['text']) ?></b></div>
                    <small><?= e(trim($item['amount'] . ($item['amount'] !== '' && $item['list'] !== '' ? ' · ' : '') . $item['list'])) ?></small>
                </div>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($servers !== []): ?>
        <section class="g-panel" id="home-servers" data-private="homelab" data-live="servers">
            <?php $panelHead('server', 'Servers', '/homelab'); ?>
            <div class="g-home-list" id="home-server-list">
                <?php foreach ($servers as $row): ?>
                <div class="g-row g-home-server"><i class="dot <?= e((string) ($row['tone'] ?? 'ok')) ?>"></i><div><b><?= e((string) ($row['name'] ?? '')) ?></b></div><small><?= e((string) ($row['detail'] ?? '')) ?></small></div>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($playing !== null): ?>
        <section class="g-panel" id="home-playing" data-private="media" data-live="playing">
            <?php $panelHead('music', 'Now playing', '/spotify'); ?>
            <div class="g-panel-body np" data-np>
                <span class="np-art" data-np-art data-url="<?= e((string) ($playing['image_url'] ?? '')) ?>"><?php if (!empty($playing['image_url'])): ?><img alt="" referrerpolicy="no-referrer" src="<?= e((string) $playing['image_url']) ?>"><?php else: ?><?php $glassIcon('music-2'); ?><?php endif; ?></span>
                <div class="np-copy">
                    <b data-np-title><?= e((string) ($playing['title'] ?? '')) ?></b>
                    <small data-np-artist><?= e((string) ($playing['artist'] ?? '')) ?></small>
                </div>
                <div class="np-controls">
                    <?php $thumb = static function (string $rating, string $icon, string $label) use ($playing, $glassIcon): void { $on = ($playing['rating'] ?? null) === $rating; ?>
                    <button type="button" data-np-rate="<?= e($rating) ?>"<?= $on ? ' class="is-on"' : '' ?> aria-pressed="<?= $on ? 'true' : 'false' ?>" aria-label="<?= e($label) ?>" title="<?= e($label) ?>"><?php $glassIcon($icon); ?></button>
                    <?php }; ?>
                    <?php $thumb('down', 'thumbs-down', 'Thumbs down, not for my playlists'); ?>
                    <button type="button" data-np-cmd="previous" aria-label="Previous" title="Previous"><?php $glassIcon('skip-back'); ?></button>
                    <button type="button" class="np-toggle<?= !empty($playing['playing']) ? ' is-playing' : '' ?>" data-np-cmd="toggle" aria-label="<?= !empty($playing['playing']) ? 'Pause' : 'Play' ?>" title="<?= !empty($playing['playing']) ? 'Pause' : 'Play' ?>"><span class="np-play"><?php $glassIcon('play'); ?></span><span class="np-pause"><?php $glassIcon('pause'); ?></span></button>
                    <button type="button" data-np-cmd="next" aria-label="Next" title="Next"><?php $glassIcon('skip-forward'); ?></button>
                    <?php $thumb('up', 'thumbs-up', 'Thumbs up'); ?>
                </div>
            </div>
        </section>
        <?php endif; ?>
    </div>
    <div class="g-home-foot">
        <button type="button" class="g-btn" id="home-widgets-toggle" aria-expanded="false" aria-controls="home-widgets"><?php $glassIcon('layout-dashboard', 's14'); ?><span>Show my widgets</span></button>
    </div>
</section>
