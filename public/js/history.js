function zkbInitHistory() {
    const root = document.getElementById('monthly-history');
    if (!root || root.dataset.ready) return;
    root.dataset.ready = '1';

    const months = JSON.parse(root.dataset.months);
    const yearNumber = new Intl.NumberFormat(undefined, { useGrouping: false });
    const sharePercent = new Intl.NumberFormat(undefined, { style: 'percent', minimumFractionDigits: 1, maximumFractionDigits: 1 });
    const tinyPercent = new Intl.NumberFormat(undefined, { style: 'percent', minimumFractionDigits: 3, maximumFractionDigits: 3 });
    const wholePercent = new Intl.NumberFormat(undefined, { style: 'percent' });
    const changePercent = new Intl.NumberFormat(undefined, {
        style: 'percent', signDisplay: 'exceptZero', minimumFractionDigits: 1, maximumFractionDigits: 1
    });
    const names = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const bars = root.querySelector('#history-bars');
    const change = root.querySelector('#history-change');
    const trend = root.querySelector('#history-trend');
    const range = root.querySelector('#history-range');
    const detail = root.querySelector('#history-detail');
    const point = root.querySelector('#history-point');
    const buttons = root.querySelectorAll('[data-metric]');
    const more = root.querySelector('#history-metric');
    const groups = {
        Combat: {
            pvp: ['PvP kills', 'count', 'Player kills excluding padding.'],
            npc: ['NPC kills', 'count', 'Losses attributed to NPCs.'],
            solo: ['Solo kills', 'count', 'PvP kills marked solo.'],
            soloShare: ['Solo PvP share', 'share', 'Solo kills as a percentage of all PvP kills.'],
            capitals: ['Capital losses', 'count', 'Capital hulls lost, including supercarriers and titans.'],
            supers: ['Supercarrier losses', 'count', 'Supercarriers destroyed, counted by victim hull.'],
            titans: ['Titan losses', 'count', 'Titans destroyed, counted by victim hull.'],
            structures: ['Structure losses', 'count', 'Victims in the structure category.'],
            ganks: ['Highsec ganks', 'count', 'Killmails flagged as highsec ganks.'],
            fw: ['Faction warfare kills', 'count', 'Caldari–Gallente and Amarr–Minmatar faction warfare kills.']
        },
        Economy: {
            iskDaily: ['ISK lost per day', 'isk', 'Total ISK lost divided by calendar days elapsed.'],
            median: ['Median ISK lost', 'isk', 'The middle killmail value, including hull and items.'],
            dropped: ['ISK dropped', 'isk', 'Value of items dropped as loot.'],
            destroyed: ['ISK destroyed', 'isk', 'Value destroyed, including hulls.'],
            droppable: ['Droppable ISK', 'isk', 'Value of items eligible to drop, whether dropped or destroyed.'],
            fitted: ['Fitted ISK', 'isk', 'Value of hulls and their fittings.'],
            loot: ['Loot fairy', 'share', 'Percentage of eligible item value that dropped, weighted by ISK.'],
            over1: ['Losses over 1b', 'share', 'Percentage of killmails worth more than 1 billion ISK.'],
            over10: ['Losses over 10b', 'share', 'Percentage of killmails worth more than 10 billion ISK.'],
            over100: ['Losses over 100b', 'share', 'Percentage of killmails worth more than 100 billion ISK.'],
            capitalShare: ['Capital ISK share', 'share', 'Percentage of total ISK lost on capital killmails.']
        },
        Participation: {
            characters: ['Active PvP characters', 'count', 'Distinct characters on either side of PvP kills.'],
            corporations: ['Active PvP corporations', 'count', 'Distinct player corporations on either side of PvP kills.'],
            alliances: ['Active PvP alliances', 'count', 'Distinct alliances on either side of PvP kills.'],
            systems: ['Active PvP systems', 'count', 'Solar systems with at least one PvP kill.'],
            perPilot: ['Kills per active character', 'ratio', 'Total PvP kills divided by unique active PvP characters.'],
            new: ['First-time PvP characters', 'count', 'Characters first seen in recorded PvP.'],
            returning: ['Returning characters', 'count', 'Characters whose first PvP activity this month followed at least 90 days without recorded PvP.']
        }
    };
    const metrics = {};
    for (const [title, options] of Object.entries(groups)) {
        const group = document.createElement('optgroup');
        group.label = title;
        for (const [id, option] of Object.entries(options)) {
            metrics[id] = option;
            const item = new Option(option[0], id);
            item.disabled = !Object.values(months).some(row => row[id === 'iskDaily' ? 'isk' : id] != null);
            group.append(item);
        }
        more.append(group);
    }
    more.onchange = () => selectMetric(more.value || 'kills');
    const split = root.querySelector('#history-split');
    const regions = JSON.parse(root.dataset.regions);
    if (split) split.onchange = renderBreakdown;
    let metric, values, keys, color, text, timeline, unitType;
    let start = 0;

    function describe(key) {
        return names[key % 100 - 1] + ' ' + yearNumber.format(Math.floor(key / 100)) + (months[key]?.partialDays ? ' (partial)' : '');
    }

    function calendarDays(key) {
        return new Date(Date.UTC(Math.floor(key / 100), key % 100, 0)).getUTCDate();
    }

    function monthLength(key) {
        return months[key]?.partialDays ?? calendarDays(key);
    }

    function search(key) {
        const date = Math.floor(key / 100) + '-' + String(key % 100).padStart(2, '0');
        return '/asearch/#' + encodeURIComponent(JSON.stringify({
            buttons: ['togglefilters', 'custom', 'attackers-and', 'either-and', 'sort-date', 'sort-desc', 'page1', 'allinvolved'],
            dtstart: date + '-01T00:00',
            dtend: date + '-' + String(monthLength(key)).padStart(2, '0') + 'T23:59'
        }));
    }

    function shareLabel(value) {
        return (value > 0 && value < .001 ? tinyPercent : sharePercent).format(value);
    }

    function format(value) {
        if (value == null) return '—';
        if (unitType === 'share') return shareLabel(value / 100);
        if (unitType === 'ratio') return value.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        return unitType === 'isk' ? formatISK(value) : Math.round(value).toLocaleString();
    }

    function percent(value, colored = true) {
        if (value == null) return '—';
        const label = changePercent.format(value / 100);
        if (Math.abs(value) < .05) return label;
        return colored ? `<span class="${value > 0 ? 'green' : 'red'}">${label}</span>` : label;
    }

    function selectMetric(next) {
        const first = timeline?.[start];
        metric = next;
        more.value = metrics[metric] ? metric : '';
        unitType = metrics[metric]?.[1] || (metric === 'isk' || metric === 'value' ? 'isk' : 'count');
        const isk = unitType === 'isk' || metric in groups.Economy;
        const description = root.querySelector('#history-definition');
        description.textContent = metrics[metric]?.[2] || '';
        color = isk ? 'var(--bs-warning)' : 'var(--bs-primary)';
        text = isk ? 'text-warning' : 'text-primary';
        values = {};
        for (const [key, row] of Object.entries(months)) {
            let value = row[metric];
            if (metric === 'daily') value = row.kills / monthLength(key);
            if (metric === 'iskDaily' && row.isk != null) value = row.isk / monthLength(key);
            if (metric === 'value' && row.isk != null && row.kills) value = row.isk / row.kills;
            if (value != null) values[key] = value;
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
        for (const button of buttons) {
            const active = button.dataset.metric === metric;
            button.setAttribute('aria-pressed', active);
            button.className = 'btn ' + (active ? (isk ? 'btn-warning' : 'btn-primary') : 'btn-secondary');
        }
        render();
    }

    function renderComparison() {
        const end = timeline[start + 23];
        const current = yearNumber.format(Math.floor(end / 100));
        const reference = yearNumber.format(Math.floor(end / 100) - 1);
        const offset = end % 100 !== 12;
        const primaryLabel = offset ? describe(timeline[start + 12]) + ' – ' + describe(end) : current;
        const priorLabel = offset ? describe(timeline[start]) + ' – ' + describe(timeline[start + 11]) : reference;
        const prorate = (unitType === 'count' && metric !== 'daily') || ['isk', 'dropped', 'destroyed', 'droppable', 'fitted'].includes(metric);
        const rows = names.map((_, i) => {
            const key = timeline[start + 12 + i];
            const name = names[key % 100 - 1];
            const value = values[key];
            const priorKey = timeline[start + i];
            const partial = months[key]?.partialDays;
            const actual = values[priorKey];
            const prorated = partial && prorate && value != null && actual != null;
            const prior = prorated ? actual * (partial - 1) / calendarDays(key) : actual;
            const diff = value != null && prior > 0 ? (value / prior - 1) * 100 : null;
            return { name, key, priorKey, value, prior, actual, partial, prorated, diff };
        }).filter(row => row.value != null || row.prior != null);
        const last = rows.findLast(row => row.value != null) || rows.at(-1);
        root.querySelector('#history-heading').textContent = offset ? '12-month comparison' : 'Year comparison';
        change.previousElementSibling.textContent = offset ? 'Change from the same month a year earlier' : current + ' change relative to ' + reference;
        root.querySelector('#history-legend').innerHTML = `<span class="${text}">■ ${primaryLabel}</span> <span class="ms-2">■ ${priorLabel}</span>`;
        const headers = root.querySelectorAll('th');
        headers[1].textContent = offset ? 'Recent' : current;
        headers[2].textContent = offset ? 'Prior' : reference;
        root.querySelector('tbody').innerHTML = rows.map(row => `
            <tr><td class="text-start">${row.value == null ? row.name : `<a href="${search(row.key)}">${row.name}</a>`}</td>
            <td class="${text}">${format(row.value)}</td><td>${format(row.prior)}</td><td>${percent(row.diff)}</td></tr>`).join('');
        const matched = rows.filter(row => row.diff != null);
        const note = root.querySelector('#history-note');
        note.textContent = matched.length
            ? 'Higher in ' + matched.filter(row => row.diff > 0).length.toLocaleString() + ' of ' + matched.length.toLocaleString() + ' comparable months.'
            : 'No matching months to compare.';
        if (last?.partial) {
            note.innerHTML += `<br>${describe(last.key)}`;
            if (last.prorated) note.innerHTML += ` · ${describe(last.priorKey)} prorated<br>${describe(last.priorKey)} actual ${format(last.actual)}`;
        }
        change.classList.toggle('d-none', !matched.length);
        change.previousElementSibling.hidden = !matched.length;
        const step = (bars.clientWidth - 52) / Math.max(1, rows.length);
        const peak = Math.max(.001, ...rows.flatMap(row => [row.value ?? 0, row.actual ?? 0]));
        const unit = 10 ** Math.floor(Math.log10(peak));
        const max = unitType === 'count' && peak < 10 ? Math.ceil(peak / 4) * 4 : Math.ceil(peak / unit * 4) * unit / 4;
        const swing = Math.ceil(Math.max(1, ...matched.map(row => Math.abs(row.diff))));
        let compare = '';
        let growth = '';
        for (const ratio of [0, .25, .5, .75, 1]) {
            const y = 188 - ratio * 174;
            compare += `<path d="M48 ${y}H${bars.clientWidth}" stroke="currentColor" opacity=".16"/>
                <text x="43" y="${y + 4}" text-anchor="end">${unitType === 'share' || unitType === 'ratio' ? format(max * ratio) : formatISK(max * ratio, 1)}</text>`;
        }
        for (const sign of [-1, 0, 1]) {
            const y = 53 - sign * 44;
            growth += `<path d="M48 ${y}H${bars.clientWidth}" stroke="currentColor" opacity="${sign ? .15 : .6}"/>
                <text x="43" y="${y + 4}" text-anchor="end">${wholePercent.format(sign * swing / 100)}</text>`;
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
                const left = center + (j ? 1 : -size - 1);
                const adjusted = j && row.prorated;
                compare += `<a href="${search(key)}" aria-label="${describe(key)}, ${format(value)}${adjusted ? ' prorated, ' + format(row.actual) + ' actual' : ''}">
                    <rect x="${left}" y="${188 - h}" width="${size}" height="${h}" fill="${j ? '#999' : color}" opacity="${months[key].partialDays ? .55 : 1}" rx="1"/>`;
                if (adjusted && row.actual > value) {
                    const full = row.actual / max * 174;
                    compare += `<rect x="${left}" y="${188 - full}" width="${size}" height="${full - h}" fill="#999" opacity=".35"/>
                        <path d="M${left} ${188 - h}h${size}" stroke="white" stroke-width="2"/>`;
                }
                compare += '</a>';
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
            detail.innerHTML = `<span>${describe(row.key)} <strong class="${text}">${format(row.value)}</strong></span>
                <span>${describe(row.priorKey)} ${format(row.prior)}${row.prorated ? ' prorated' : ''}</span>
                <span>${percent(row.diff)}</span>${row.prorated ? `<span>${format(row.actual)} actual</span>` : ''}`;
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

    function renderBreakdown() {
        const area = root.querySelector('#history-area');
        const key = root.querySelector('#history-key');
        const coverage = root.querySelector('#history-coverage');
        const period = timeline.slice(start, start + 24);
        root.querySelector('#history-period').textContent = range.textContent;
        const labels = {
            space: { highsec: 'Highsec', lowsec: 'Lowsec', nullsec: 'Nullsec', 'w-space': 'Wormholes', pochven: 'Pochven', abyssal: 'Abyssal', drifter: 'Drifter', other: 'Other' },
            zones: { au: 'AU / China', ru: 'Russia', eu: 'Europe', use: 'USA East', usw: 'USA West', other: 'Other' },
            fleet: Object.fromEntries(['1', '2–4', '5–9', '10–24', '25–49', '50–99', '100–999', '1000+'].map(size => [size, size])),
            combat: { pvp: 'PvP', npc: 'NPC', other: 'Other' },
            loot: { dropped: 'Dropped', destroyed: 'Destroyed' }
        }[split.value];
        if (split.value === 'fleet') {
            const number = new Intl.NumberFormat();
            for (const id in labels) labels[id] = labels[id].replace(/\d+/g, n => number.format(n));
        }
        const colors = split.value === 'space'
            ? ['#80c84a', '#ff982f', '#e84d36', '#b37bdd', '#999', '#e377a1', '#55addd', '#e1d9bd']
            : ['#2a9fd6', '#ff9800', '#36b6a3', '#ae89df', '#f06d7d', '#d3c65c', '#6981cb', '#aaa'];
        const step = (area.clientWidth - 36) / period.length;
        let plot = '';
        for (const pct of [0, 50, 100]) {
            const y = 182 - pct * 1.72;
            plot += `<text x="0" y="${y + 4}">${wholePercent.format(pct / 100)}</text><path d="M36 ${y}H${area.clientWidth}" stroke="currentColor" opacity=".25"/>`;
        }
        const columns = [];
        const lines = split.value === 'loot' ? [
            { id: 'droppable', name: 'Droppable', color: '#71f0d9', points: [] },
            { id: 'fitted', name: 'Fitted', color: '#fff', points: [] }
        ] : [];
        const legends = period.map((date, i) => {
            const row = months[date];
            const x = 36 + step * i;
            if (i % (step < 12 ? 8 : 6) === 0) plot += `<text x="${x}" y="203">${describe(date)}</text>`;
            if (!row?.sample) return '';
            let data = row[split.value];
            if (split.value === 'combat') data = { pvp: row.pvp, npc: row.npc, other: row.sample - row.pvp - row.npc };
            if (split.value === 'loot') data = { dropped: row.dropped, destroyed: row.destroyed };
            const total = Object.values(data).reduce((a, b) => a + b, 0);
            if (!total) return '';
            const bounds = columns[i] = [182];
            let legend = Object.entries(labels).map(([id, name], j) => {
                const value = data[id];
                const share = (value || 0) / total;
                bounds.push(bounds[j] - 172 * share);
                if (!value && split.value !== 'loot') return '';
                const amount = split.value === 'loot' ? formatISK(value) : value.toLocaleString();
                return `<span><span style="color:${colors[j]}">■ ${name}</span> ${amount} · ${shareLabel(share)}</span>`;
            }).join('');
            // Droppable and fitted overlap both outcomes. Plot each against total ISK.
            for (const line of lines) {
                const value = row[line.id];
                if (value == null) continue;
                const share = value / total;
                line.points[i] = 182 - 172 * share;
                legend += `<span><span style="color:${line.color}">━ ${line.name}</span> ${formatISK(value)} · ${shareLabel(share)}</span>`;
            }
            return legend;
        });
        // Join adjacent monthly shares at their midpoint, leaving gaps for missing months.
        columns.forEach((bounds, i) => {
            const x = 36 + step * i;
            const edge = (neighbor, j) => (bounds[j] + (columns[neighbor]?.[j] ?? bounds[j])) / 2;
            for (let j = 0; j < bounds.length - 1; j++) {
                const points = [j, j + 1].map(k => [
                    [x, edge(i - 1, k)], [x + step / 2, bounds[k]], [x + step, edge(i + 1, k)]
                ]);
                plot += `<polygon points="${points[0].concat(points[1].reverse()).join(' ')}" fill="${colors[j]}" opacity="${months[period[i]].partialDays ? .55 : .9}"/>`;
            }
        });
        for (const line of lines) {
            let path = '';
            line.points.forEach((y, i) => {
                const x = 36 + step * i;
                if (line.points[i - 1] == null) path += `M${x} ${y}`;
                path += `L${x + step / 2} ${y}`;
                if (line.points[i + 1] == null) path += `H${x + step}`;
            });
            plot += `<path d="${path}" fill="none" stroke="#111" stroke-width="4"/><path d="${path}" fill="none" stroke="${line.color}" stroke-width="2"/>`;
        }
        area.innerHTML = `<g fill="currentColor" font-size="11">${plot}</g>`;
        area.setAttribute('aria-label', split.selectedOptions[0].text + ' by month');
        let displayed;
        function show(index) {
            if (index === displayed) return;
            displayed = index;
            const date = period[index];
            const row = months[date];
            coverage.textContent = describe(date) + (row?.sample ? ' · ' + row.sample.toLocaleString() + ' killmails' : '');
            key.innerHTML = legends[index] || '—';
            const rank = m => Object.entries(m?.regions || {}).sort((a, b) => b[1] - a[1]);
            const previous = rank(months[timeline[start + index - 1]]);
            const rankings = rank(row);
            root.querySelector('#history-regions').innerHTML = rankings.map(([id, count], i) => {
                const prior = previous.findIndex(entry => entry[0] === id);
                const delta = prior - i;
                let movement = '<small class="align-middle fas fa-minus" aria-label="No comparison"></small>';
                if (prior >= 0 && !row.partialDays) {
                    const icon = delta > 0 ? 'fa-arrow-up green' : delta < 0 ? 'fa-arrow-down red' : 'fa-minus green';
                    const title = delta ? 'Previously ranked #' + (prior + 1).toLocaleString() : 'No change in rank';
                    movement = `<small class="align-middle fas ${icon}" title="${title}" aria-label="${title}"></small>`;
                    if (delta) movement += ' ' + Math.abs(delta).toLocaleString();
                }
                return `<tr><td>${(i + 1).toLocaleString()}</td><td class="text-start text-truncate" title="${regions[id] || id}"><a href="/region/${id}/">${regions[id] || id}</a></td><td>${count.toLocaleString()}</td><td>${movement}</td></tr>`;
            }).join('') + '<tr class="invisible" aria-hidden="true"><td colspan="4">&nbsp;</td></tr>'.repeat(10 - rankings.length);
        }
        const indexAt = event => Math.floor((event.clientX - area.getBoundingClientRect().left - 36) / step);
        area.onpointermove = event => {
            const index = indexAt(event);
            if (period[index]) show(index);
        };
        area.onpointerleave = () => show(period.length - 1);
        area.onclick = event => {
            const index = indexAt(event);
            if (!period[index]) return;
            start = Math.max(0, start + index - 23);
            render();
        };
        area.onpointerleave();
    }

    function render() {
        if (!keys.length || !bars.clientWidth) return;
        const width = trend.clientWidth / timeline.length;
        const bottom = trend.clientHeight - 23;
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
                const h = values[key] / (peak || 1) * (bottom - 6);
                plot += `<rect x="${x}" y="${bottom - h}" width="${width * .82}" height="${h}" fill="${color}" opacity="${months[key].partialDays ? .35 : .65}"/>`;
            }
            if (i >= 11) {
                const period = timeline.slice(i - 11, i + 1);
                if (period.every(k => values[k] != null && !months[k].partialDays)) {
                    const average = period.reduce((sum, k) => sum + values[k], 0) / 12;
                    averages[key] = average;
                    const yPos = bottom - average / (peak || 1) * (bottom - 6);
                    line += (averages[timeline[i - 1]] == null ? 'M' : 'L') + (x + width / 2) + ' ' + yPos + ' ';
                }
            }
            if ((i === 0 || key % 100 === 1) && x >= nextLabel && x < trend.clientWidth - 30) {
                nextLabel = x + 45;
                plot += `<text x="${x}" y="${bottom + 17}">${yearNumber.format(y)}</text>`;
            }
        });
        root.querySelector('#history-average').textContent = line ? '━ 12 month avg' : '12 complete months needed';
        if (line) plot += `<path d="${line}" stroke="white" stroke-width="2" stroke-linejoin="round" fill="none"/>`;
        trend.innerHTML = `<g fill="currentColor" font-size="11">${plot}</g>
            <rect width="${24 * width - 2}" y="1" height="${bottom - 2}" rx="3" fill="${color}" fill-opacity=".18" stroke="${color}" stroke-width="2"/>`;
        const block = trend.lastElementChild;
        trend.setAttribute('aria-valuemax', limit);
        trend.style.cursor = limit ? 'grab' : 'default';
        function position() {
            block.setAttribute('x', start * width + 1);
            range.textContent = describe(timeline[start]) + ' – ' + describe(timeline[start + 23]);
            trend.setAttribute('aria-valuenow', start);
            trend.setAttribute('aria-valuetext', range.textContent);
            renderComparison();
            if (split) renderBreakdown();
        }
        position();

        function move(index) {
            const next = Math.max(0, Math.min(limit, Math.round(index)));
            if (next === start) return;
            start = next;
            position();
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
            if (averages[key] != null) point.textContent += ' · 12 month avg ' + format(averages[key]);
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
