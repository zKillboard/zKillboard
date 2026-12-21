function zkbInitHistory() {
    const root = document.getElementById('monthly-history');
    if (!root || root.dataset.ready) return;
    root.dataset.ready = '1';

    const months = JSON.parse(root.dataset.months);
    const names = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const year = root.querySelector('#history-year');
    const baseline = root.querySelector('#history-prior');
    const bars = root.querySelector('#history-bars');
    const change = root.querySelector('#history-change');
    const trend = root.querySelector('#history-trend');
    const detail = root.querySelector('#history-detail');
    const point = root.querySelector('#history-point');
    const buttons = root.querySelectorAll('[data-metric]');
    let metric, values, keys, color, text, timeline;
    let start = 0;
    let rolling = false;

    function describe(key) {
        return names[key % 100 - 1] + ' ' + Math.floor(key / 100) + (months[key]?.partialDays ? ' (partial)' : '');
    }

    function monthLength(key) {
        return months[key]?.partialDays ?? new Date(Date.UTC(Math.floor(key / 100), key % 100, 0)).getUTCDate();
    }

    function search(key) {
        const date = Math.floor(key / 100) + '-' + String(key % 100).padStart(2, '0');
        return '/asearch/#' + encodeURIComponent(JSON.stringify({
            buttons: ['togglefilters', 'custom', 'attackers-and', 'either-and', 'sort-date', 'sort-desc', 'page1', 'allinvolved'],
            dtstart: date + '-01T00:00',
            dtend: date + '-' + String(monthLength(key)).padStart(2, '0') + 'T23:59'
        }));
    }

    function format(value) {
        if (value == null) return '—';
        return metric === 'kills' || metric === 'daily' ? Math.round(value).toLocaleString() : formatISK(value);
    }

    function percent(value, colored = true) {
        if (value == null) return '—';
        if (Math.abs(value) < .05) return '0.0%';
        const label = (value > 0 ? '+' : '') + value.toFixed(1) + '%';
        return colored ? `<span class="${value > 0 ? 'green' : 'red'}">${label}</span>` : label;
    }

    function selectMetric(next) {
        const first = timeline?.[start];
        metric = next;
        const isk = metric === 'isk' || metric === 'value';
        color = isk ? 'var(--bs-warning)' : 'var(--bs-primary)';
        text = isk ? 'text-warning' : 'text-primary';
        values = {};
        for (const [key, row] of Object.entries(months)) {
            if (isk && row.isk == null) continue;
            if (metric === 'value' && !row.kills) continue;
            values[key] = metric === 'daily' ? row.kills / monthLength(key)
                : metric === 'value' ? row.isk / row.kills : row[metric];
        }
        keys = Object.keys(values).map(Number);
        // Keep gaps on the time axis, even when fewer than 24 months have data.
        timeline = [];
        const date = new Date(Date.UTC(Math.floor(keys.at(-1) / 100), keys.at(-1) % 100 - 1, 1));
        while (timeline.length < 24 || timeline.at(-1) > keys[0]) {
            timeline.push(date.getUTCFullYear() * 100 + date.getUTCMonth() + 1);
            date.setUTCMonth(date.getUTCMonth() - 1);
        }
        timeline.reverse();
        const index = timeline.indexOf(first);
        start = Math.max(0, Math.min(index < 0 ? timeline.length : index, timeline.length - 24));
        const selected = Number(year.value);
        const comparison = Number(baseline.value);
        const years = [...new Set(keys.map(key => Math.floor(key / 100)))].reverse();
        for (const select of [year, baseline]) {
            select.replaceChildren(...years.map(y => new Option(y, y)));
        }
        if (years.includes(selected)) year.value = selected;
        if (years.length === 1) baseline.add(new Option('—', ''));
        baseline.disabled = years.length === 1;
        baseline.value = years.includes(comparison) && comparison !== Number(year.value)
            ? comparison : years.find(y => y !== Number(year.value)) ?? '';
        for (const button of buttons) {
            const active = button.dataset.metric === metric;
            button.setAttribute('aria-pressed', active);
            button.className = 'btn ' + (active ? (isk ? 'btn-warning' : 'btn-primary') : 'btn-secondary');
        }
        render();
    }

    function render() {
        if (!keys.length || !bars.clientWidth) return;
        if (!rolling) {
            const end = timeline.findLastIndex(key => key <= Number(year.value) * 100 + 12);
            start = Math.max(0, end - 23);
        }
        renderTrend();
        renderComparison();
    }

    function renderComparison() {
        const end = timeline[start + 23];
        const current = rolling ? Math.floor(end / 100) : Number(year.value);
        const reference = rolling ? current - 1 : Number(baseline.value);
        const offset = rolling && end % 100 !== 12;
        if (rolling) {
            year.value = current;
            baseline.value = reference;
        }
        root.querySelector('label[for="history-year"]').textContent = offset ? 'Ending in' : 'Compare';
        const primaryLabel = offset ? describe(timeline[start + 12]) + ' – ' + describe(end) : current;
        const priorLabel = offset ? describe(timeline[start]) + ' – ' + describe(timeline[start + 11]) : reference;
        // Selecting the other year swaps the comparison.
        year.onchange = () => {
            rolling = false;
            if (year.value === baseline.value) baseline.value = current;
            render();
        };
        baseline.onchange = () => {
            rolling = false;
            if (year.value === baseline.value) year.value = reference;
            render();
        };
        const rows = names.map((_, i) => {
            const key = rolling ? timeline[start + 12 + i] : current * 100 + i + 1;
            const name = names[key % 100 - 1];
            const value = values[key];
            const priorKey = rolling ? timeline[start + i] : reference * 100 + i + 1;
            const prior = values[priorKey];
            const partial = months[key]?.partialDays || months[priorKey]?.partialDays;
            const diff = !partial && value != null && prior > 0 ? (value / prior - 1) * 100 : null;
            return { name, key, priorKey, value, prior, partial, diff };
        }).filter(row => row.value != null || row.prior != null);
        const last = rows.findLast(row => row.value != null) || rows.at(-1);
        root.querySelector('#history-heading').textContent = offset ? '12-month comparison' : 'Year comparison';
        change.previousElementSibling.textContent = offset ? 'Change from the same month a year earlier' : current + ' change relative to ' + reference;
        root.querySelector('#history-legend').innerHTML = `<span class="${text}">■ ${primaryLabel}</span> <span class="ms-2" ${reference ? '' : 'hidden'}>■ ${priorLabel}</span>`;
        const headers = root.querySelectorAll('th');
        headers[1].textContent = offset ? 'Recent' : current;
        headers[2].textContent = offset ? 'Prior' : reference || '—';
        root.querySelector('tbody').innerHTML = rows.map(row => `
            <tr><td class="text-start">${row.value == null ? row.name : `<a href="${search(row.key)}">${row.name}</a>`}</td>
            <td class="${text}">${format(row.value)}</td><td>${format(row.prior)}</td><td>${row.partial ? 'Partial' : percent(row.diff)}</td></tr>`).join('');
        const matched = rows.filter(row => row.diff != null);
        root.querySelector('#history-note').textContent = matched.length
            ? 'Higher in ' + matched.filter(row => row.diff > 0).length + ' of ' + matched.length + ' comparable months.'
            : 'No matching months to compare.';
        change.classList.toggle('d-none', !matched.length);
        change.previousElementSibling.hidden = !matched.length;
        const step = (bars.clientWidth - 52) / Math.max(1, rows.length);
        const peak = Math.max(1, ...rows.flatMap(row => [row.value ?? 0, row.prior ?? 0]));
        const unit = 10 ** Math.floor(Math.log10(peak));
        const max = Math.ceil(peak / unit * 4) * unit / 4;
        const swing = Math.ceil(Math.max(1, ...matched.map(row => Math.abs(row.diff))));
        let compare = '';
        let growth = '';
        for (const ratio of [0, .25, .5, .75, 1]) {
            const y = 188 - ratio * 174;
            compare += `<path d="M48 ${y}H${bars.clientWidth}" stroke="currentColor" opacity=".16"/>
                <text x="43" y="${y + 4}" text-anchor="end">${formatISK(max * ratio, 1)}</text>`;
        }
        for (const sign of [-1, 0, 1]) {
            const y = 53 - sign * 44;
            growth += `<path d="M48 ${y}H${bars.clientWidth}" stroke="currentColor" opacity="${sign ? .15 : .6}"/>
                <text x="43" y="${y + 4}" text-anchor="end">${sign * swing}%</text>`;
        }
        rows.forEach((row, i) => {
            const x = 48 + step * i;
            const center = x + step / 2;
            const size = Math.min(32, step * .33);
            const label = `<text x="${center}" text-anchor="middle">${step < 24 ? row.name[0] : row.name}</text>`;
            for (const [j, value] of [row.value, row.prior].entries()) {
                if (value == null) continue;
                const h = value / max * 174;
                const key = j ? row.priorKey : row.key;
                compare += `<a href="${search(key)}" aria-label="${describe(key)}, ${format(value)}">
                    <rect x="${center + (j ? 1 : -size - 1)}" y="${188 - h}" width="${size}" height="${h}" fill="${j ? '#999' : color}" opacity="${months[key].partialDays ? .55 : 1}" rx="1"/></a>`;
            }
            if (row.diff != null) {
                const h = row.diff / swing * 44;
                growth += `<a href="${search(row.key)}" aria-label="${describe(row.key)}, ${percent(row.diff, false)}">
                    <rect x="${center - size}" y="${53 - Math.max(h, 0)}" width="${2 * size}" height="${Math.abs(h)}" fill="${color}" opacity="${h < 0 ? .55 : 1}"/></a>`;
            }
            compare += `<g transform="translate(0 207)">${label}</g>`;
            growth += `<g transform="translate(0 118)">${label}</g>`;
        });
        function show(row) {
            detail.innerHTML = `${describe(row.key)} <strong class="${text}">${format(row.value)}</strong>`;
            if (reference) detail.innerHTML += ` · ${describe(row.priorKey)} ${format(row.prior)}${row.partial ? '' : ' · ' + percent(row.diff)}`;
        }
        if (!last) {
            detail.textContent = 'No data for this period.';
            bars.replaceChildren();
            change.replaceChildren();
            return;
        }
        show(last);
        for (const chart of [bars, change]) {
            chart.innerHTML = `<g fill="currentColor" font-size="11">${chart === bars ? compare : growth}</g>`;
            chart.onpointermove = event => {
                const x = event.clientX - chart.getBoundingClientRect().left;
                show(rows[Math.floor((x - 48) / step)] || last);
            };
            chart.onpointerleave = () => show(last);
        }
    }

    function renderTrend() {
        const width = trend.clientWidth / timeline.length;
        const limit = timeline.length - 24;
        const peak = Math.max(...Object.values(values));
        const averages = {};
        let line = '';
        let nextLabel = 0;
        let plot = '';
        timeline.forEach((key, i) => {
            const x = i * width;
            const y = Math.floor(key / 100);
            if (values[key] != null) {
                const h = values[key] / Math.max(1, peak) * 140;
                plot += `<rect x="${x}" y="${148 - h}" width="${width * .82}" height="${h}" fill="${color}" opacity="${months[key].partialDays ? .35 : .65}"/>`;
            }
            if (i >= 11) {
                const period = timeline.slice(i - 11, i + 1);
                if (period.every(k => values[k] != null && !months[k].partialDays)) {
                    const average = period.reduce((sum, k) => sum + values[k], 0) / 12;
                    averages[key] = average;
                    const yPos = 148 - average / Math.max(1, peak) * 140;
                    line += (averages[timeline[i - 1]] == null ? 'M' : 'L') + (x + width / 2) + ' ' + yPos + ' ';
                }
            }
            if ((i === 0 || key % 100 === 1) && x >= nextLabel && x < trend.clientWidth - 30) {
                nextLabel = x + 45;
                plot += `<text x="${x}" y="166">${y}</text>`;
            }
        });
        root.querySelector('#history-average').textContent = line ? '━ 12-month average' : '12 complete months needed';
        if (line) plot += `<path d="${line}" stroke="white" stroke-width="2" stroke-linejoin="round" fill="none"/>`;
        trend.innerHTML = `<g fill="currentColor" font-size="11">${plot}</g>
            <rect width="${24 * width - 2}" y="1" height="146" rx="3" fill="${color}" fill-opacity=".18" stroke="${color}" stroke-width="2"/>`;
        const block = trend.lastElementChild;
        const range = root.querySelector('#history-range');
        trend.setAttribute('aria-valuemax', limit);
        trend.style.cursor = limit ? 'grab' : 'default';
        function position() {
            block.setAttribute('x', start * width + 1);
            range.textContent = describe(timeline[start]) + ' – ' + describe(timeline[start + 23]);
            trend.setAttribute('aria-valuenow', start);
            trend.setAttribute('aria-valuetext', range.textContent);
        }
        position();

        function move(index) {
            const next = Math.max(0, Math.min(limit, Math.round(index)));
            if (next === start && rolling) return;
            start = next;
            rolling = true;
            position();
            renderComparison();
        }

        const at = event => (event.clientX - trend.getBoundingClientRect().left) / width;
        let grab;
        trend.onpointerdown = event => {
            if (!limit || !event.isPrimary || event.button !== 0) return;
            const x = at(event);
            grab = x >= start && x < start + 24 ? x - start : 12;
            trend.setPointerCapture(event.pointerId);
            trend.style.cursor = 'grabbing';
            move(x - grab);
        };
        trend.onpointermove = event => {
            if (trend.hasPointerCapture(event.pointerId)) move(at(event) - grab);
            const key = timeline[Math.floor(at(event))];
            if (!key) return;
            point.textContent = describe(key) + ' · ' + format(values[key]);
            if (averages[key] != null) point.textContent += ' · 12-month avg ' + format(averages[key]);
        };
        trend.onlostpointercapture = () => {
            trend.style.cursor = 'grab';
        };
        trend.onkeydown = event => {
            if (!limit) return;
            const steps = { ArrowLeft: -1, ArrowRight: 1, PageUp: 12, PageDown: -12, Home: -limit, End: limit };
            if (!(event.key in steps)) return;
            event.preventDefault();
            move(start + steps[event.key]);
        };
        const peakMonth = keys.find(key => values[key] === peak);
        trend.onpointerleave = () => {
            point.textContent = 'Peak · ' + describe(peakMonth) + ' · ' + format(peak);
            if (limit) point.textContent += '  ·  Drag to compare two 12-month periods.';
        };
        trend.onpointerleave();
    }

    for (const button of buttons) {
        if (['isk', 'value'].includes(button.dataset.metric)) button.disabled = !Object.values(months).some(row => row.isk != null);
        button.onclick = () => selectMetric(button.dataset.metric);
    }
    selectMetric('kills');
    let width;
    new ResizeObserver(() => {
        if (width === root.clientWidth) return;
        width = root.clientWidth;
        render();
    }).observe(root);
}
zkbInitHistory();
