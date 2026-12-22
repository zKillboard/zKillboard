function zkbInitHomeActivity() {
    const section = document.getElementById('home-activity');
    if (!section || section.dataset.ready) return;
    section.dataset.ready = '1';

    const days = JSON.parse(section.dataset.days);
    const dates = Object.keys(days).slice(-90);
    const today = new Date().toISOString().slice(0, 10);
    const dateOptions = { month: 'short', day: 'numeric', timeZone: 'UTC' };
    const tickDate = new Intl.DateTimeFormat(undefined, dateOptions);
    const detailDate = new Intl.DateTimeFormat(undefined, { ...dateOptions, weekday: 'short' });
    const labels = dates.map(date => tickDate.format(new Date(date)));
    const charts = section.querySelectorAll('svg');
    const output = section.querySelector('output');
    const averages = {};
    let selected = dates.length - 1;

    section.classList.remove('d-none');

    function openSearch() {
        const date = dates[selected];
        location.href = '/asearch/#' + encodeURIComponent(JSON.stringify({
            buttons: ['togglefilters', 'custom', 'attackers-and', 'either-and', 'sort-date', 'sort-desc', 'page1', 'allinvolved'],
            dtstart: date + 'T00:00',
            dtend: date + 'T23:59'
        }));
    }

    function formatValue(metric, value) {
        return metric === 'kills' ? Math.round(value).toLocaleString() : formatISK(value);
    }

    function inspect(index) {
        selected = Math.max(0, Math.min(dates.length - 1, index));
        const date = dates[selected];
        const day = days[date];
        output.querySelector('time').textContent = detailDate.format(new Date(date)) + (date === today ? ' (partial)' : '');
        output.title = new Date(date).toLocaleDateString(undefined, { timeZone: 'UTC' }) + ' · ' + day.isk.toLocaleString() + ' ISK lost';
        for (const chart of charts) {
            const metric = chart.dataset.metric;
            output.querySelector(`[data-value="${metric}"]`).textContent = formatValue(metric, day[metric]);
            const average = averages[metric][selected + 1] ?? averages[metric].at(-1);
            output.querySelector(`[data-value="${metric}-7"]`).textContent = formatValue(metric, average);
            const x = 40 + (selected + .5) * chart.dataset.step;
            chart.querySelector('line')?.setAttribute('transform', 'translate(' + x + ' 0)');
        }
    }

    for (const chart of charts) {
        const metric = chart.dataset.metric;
        const history = Object.values(days).map(day => day[metric]);
        const values = history.slice(-90);
        // Keep today's partial bar and total, but only average completed UTC days.
        const complete = dates.at(-1) === today ? history.slice(0, -1) : history;
        const total = values.reduce((sum, value) => sum + value, 0);
        const summary = chart.previousElementSibling;
        summary.querySelector('strong').textContent = formatValue(metric, total);
        summary.querySelector('[data-daily-average]').textContent = formatValue(metric, complete.slice(-90).reduce((sum, value) => sum + value, 0) / 90);
        const color = metric === 'kills' ? 'var(--bs-primary)' : 'var(--bs-warning)';
        averages[metric] = complete.slice(6).map((_, i) =>
            complete.slice(i, i + 7).reduce((sum, value) => sum + value, 0) / 7
        );
        // Give the 95th percentile 20% headroom and keep the full trend line visible.
        const sorted = [...values].sort((a, b) => a - b);
        const peak = Math.max(1, sorted[Math.ceil(sorted.length * .95) - 1] * 1.2, ...averages[metric]);
        const unit = 10 ** Math.floor(Math.log10(peak));
        const max = Math.ceil(peak / unit * 2) * unit / 2;
        chart.onpointerdown = chart.onpointermove = event => {
            inspect(Math.floor((event.clientX - chart.getBoundingClientRect().left - 40) / chart.dataset.step));
        };
        chart.onpointerleave = event => {
            if (event.pointerType === 'mouse') inspect(dates.length - 1);
        };
        chart.onclick = openSearch;
        chart.onkeydown = event => {
            if (event.key === 'Enter') openSearch();
            if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
                event.preventDefault();
                inspect(selected + (event.key === 'ArrowLeft' ? -1 : 1));
            }
        };

        new ResizeObserver(() => {
            const width = chart.clientWidth;
            if (width <= 48) return;
            const step = (width - 48) / dates.length;
            chart.dataset.step = step;
            const x = i => 40 + (i + .5) * step;
            const y = value => 114 - 104 * value / max;
            let svg = '';
            for (const value of [0, max / 2, max]) {
                svg += `<path d="M40 ${y(value)}H${width - 8}" stroke="currentColor" opacity=".14"/>
                    <text fill="${color}" x="35" y="${y(value) + 4}" text-anchor="end">${formatISK(value, 1)}</text>`;
            }
            const ticks = width < 440 ? [0, 30, 60, 89] : [0, 22, 45, 67, 89];
            for (const i of ticks) {
                svg += `<text x="${x(i)}" y="133" text-anchor="${i === 0 ? 'start' : i === 89 ? 'end' : 'middle'}">${dates[i] === today ? 'Today' : labels[i]}</text>`;
            }
            values.forEach((value, i) => {
                const top = y(Math.min(value, max));
                svg += `<rect x="${x(i) - step * .4}" y="${top}" width="${step * .8}" height="${114 - top}" fill="${color}" opacity=".4"/>`;
                if (value > max) {
                    const half = Math.min(4, step * .45);
                    svg += `<path d="M${x(i) - half} 8 L${x(i)} 2 L${x(i) + half} 8 Z" fill="${color}"/>`;
                }
            });
            // The prior week anchors the line at the left edge of the visible window.
            const points = averages[metric].map((value, i) => Math.max(40, x(i - 1)) + ',' + y(value)).join(' ');
            svg += `<polyline points="${points}" fill="none" stroke="${color}" stroke-width="2.5" stroke-linejoin="round"/>`;
            chart.innerHTML = `<g font-size="11" fill="currentColor">${svg}</g><line y1="8" y2="114" stroke="currentColor" opacity=".75" stroke-dasharray="3 3"/>`;
            inspect(selected);
        }).observe(chart);
    }
}

zkbInitHomeActivity();
