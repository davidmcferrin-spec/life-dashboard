/** health-trend.js — the Trend panel on Health. One metric over the range picked at the top of the page. */
'use strict';

const HealthTrend = (function () {
    const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const DAY = 86400000;
    const at = (day) => Date.parse(day + 'T00:00:00Z');

    /** Round steps that cover low to high, about four of them. Minutes go in hours. */
    function ticks(low, high, time) {
        const unit = time && high > 90 ? 60 : 1;
        const span = (high - low) / unit || Math.abs(high) / unit || 1;
        const size = Math.pow(10, Math.floor(Math.log10(span / 4)));
        const step = [1, 2, 5, 10].map((n) => n * size).find((n) => span / n <= 5) * unit;
        const out = [];
        for (let i = Math.floor(low / step + 1e-9); ; i++) {
            out.push(Math.round(i * step * 1000) / 1000);
            if (i * step >= high - 1e-9) return out;
        }
    }

    /** Runs of points with nothing long missing between them, so a line is not drawn over a year with no reading. */
    function runs(points, size) {
        const gap = { day: 7, week: 35, month: 125 }[size] * DAY;
        const out = [];
        points.forEach(function (point, i) {
            if (i === 0 || at(point.from) - at(points[i - 1].from) > gap) out.push([]);
            out[out.length - 1].push(point);
        });
        return out;
    }

    function dayName(day) {
        return MONTHS[Number(day.slice(5, 7)) - 1] + ' ' + Number(day.slice(8)) + ', ' + day.slice(0, 4);
    }

    /** What a bucket is called. */
    function when(point, size) {
        if (size === 'month') return MONTHS[Number(point.from.slice(5, 7)) - 1] + ' ' + point.from.slice(0, 4);
        return (size === 'week' ? 'Week of ' : '') + dayName(point.from);
    }

    /** Marks along the bottom: years, months, or days, as many as fit. */
    function marks(from, to, room) {
        const start = at(from);
        const span = Math.max(1, (at(to) - start) / DAY);
        const out = [];
        if (span > 730) {
            for (let year = Number(from.slice(0, 4)) + 1; year <= Number(to.slice(0, 4)); year++) out.push([at(year + '-01-01'), String(year)]);
        } else if (span > 120) {
            const date = new Date(from.slice(0, 7) + '-01T00:00:00Z');
            for (;;) {
                date.setUTCMonth(date.getUTCMonth() + 1);
                if (date.getTime() > at(to)) break;
                out.push([date.getTime(), MONTHS[date.getUTCMonth()]]);
            }
        } else {
            for (let i = 0; i <= span; i++) {
                const day = new Date(start + i * DAY).toISOString().slice(0, 10);
                out.push([at(day), dayName(day).split(',')[0]]);
            }
        }
        const every = Math.ceil(out.length / Math.max(2, Math.floor(room)));
        return out.filter((_, i) => i % every === 0);
    }

    return { ticks, runs, marks, when, dayName, at };
})();

(function () {
    const chart = typeof document === 'undefined' ? null : document.getElementById('health-trend-chart');
    if (!chart || !window.LD) return;
    const T = HealthTrend;
    const esc = window.LD.esc;
    const pick = document.getElementById('health-trend-metric');
    const stats = document.getElementById('health-trend-stats');
    const years = document.getElementById('health-trend-years');
    const span = document.getElementById('health-trend-when');
    const error = document.getElementById('health-trend-error');
    const RANGE = { 0: 'Everything stored', 7: 'Last 7 days', 30: 'Last 30 days', 90: 'Last 90 days', 365: 'Last year' };
    let days = 30;
    let metric = 'steps';
    let data = null;
    let seq = 0;

    const unit = () => (data.unit ? ' ' + data.unit : '');
    const many = (n) => n.toLocaleString('en-US') + ' ' + (data.added ? 'workout' : 'day') + (n === 1 ? '' : 's');
    function axis(value) {
        if (data.time) return value >= 60 || value === 0 ? Math.round(value / 6) / 10 + ' h' : value + ' min';
        return value.toLocaleString('en-US', { maximumFractionDigits: 2 });
    }
    const stat = (value, label) => '<div><b>' + esc(value) + '</b><small>' + esc(label) + '</small></div>';

    function paintStats() {
        const whole = data.whole;
        if (!whole) {
            stats.innerHTML = '';
            return;
        }
        const out = [stat(whole.text + unit(), data.added ? 'Total, ' + many(whole.count) : 'Average of ' + many(whole.count))];
        if (data.before) out.push(stat(data.before.text + unit(), data.days === 365 ? 'The year before' : 'The ' + data.days + ' days before'));
        if (whole.count > 1) out.push(stat(whole.high + unit(), data.added ? 'Longest workout' : 'Highest day'), stat(whole.low + unit(), data.added ? 'Shortest workout' : 'Lowest day'));
        stats.innerHTML = out.join('');
    }

    function paintYears() {
        // One year has nothing to compare with.
        if (days !== 0 && days !== 365 || data.years.length < 2) {
            years.innerHTML = '';
            return;
        }
        const heads = data.added ? ['Year', 'Total', 'Workouts', 'Longest'] : ['Year', 'Average', 'Highest', 'Lowest', 'Days'];
        years.innerHTML = '<div class="trend-table"><table class="g-days"><thead><tr>' + heads.map((head) => '<th scope="col">' + head + '</th>').join('') + '</tr></thead><tbody>'
            + data.years.map(function (row) {
                const cells = data.added ? [row.text, row.count.toLocaleString('en-US'), row.high] : [row.text, row.high, row.low, row.count];
                return '<tr><td>' + row.year + '</td>' + cells.map((cell) => '<td>' + esc(cell) + '</td>').join('') + '</tr>';
            }).join('') + '</tbody></table></div>';
    }

    function paintChart() {
        const points = data.points;
        if (!points.length) {
            chart.innerHTML = '<p class="mc-note">Nothing stored in this range.</p>';
            return;
        }
        const w = Math.max(240, chart.clientWidth);
        const h = 220;
        const bars = data.draw === 'bar';
        const values = points.flatMap((point) => (point.second === undefined ? [point.value] : [point.value, point.second]));
        const steps = T.ticks(bars ? Math.min(0, ...values) : Math.min(...values), Math.max(...values), data.time);
        const low = steps[0];
        const high = steps[steps.length - 1];
        const left = 8 + 7 * Math.max(...steps.map((step) => axis(step).length));
        const size = { day: 1, week: 7, month: 30.4 }[data.size] * 86400000;
        const start = Math.min(T.at(data.from), T.at(points[0].from));
        const end = T.at(points[points.length - 1].from) > T.at(data.to) - size ? T.at(points[points.length - 1].from) + size : T.at(data.to) + 86400000;
        const x = (time) => left + ((time - start) / (end - start)) * (w - left - 6);
        const y = (value) => 10 + (1 - (value - low) / (high - low || 1)) * (h - 34);
        const wide = x(start + size) - x(start);
        const mid = (point) => x(T.at(point.from) + size / 2);
        const grid = steps.map((step) => '<line class="trend-grid" x1="' + left + '" x2="' + w + '" y1="' + y(step) + '" y2="' + y(step) + '"/><text x="' + (left - 8) + '" y="' + (y(step) + 4) + '" text-anchor="end">' + esc(axis(step)) + '</text>').join('')
            + T.marks(data.from, data.to, (w - left) / 56).filter(([time]) => x(time) < w - 20).map(([time, name]) => '<text x="' + x(time) + '" y="' + (h - 6) + '">' + esc(name) + '</text>').join('');
        function line(key, cls) {
            const have = points.filter((point) => point[key] !== undefined);
            return T.runs(have, data.size).map((run) => '<path class="trend-line ' + cls + '" d="' + run.map((point, i) => (i ? 'L' : 'M') + mid(point).toFixed(1) + ' ' + y(point[key]).toFixed(1)).join('') + '"/>'
                + (run.length === 1 || have.length <= 40 ? run.map((point) => '<circle class="trend-dot ' + cls + '" cx="' + mid(point).toFixed(1) + '" cy="' + y(point[key]).toFixed(1) + '" r="3"/>').join('') : '')).join('');
        }
        const thick = Math.max(1, Math.min(28, wide - (wide > 5 ? 2 : 0.5)));
        const drawn = bars
            ? points.map(function (point) {
                const top = y(Math.max(0, point.value));
                return '<rect class="trend-bar" x="' + (mid(point) - thick / 2).toFixed(1) + '" y="' + top.toFixed(1) + '" width="' + thick.toFixed(1) + '" height="' + Math.max(1, Math.abs(y(Math.min(0, point.value)) - top)).toFixed(1) + '" rx="' + Math.min(3, thick / 4) + '"/>';
            }).join('')
            : line('value', '') + line('second', 'is-second');
        const each = { day: 'day', week: 'week', month: 'month' }[data.size];
        chart.innerHTML = (points.every((point) => point.second === undefined) ? '' : '<div class="legend"><span><i></i>Systolic</span><span><i class="is-second"></i>Diastolic</span></div>')
            + '<svg tabindex="0" role="img" width="' + w + '" height="' + h + '" viewBox="0 0 ' + w + ' ' + h + '" aria-label="' + esc(data.label + ' by ' + each + ', ' + T.dayName(data.from) + ' to ' + T.dayName(data.to) + '. Use the arrow keys to read each ' + each + '.') + '">'
            + grid + drawn + '<line class="trend-at" y1="10" y2="' + (h - 24) + '" visibility="hidden"/></svg><div class="trend-tip" role="status" hidden></div>';
        const svg = chart.querySelector('svg');
        const rule = chart.querySelector('.trend-at');
        const tip = chart.querySelector('.trend-tip');
        let on = -1;
        function show(i) {
            on = i;
            const point = points[i];
            tip.hidden = !point;
            rule.setAttribute('visibility', point ? 'visible' : 'hidden');
            if (!point) return;
            const cx = mid(point);
            rule.setAttribute('x1', cx);
            rule.setAttribute('x2', cx);
            tip.innerHTML = '<b>' + esc(point.text + unit()) + '</b><span>' + esc(T.when(point, data.size)) + '</span>'
                + (data.size === 'day' && !data.added ? '' : '<span>' + esc((data.added ? '' : 'Average of ') + many(point.count)) + '</span>');
            // Beside the mark, on the side with room.
            tip.style.left = Math.max(0, cx + 14 + tip.offsetWidth > w ? cx - 14 - tip.offsetWidth : cx + 14) + 'px';
        }
        function near(event) {
            const px = event.clientX - svg.getBoundingClientRect().left;
            let best = 0;
            points.forEach((point, i) => { if (Math.abs(mid(point) - px) < Math.abs(mid(points[best]) - px)) best = i; });
            show(best);
        }
        svg.addEventListener('pointermove', near);
        svg.addEventListener('pointerdown', near);
        svg.addEventListener('pointerleave', (event) => { if (event.pointerType === 'mouse') show(-1); });
        svg.addEventListener('blur', () => show(-1));
        svg.addEventListener('keydown', function (event) {
            const by = { ArrowLeft: -1, ArrowRight: 1 }[event.key];
            if (!by) return;
            event.preventDefault();
            show(on < 0 ? points.length - 1 : Math.max(0, Math.min(points.length - 1, on + by)));
        });
    }

    function paint() {
        span.textContent = days === 0 && data.points.length ? T.dayName(data.from) + ' to today' : RANGE[days];
        pick.innerHTML = data.metrics.map((one) => '<option value="' + esc(one.metric) + '"' + (one.metric === metric ? ' selected' : '') + '>' + esc(one.label) + '</option>').join('');
        pick.hidden = data.metrics.length === 0;
        paintStats();
        paintChart();
        paintYears();
    }

    async function load() {
        const mine = ++seq;
        try {
            const answer = await window.LD.api.get('/health/history?metric=' + metric + '&days=' + days);
            if (mine !== seq) return;
            data = answer;
            // Nothing for this one, but there is for another.
            if (data.metrics.length && !data.metrics.some((one) => one.metric === metric)) {
                metric = data.metrics[0].metric;
                return load();
            }
            error.textContent = '';
            paint();
        } catch (err) {
            if (mine === seq) error.textContent = 'The trend did not load. ' + err.message;
        }
    }

    pick.addEventListener('change', function () {
        metric = pick.value;
        load();
    });
    let width = chart.clientWidth;
    new ResizeObserver(function () {
        if (!data || chart.clientWidth === width) return;
        width = chart.clientWidth;
        paintChart();
    }).observe(chart);

    /** Today has no trend of its own, so it shows the last 30 days. */
    window.HealthTrend = { show: function (range) { days = range === 1 ? 30 : range; load(); } };
})();

if (typeof module !== 'undefined') module.exports = HealthTrend;
