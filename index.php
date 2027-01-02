<?php
require __DIR__ . '/auth.php';
$me  = require_login();
$cfg = require __DIR__ . '/config.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Energy Monitor</title>
<link rel="icon" href="favicon.svg" type="image/svg+xml">
<link rel="icon" href="favicon-32.png" type="image/png" sizes="32x32">
<link rel="apple-touch-icon" href="apple-touch-icon.png">
<meta name="theme-color" content="#3a6ea5">
<style>
:root {
	--bg: #f6f7f9; --card: #fff; --text: #1b1f24; --muted: #6a737d; --line: #e3e6ea;
	--imp: #d1495b; --exp: #2a9d8f; --free: #f2a7b0; --accent: #3a6ea5;
	--c0: #3a6ea5; --c1: #e9a23b; --c2: #2a9d8f;
}
@media (prefers-color-scheme: dark) {
	:root { --bg: #111418; --card: #1a1f25; --text: #e6e8eb; --muted: #8b949e; --line: #2b323a;
		--imp: #ef6f7f; --exp: #4cc3b4; --free: #8e3a46; --accent: #6ea4dc; --c0: #6ea4dc; --c1: #f0b85a; --c2: #4cc3b4; }
}
* { box-sizing: border-box; }
body { margin: 0; background: var(--bg); color: var(--text); font: 15px/1.4 system-ui, -apple-system, "Segoe UI", sans-serif; }
main { max-width: 1100px; margin: 0 auto; padding: 16px; }
header { display: flex; align-items: center; gap: 10px; margin-bottom: 14px; }
h1 { font-size: 20px; margin: 0; font-weight: 600; }
#dot { width: 9px; height: 9px; border-radius: 50%; background: var(--muted); }
#dot.ok { background: var(--exp); } #dot.err { background: var(--imp); }
#upd { color: var(--muted); font-size: 13px; margin-left: auto; }
header form { margin: 0; }
.out { border: 1px solid var(--line); background: var(--card); color: var(--muted); border-radius: 8px; padding: 5px 10px; font: inherit; font-size: 13px; cursor: pointer; }
.out:hover { color: var(--text); }
.tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 12px; margin-bottom: 16px; }
.card { background: var(--card); border: 1px solid var(--line); border-radius: 10px; padding: 14px 16px; }
.tile .name { font-weight: 600; display: flex; align-items: center; gap: 8px; }
.tile .name i { width: 10px; height: 10px; border-radius: 3px; display: inline-block; }
.tile .pw { font-size: 32px; font-weight: 650; font-variant-numeric: tabular-nums; margin: 4px 0 0; }
.tile .dir { font-size: 13px; font-weight: 600; }
.tile .meta, .tile .today { color: var(--muted); font-size: 13px; font-variant-numeric: tabular-nums; }
.tile .today { margin-top: 6px; border-top: 1px solid var(--line); padding-top: 6px; }
.imp { color: var(--imp); } .exp { color: var(--exp); }
.sums { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px 16px; }
.sums div { font-variant-numeric: tabular-nums; }
.sums span { display: block; color: var(--muted); font-size: 13px; }
.sums b { font-size: 20px; font-weight: 650; }
.sums i { display: inline-block; width: 10px; height: 10px; border-radius: 3px; margin-right: 6px; }
.sums .br { grid-column: 1 / -1; margin-top: -10px; }   /* starts a new row; the margin cancels its extra gap */
.controls { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin-bottom: 12px; }
.seg { display: inline-flex; border: 1px solid var(--line); border-radius: 8px; overflow: hidden; background: var(--card); }
.seg button { border: 0; background: none; color: var(--text); padding: 7px 12px; font: inherit; cursor: pointer; }
.seg button + button { border-left: 1px solid var(--line); }
.seg button.on { background: var(--accent); color: #fff; }
.nav { display: inline-flex; align-items: center; gap: 6px; }
.nav button { border: 1px solid var(--line); background: var(--card); color: var(--text); border-radius: 8px; width: 34px; height: 34px; font-size: 16px; cursor: pointer; }
#period { min-width: 130px; text-align: center; font-weight: 600; }
.card h2 { font-size: 14px; margin: 0 0 8px; color: var(--muted); font-weight: 600; }
.chart { position: relative; height: 300px; }
.stack { display: grid; gap: 12px; }
#err { color: var(--imp); }
@media (max-width: 560px) { .chart { height: 240px; } .tile .pw { font-size: 28px; } }
</style>
</head>
<body>
<main>
	<header><span id="dot"></span><h1>Energy Monitor</h1><span id="upd"></span>
		<form method="post" action="login.php"><button class="out" name="action" value="logout" title="Signed in as <?= htmlspecialchars($me) ?>">Sign out</button></form></header>
	<section class="tiles" id="tiles"></section>

	<div class="controls">
		<div class="seg" id="view"><button data-v="day" class="on">Day</button><button data-v="month">Month</button><?= empty($cfg['bill_cycle']) ? '' : '<button data-v="bill">Bill</button>' ?><button data-v="year">Year</button></div>
		<div class="nav"><button id="prev" aria-label="Previous">‹</button><span id="period"></span><button id="next" aria-label="Next">›</button></div>
		<div class="seg" id="chan"></div>
		<span id="err"></span>
	</div>

	<div class="stack">
		<div class="card" id="powerCard"><h2>Power (1-minute average, W)</h2><div class="chart"><canvas id="power"></canvas></div></div>
		<div class="card" id="voltCard"><h2>Voltage (1-minute average, V)</h2><div class="chart"><canvas id="volt"></canvas></div></div>
		<div class="card"><h2 id="energyTitle">Energy (kWh)</h2><div class="chart"><canvas id="energy"></canvas></div></div>
		<div class="card"><h2>Totals for period</h2><div class="sums" id="totals"></div></div>
	</div>
</main>
<script src="chart.js"></script>
<script>
const CH = <?= json_encode($cfg['channels']) ?>;
const TZ = <?= json_encode($cfg['tz']) ?>;
const FREE = <?= json_encode(!empty($cfg['free_import'])) ?>;   // free grid import windows are configured
const BILL = <?= (int)($cfg['bill_cycle'][1] ?? 0) ?>;   // days in a billing period
const FEE = <?= json_encode(!empty($cfg['daily_fee'])) ?>, REBATE = <?= json_encode(!empty($cfg['daily_rebate'])) ?>, CREDIT = <?= json_encode(!empty($cfg['import_credit'])) ?>;   // fixed daily charges are configured
// what import outside / inside those windows is called: only the grid's is paid for
const REST = c => c.grid ? 'paid' : 'other times', INFREE = c => c.grid ? 'free' : 'free period';
const css = n => getComputedStyle(document.documentElement).getPropertyValue(n).trim();
const col = i => css('--c' + i);
const fmt = (v, d = 0) => v == null ? '–' : Number(v).toLocaleString(undefined, { minimumFractionDigits: d, maximumFractionDigits: d });
// a W or Wh figure: up to 2 decimals below 10 and 1 below 100, only as many as the reading has
const w1 = x => {
	const a = Math.abs(x), d = a < 9.995 ? 2 : a < 99.95 ? 1 : 0;
	return a < 0.005 ? '0' : Number(x).toLocaleString(undefined, { maximumFractionDigits: d });
};
const kw = w => w == null ? '– W' : Math.abs(w) >= 1000 ? fmt(Math.abs(w) / 1000, 2) + ' kW' : w1(Math.abs(w)) + ' W';   // as on the FoxESS dashboard
const kwh = e => e == null ? '–' : Math.abs(e) < 0.9995 ? w1(e * 1000) + ' Wh' : fmt(e, 2) + ' kWh';   // energy given in kWh
// Lines are joined across up to 15 missing minutes, dotted where readings are missing; longer gaps stay blank.
// (Chart.js ignores the spanGaps limit once segments are styled, so the long ones are drawn clear.)
const JOIN_MAX = 16.5 / 60;   // hours between readings
const hop = c => c.p1.parsed.x - c.p0.parsed.x, clear = c => hop(c) > JOIN_MAX ? 'transparent' : undefined;
const JOIN = { spanGaps: JOIN_MAX, segment: { borderDash: c => hop(c) > 1.5 / 60 ? [2, 3] : undefined, borderColor: clear, backgroundColor: clear } };
const money = d => Math.abs(d) < 0.995 ? Number(d * 100).toLocaleString(undefined, { maximumFractionDigits: 1 }) + 'c' : '$' + fmt(d, 2);   // given in dollars
// all API calls go through here; an expired login bounces to the sign-in page
async function api(q) {
	const r = await fetch('api.php?' + q);
	if (r.status === 401) { location.href = 'login.php'; throw new Error('login required'); }
	return r;
}
const ymd = d => d.toLocaleDateString('en-CA', { timeZone: TZ });  // YYYY-MM-DD in device tz

let view = 'day', sel = 0, cur = new Date(ymd(new Date()) + 'T12:00:00'), todayE = null;
let powerChart, voltChart, energyChart;

Chart.defaults.color = css('--muted');
Chart.defaults.borderColor = css('--line');
Chart.defaults.font.family = 'system-ui, sans-serif';

// ---------- live tiles ----------
const tiles = document.getElementById('tiles');
tiles.innerHTML = Object.entries(CH).map(([i, c]) => `
	<div class="card tile" id="t${i}">
		<div class="name"><i style="background:${col(i)}"></i>${c.name}</div>
		<div class="pw">– W</div><div class="dir">&nbsp;</div>
		<div class="meta">&nbsp;</div><div class="today">&nbsp;</div>
	</div>`).join('');

async function live() {
	const dot = document.getElementById('dot');
	try {
		const r = await api('a=live'); if (!r.ok) throw 0;
		const d = await r.json();
		for (const [i, v] of Object.entries(d.channels)) {
			const t = document.getElementById('t' + i), c = CH[i];
			const p = v.power ?? 0, isImp = p >= 0;
			t.querySelector('.pw').textContent = kw(p);
			t.querySelector('.pw').className = 'pw ' + (Math.abs(p) < 5 ? '' : isImp ? 'imp' : 'exp');
			const dir = t.querySelector('.dir');
			dir.textContent = Math.abs(p) < 5 ? 'Idle' : isImp ? c.imp : c.exp;
			dir.className = 'dir ' + (Math.abs(p) < 5 ? '' : isImp ? 'imp' : 'exp');
			t.querySelector('.meta').textContent = `${fmt(v.voltage, 1)} V · ${fmt(v.current, 2)} A · PF ${fmt(v.pf, 2)} · ${fmt(v.freq, 1)} Hz`;
			if (todayE) t.querySelector('.today').innerHTML =
				`Today: <span class="imp">${c.imp} ${fmt(todayE[i].imp_total, 2)}</span> ${FREE && todayE[i].imp_free_total >= 0.005 ? `(${fmt(todayE[i].imp_free_total, 2)} ${INFREE(c)}) ` : ''}· <span class="exp">${c.exp} ${fmt(todayE[i].exp_total, 2)}</span> kWh${todayE[i].cost ? ` · cost ${money(todayE[i].cost_total)}` : ''}${todayE[i].earn ? ` · earned ${money(todayE[i].earn_total)}` : ''}`;
		}
		dot.className = 'ok';
		document.getElementById('upd').textContent = new Date(d.ts * 1000).toLocaleTimeString();
	} catch { dot.className = 'err'; document.getElementById('upd').textContent = 'device offline'; }
}

// ---------- history ----------
const chan = document.getElementById('chan');
chan.innerHTML = Object.entries(CH).map(([i, c]) => `<button data-c="${i}" class="${i == sel ? 'on' : ''}">${c.name}</button>`).join('');
chan.onclick = e => { const b = e.target.closest('button'); if (!b) return; sel = +b.dataset.c; [...chan.children].forEach(x => x.classList.toggle('on', x === b)); load(); };
document.getElementById('view').onclick = e => {
	const b = e.target.closest('button'); if (!b) return; view = b.dataset.v;
	[...b.parentNode.children].forEach(x => x.classList.toggle('on', x === b)); load();
};
const step = n => {
	if (view === 'day') cur.setDate(cur.getDate() + n);
	else if (view === 'month') cur.setMonth(cur.getMonth() + n, 1);
	else if (view === 'bill') cur.setDate(cur.getDate() + n * BILL);
	else cur.setFullYear(cur.getFullYear() + n);
	load();
};
document.getElementById('prev').onclick = () => step(-1);
document.getElementById('next').onclick = () => step(1);

function periodParam() {
	const s = ymd(cur);
	if (view === 'day') return ['date', s, cur.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })];
	if (view === 'month') return ['month', s.slice(0, 7), cur.toLocaleDateString(undefined, { month: 'long', year: 'numeric' })];
	if (view === 'bill') return ['date', s, '…'];   // the reply says which days the bill covers
	return ['year', s.slice(0, 4), s.slice(0, 4)];
}

let loads = 0;   // replies can arrive out of order: only the newest request may draw
async function load() {
	const id = ++loads;
	const [k, v, label] = periodParam();
	document.getElementById('period').textContent = label;
	for (const c of ['powerCard', 'voltCard']) document.getElementById(c).style.display = view === 'day' ? '' : 'none';
	const err = document.getElementById('err'); err.textContent = '';
	let d;
	try {
		const r = await api(`a=${view}&${k}=${v}`); d = await r.json();
		if (!r.ok) throw new Error(d.error || r.status);
	} catch (e) { if (id === loads) err.textContent = 'Could not load data: ' + e.message; return; }
	if (id !== loads) return;

	if (view === 'bill') {
		const day = (v, o = {}) => new Date(v + 'T12:00').toLocaleDateString(undefined, { day: 'numeric', month: 'short', ...o });
		document.getElementById('period').textContent = day(d.start) + ' – ' + day(d.end, { year: 'numeric' });
	}
	if (view === 'day') { drawPower(d); drawVolts(d); }
	drawEnergy(d);
	drawTotals(d);
}

// every third hour by the clock, so the labels stay right on days when daylight saving starts or ends
function hourTicks(d) {
	const out = [];
	for (let x = 0; x * 3600 < d.to - d.from; x++) {
		const h = Number(new Date((d.from + x * 3600) * 1000).toLocaleTimeString('en-GB', { hour: '2-digit', hourCycle: 'h23', timeZone: TZ }).slice(0, 2));
		if (h % 3 === 0) out.push({ value: x, at: String(h).padStart(2, '0') + ':00' });
	}
	return [...out, { value: (d.to - d.from) / 3600, at: '24:00' }];
}

function drawPower(d) {
	const ds = Object.keys(CH).map(i => ({
		label: CH[i].name, borderColor: col(i), backgroundColor: col(i), borderWidth: 1.5, pointRadius: 0,
		data: (d.power[i] || []).map(r => ({ x: (r[0] - d.from) / 3600, y: r[1] })),
		...JOIN
	}));
	const opt = {
		responsive: true, maintainAspectRatio: false, animation: false, parsing: false, normalized: true,
		interaction: { mode: 'nearest', axis: 'x', intersect: false },
		scales: {
			x: { type: 'linear', min: 0, max: (d.to - d.from) / 3600, afterBuildTicks: ax => { ax.ticks = hourTicks(d); }, ticks: { callback: (v, i, t) => t[i].at } },
			y: { title: { display: true, text: 'W  (− = export)' } }
		},
		plugins: {
			legend: { labels: { boxWidth: 12 } },
			tooltip: { callbacks: {
				title: it => new Date((d.from + it[0].parsed.x * 3600) * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', timeZone: TZ }),
				label: it => `${it.dataset.label}: ${w1(it.parsed.y)} W` } }
		}
	};
	if (powerChart) { powerChart.data.datasets = ds; powerChart.options = opt; powerChart.update(); }
	else powerChart = new Chart(document.getElementById('power'), { type: 'line', data: { datasets: ds }, options: opt });
}

// Channels on the same phase read the same voltage, so a channel only gets its own line
// when it differs from those already drawn (three-phase wiring).
function drawVolts(d) {
	const groups = [];
	for (const i of Object.keys(CH)) {
		const rows = (d.power[i] || []).filter(r => r[4] != null);
		if (!rows.length) continue;
		const same = groups.find(g => rows.every(r => !g.at.has(r[0]) || Math.abs(g.at.get(r[0]) - r[4]) < 1));
		if (!same) groups.push({ i, rows, at: new Map(rows.map(r => [r[0], r[4]])) });
	}
	const ds = groups.map(g => ({
		label: groups.length > 1 ? CH[g.i].name : 'Voltage', borderColor: col(g.i), backgroundColor: col(g.i), borderWidth: 1.5, pointRadius: 0,
		data: g.rows.map(r => ({ x: (r[0] - d.from) / 3600, y: r[4] })), ...JOIN
	}));
	const opt = {
		responsive: true, maintainAspectRatio: false, animation: false, parsing: false, normalized: true,
		interaction: { mode: 'nearest', axis: 'x', intersect: false },
		scales: {
			x: { type: 'linear', min: 0, max: (d.to - d.from) / 3600, afterBuildTicks: ax => { ax.ticks = hourTicks(d); }, ticks: { callback: (v, i, t) => t[i].at } },
			y: { title: { display: true, text: 'V' }, grace: '5%' }
		},
		plugins: {
			legend: { display: groups.length > 1, labels: { boxWidth: 12 } },
			tooltip: { callbacks: {
				title: it => new Date((d.from + it[0].parsed.x * 3600) * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', timeZone: TZ }),
				label: it => `${it.dataset.label}: ${fmt(it.parsed.y, 1)} V` } }
		}
	};
	if (voltChart) { voltChart.data.datasets = ds; voltChart.options = opt; voltChart.update(); }
	else voltChart = new Chart(document.getElementById('volt'), { type: 'line', data: { datasets: ds }, options: opt });
}

function drawEnergy(d) {
	const e = d.energy[sel], c = CH[sel];
	document.getElementById('energyTitle').textContent =
		`${c.name} energy per ${view === 'day' ? 'hour' : view === 'year' ? 'month' : 'day'} (kWh)`;
	const data = {
		labels: d.labels,
		datasets: [
			...(FREE && (c.grid || e.imp_total >= 0.005) ? [
				{ label: `${c.imp} (${REST(c)})`, data: e.imp.map((x, n) => Math.max(0, x - e.imp_free[n])), backgroundColor: css('--imp'), borderRadius: 3, stack: 's' },
				{ label: `${c.imp} (${INFREE(c)})`, data: e.imp_free, backgroundColor: css('--free'), borderRadius: 3, stack: 's' }
			] : [{ label: c.imp, data: e.imp, backgroundColor: css('--imp'), borderRadius: 3, stack: 's' }]),
			{ label: c.exp, data: e.exp.map(x => -x), backgroundColor: css('--exp'), borderRadius: 3, stack: 's' }
		]
	};
	const opt = {
		responsive: true, maintainAspectRatio: false, animation: false,
		interaction: { mode: 'index', intersect: false },
		scales: { x: { stacked: true, grid: { display: false } }, y: { stacked: true, ticks: { callback: v => fmt(Math.abs(v), 1) } } },
		plugins: { legend: { labels: { boxWidth: 12 } }, tooltip: { callbacks: { label: it => `${it.dataset.label}: ${kwh(Math.abs(it.parsed.y))}`,
			footer: it => [[e.cost, 'Import cost'], [e.earn, 'Export earnings'], [c.grid && d.daily.fee, 'Connection fee'], [c.grid && d.daily.credit, 'Low-import credit'], [c.grid && d.daily.rebate, 'Rebate']]
				.map(([a, l]) => [l, it.length ? a?.[it[0].dataIndex] : 0]).filter(x => x[1] >= 0.0005).map(([l, v]) => `${l}: ${money(v)}`) } } }
	};
	if (energyChart) { energyChart.data = data; energyChart.options = opt; energyChart.update(); }
	else energyChart = new Chart(document.getElementById('energy'), { type: 'bar', data, options: opt });
}

// the sum of a period: [label, value]. Like a power bill, a cost is positive and being in credit is
// negative. With a rebate it is given both with and without, as a retailer's own figures may leave it out
function netCost(net, rebate, note = '') {
	const label = 'Net cost' + note, usd = v => (v <= -0.005 ? '-$' : '$') + fmt(Math.abs(v), 2);
	if (!REBATE) return [label, (net >= 0.0005 ? '-' : '') + money(Math.abs(net))];
	return [label + ' (with / without rebate)', usd(-net) + ' / ' + usd(rebate - net)];
}
// one figure, or two while today's low-import credit can still go either way
const netCosts = (net, daily) => (daily.credit_open > 0 ? [[net + daily.credit_open, ' if credit earned'], [net, ' if credit missed']] : [[net]])
	.map(([v, note]) => netCost(v, daily.rebate_total, note));

// same layout as the FoxESS dashboard: one figure per cell, a row for each channel, money last
function drawTotals(d) {
	const cell = (label, val, c, f = kwh) => `<div><span>${c ? `<i style="background:var(${c})"></i>` : ''}${label}</span><b>${f(val)}</b></div>`;
	const oneGrid = Object.values(CH).filter(c => c.grid).length === 1;
	let costs = '', out = d.daily.fee_total, back = d.daily.credit_total + d.daily.rebate_total, both = [FEE, CREDIT || REBATE];
	const sums = Object.entries(CH).map(([i, c]) => {
		const e = d.energy[i];
		// "Grid import" says enough on its own; other channels need their name, e.g. "Battery charged"
		const name = l => c.grid && oneGrid ? l : `${c.name} ${l.toLowerCase()}`;
		const inn = FREE && (c.grid || e.imp_total >= 0.005)
			? cell(`${name(c.imp)} (${REST(c)})`, e.imp_total - e.imp_free_total, '--imp') +
			  cell(`${name(c.imp)} (${INFREE(c)})`, e.imp_free_total, '--free') +
			  cell(`${name(c.imp)} (total)`, e.imp_total)
			: cell(name(c.imp), e.imp_total, '--imp');
		costs += (e.cost ? cell(name('Import cost'), e.cost_total, null, money) : '') +
			(e.earn ? cell(name('Export earnings'), e.earn_total, null, money) : '');
		out += e.cost_total ?? 0; back += e.earn_total ?? 0;
		if (e.cost) both[0] = true;
		if (e.earn) both[1] = true;
		return inn + cell(name(c.exp), e.exp_total, '--exp') +
			(e.earn ? cell(`${name(c.exp)} (paid)`, e.paid_total) : '') +
			(e.imp_total >= 0.005 && e.exp_total >= 0.005 ? cell(`${c.name} net`, e.imp_total - e.exp_total) : '');
	}).join('<div class="br"></div>');
	costs += (FEE ? cell('Connection fee', d.daily.fee_total, null, money) : '') +
		(CREDIT ? cell('Low-import credit', d.daily.credit_total, null, v => v == null ? '–' : '$' + fmt(v, 2)) : '') +
		(both[0] && both[1] ? netCosts(back - out, d.daily).map(([l, v]) => cell(l, v, null, x => x)).join('') : '');
	document.getElementById('totals').innerHTML = sums + (costs ? '<div class="br"></div>' + costs : '');
}

async function today() {
	try { const r = await api('a=day&date=' + ymd(new Date())); if (r.ok) todayE = (await r.json()).energy; } catch {}
}

today().then(live);
load();
setInterval(live, 2000);
setInterval(() => { today(); if (view === 'day' && ymd(cur) === ymd(new Date())) load(); }, 60000);
</script>
</body>
</html>
