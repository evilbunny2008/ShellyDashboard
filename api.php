<?php
// JSON API for the Shelly dashboard.
//   ?a=live                         latest reading (em_live, or straight from the device if that is old)
//   ?a=day&date=YYYY-MM-DD          minute power curve + hourly energy for one local day
//   ?a=month&month=YYYY-MM          daily energy for one month
//   ?a=year&year=YYYY               monthly energy for one year
// With 'free_import' set in config.php, each channel also has imp_free: the part of imp that
// fell inside the free windows. imp itself is always the whole import.
// With 'import_rates' / 'export_rates' set, each grid channel also has cost / earn: what its
// import cost and its export earned, in dollars, and paid_total: the export that earned anything, in kWh.
// daily holds the fixed charges for the period in dollars: the connection fee,
// rebate and low-import credit.
require __DIR__ . '/auth.php';
require_login(true);

header('Content-Type: application/json');
header('Cache-Control: no-store');

$cfg = require __DIR__ . '/config.php';
$tz  = new DateTimeZone($cfg['tz']);
date_default_timezone_set($cfg['tz']);

function out($data, int $code = 200): never
{
	http_response_code($code);
	echo json_encode($data, JSON_PRESERVE_ZERO_FRACTION);
	exit;
}

function db(array $cfg): PDO
{
	$d = $cfg['db'];
	return new PDO("mysql:host={$d['host']};dbname={$d['name']};charset=utf8mb4", $d['user'], $d['pass'], [
		PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
		PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
		PDO::ATTR_EMULATE_PREPARES   => false,
	]);
}

// Energy (Wh) per channel per bucket between $from and $to (epoch, local-aligned).
// Uses the lifetime counters: energy in hour H = last counter in H − last counter before H.
function energy(PDO $pdo, int $from, int $to, string $bucketFmt): array
{
	$st = $pdo->prepare(
		'SELECT ch, FLOOR(ts/3600)*3600 AS h, MAX(e_imp) AS imp, MAX(e_exp) AS exp
		   FROM em_minute
		  WHERE ts >= ? AND ts < ? AND e_imp IS NOT NULL
		  GROUP BY ch, h ORDER BY ch, h');
	// look back up to 2 days so the first bucket has a baseline even after a gap
	$st->execute([$from - 172800, $to]);

	$res = [];
	$prev = [];
	foreach ($st as $r) {
		$ch = (int)$r['ch'];
		$h  = (int)$r['h'];
		if (isset($prev[$ch]) && $h >= $from) {
			$b = date($bucketFmt, $h);
			$res[$ch][$b]['imp'] = ($res[$ch][$b]['imp'] ?? 0) + max(0, $r['imp'] - $prev[$ch]['imp']);
			$res[$ch][$b]['exp'] = ($res[$ch][$b]['exp'] ?? 0) + max(0, $r['exp'] - $prev[$ch]['exp']);
		}
		$prev[$ch] = ['imp' => (float)$r['imp'], 'exp' => (float)$r['exp']];
	}
	return $res;
}

// Daily windows from config.php ('free_import', 'import_rates' or 'export_rates': local "HH:MM" start
// and end, and for the rates a c/kWh figure and optional daily kWh limit) as epoch ranges
// [a, b, rate, limit] for every local day overlapping
// $from..$to. Built per day, so DST shifts are handled.
function windows(array $list, DateTimeZone $tz, int $from, int $to): array
{
	$out = [];
	if (!$list) return $out;
	$day = (new DateTimeImmutable("@$from"))->setTimezone($tz)->setTime(0, 0);
	for (; $day->getTimestamp() < $to; $day = $day->modify('+1 day')) {
		foreach ($list as $w) {
			[$s, $e] = $w;
			[$sh, $sm] = array_map('intval', explode(':', $s));
			[$eh, $em] = array_map('intval', explode(':', $e));
			$a = max($from, $day->setTime($sh, $sm)->getTimestamp());
			$b = min($to, $eh === 24 ? $day->modify('+1 day')->getTimestamp() : $day->setTime($eh, $em)->getTimestamp());
			if ($b > $a) $out[] = [$a, $b, (float)($w[2] ?? 0), (float)($w[3] ?? INF)];
		}
	}
	return $out;
}

// Energy (Wh) counted by $col (e_imp or e_exp) inside each window, as [channel, bucket, Wh, rate, seconds logged].
// A window's daily limit is shared by the channels.
// Uses the counters at the end of the minute before each boundary, so it is exact to the minute.
function inWindows(PDO $pdo, string $col, array $chs, array $windows, string $bucketFmt): array
{
	// skip windows with no data at all (before logging began, or still to come)
	[$lo, $hi] = $pdo->query('SELECT MIN(ts), MAX(ts) FROM em_minute')->fetch(PDO::FETCH_NUM);
	$pieces = [];   // [start, end), rate, limit and window, cut at each hour for hourly buckets
	foreach ($windows as $i => [$a, $b, $rate, $max]) {
		if ($lo === null || $b <= $lo || $a > $hi) continue;
		if (str_contains($bucketFmt, 'H')) {
			for ($t = intdiv($a, 3600) * 3600 + 3600; $t < $b; $t += 3600) { $pieces[] = [$a, $t, $rate, $max, $i]; $a = $t; }
		}
		$pieces[] = [$a, $b, $rate, $max, $i];
	}
	$at = [];       // [ch][boundary] => counter; normally every minute has a row, so one query gets them all
	foreach (array_chunk(array_values(array_unique(array_merge(array_column($pieces, 0), array_column($pieces, 1)))), 1000) as $ts) {
		$q = $pdo->prepare("SELECT ts, ch, $col AS c FROM em_minute WHERE $col IS NOT NULL AND ts IN (" . implode(',', array_fill(0, count($ts), '?')) . ')');
		$q->execute(array_map(fn($t) => $t - 60, $ts));
		foreach ($q as $r) $at[(int)$r['ch']][$r['ts'] + 60] = (float)$r['c'];
	}
	// a boundary in a gap uses the last counter before it, as energy() does
	$st = $pdo->prepare("SELECT $col FROM em_minute WHERE ch = ? AND ts < ? AND ts >= ? AND $col IS NOT NULL ORDER BY ts DESC LIMIT 1");
	$c = function (int $ch, int $t) use ($st, &$at) {
		if (!array_key_exists($t, $at[$ch] ?? [])) {
			$st->execute([$ch, $t, $t - 172800]);
			$v = $st->fetchColumn();
			$at[$ch][$t] = $v === false ? null : (float)$v;
		}
		return $at[$ch][$t];
	};
	$out = $used = [];
	foreach ($pieces as [$a, $b, $rate, $max, $i]) {
		foreach ($chs as $ch) {
			$ca = $c($ch, $a); $cb = $c($ch, $b);
			if ($ca === null || $cb === null) continue;
			$v = min(max(0, $cb - $ca), $max * 1000 - ($used[$i] ?? 0));
			$used[$i] = ($used[$i] ?? 0) + $v;
			$out[] = [$ch, date($bucketFmt, $a), $v, $rate, max(0, min($b, $hi + 60) - max($a, $lo))];
		}
	}
	return $out;
}

// The time covered by windows with a rate, cut wherever one starts or ends: [a, b, the windows that cover it].
function paidPieces(array $windows): array
{
	$days = $out = [];
	foreach ($windows as $i => $w) if ($w[2] > 0) $days[date('Y-m-d', $w[0])][$i] = $w;   // a window never runs past midnight
	foreach ($days as $ws) {
		$cuts = array_unique(array_merge(array_column($ws, 0), array_column($ws, 1)));
		sort($cuts);
		for ($n = 0; $n + 1 < count($cuts); $n++) {
			$in = array_keys(array_filter($ws, fn($w) => $w[0] <= $cuts[$n] && $w[1] >= $cuts[$n + 1]));
			if ($in) $out[] = [$cuts[$n], $cuts[$n + 1], $in];
		}
	}
	return $out;
}

// Export (Wh) of each channel that earned something. Energy inside several windows counts once, and
// energy over the daily limit of every window it is in doesn't count.
function paidExport(PDO $pdo, array $chs, array $windows): array
{
	$pieces = paidPieces($windows);
	$paid = $used = [];
	// the piece's number goes in place of the rate, to tell which one each result is for
	$list = array_map(fn($p, $n) => [$p[0], $p[1], $n, INF], $pieces, array_keys($pieces));
	foreach (inWindows($pdo, 'e_exp', $chs, $list, 'Y-m-d') as [$ch, , $wh, $n]) {
		$most = 0;
		foreach ($pieces[$n][2] as $i) {
			$v = min($wh, $windows[$i][3] * 1000 - ($used[$i] ?? 0));
			$used[$i] = ($used[$i] ?? 0) + $v; $most = max($most, $v);
		}
		$paid[$ch] = ($paid[$ch] ?? 0) + $most;
	}
	return $paid;
}

// Energy for a period. With 'free_import' set, adds 'imp_free' (Wh): the part of each channel's
// import inside those windows. With 'import_rates' / 'export_rates' set, adds 'cost' / 'earn'
// ($) to the grid channels: energy inside each window times its rate. Overlapping windows add up.
// 'import_extra' (W) is import the retailer's meter counts and this one misses; it only goes into 'cost'.
function periodEnergy(PDO $pdo, array $cfg, DateTimeZone $tz, int $from, int $to, string $bucketFmt): array
{
	$energy = energy($pdo, $from, $to, $bucketFmt);
	if (!empty($cfg['free_import'])) {
		foreach (inWindows($pdo, 'e_imp', array_keys($energy), windows($cfg['free_import'], $tz, $from, $to), $bucketFmt) as [$ch, $l, $wh]) {
			if (isset($energy[$ch][$l])) $energy[$ch][$l]['imp_free'] = min($energy[$ch][$l]['imp'], ($energy[$ch][$l]['imp_free'] ?? 0) + $wh);
		}
	}
	$grid = array_filter(array_keys($energy), fn($ch) => !empty($cfg['channels'][$ch]['grid']));
	foreach (['import_rates' => ['cost', 'e_imp'], 'export_rates' => ['earn', 'e_exp']] as $c => [$key, $col]) {
		if (empty($cfg[$c])) continue;
		foreach (inWindows($pdo, $col, $grid, windows($cfg[$c], $tz, $from, $to), $bucketFmt) as [$ch, $l, $wh, $rate, $secs]) {
			if ($key === 'cost') $wh += ($cfg['import_extra'] ?? 0) / count($grid) * $secs / 3600;
			if (isset($energy[$ch][$l])) $energy[$ch][$l][$key] = ($energy[$ch][$l][$key] ?? 0) + $wh / 1000 * $rate / 100;
		}
	}
	if (!empty($cfg['export_rates'])) {
		foreach (paidExport($pdo, $grid, windows($cfg['export_rates'], $tz, $from, $to)) as $ch => $wh) $energy[$ch]['paid'] = $wh;
	}
	return $energy;
}

// Fixed daily charges in $: 'daily_fee' and 'daily_rebate' for each day with data, and
// 'import_credit' for each day
// whose import inside the credit window stayed below the limit. A day is decided once its window
// is over, or as soon as the import reaches the limit; until then 'credit_open' holds what it may still pay.
function daily(PDO $pdo, array $cfg, DateTimeZone $tz, int $from, int $to, string $bucketFmt, array $labels): array
{
	$fee = $rebate = $credit = [];
	$open = 0;
	[$lo, $hi] = $pdo->query('SELECT MIN(ts), MAX(ts) FROM em_minute')->fetch(PDO::FETCH_NUM);
	if ($lo !== null) {
		foreach (windows([['00:00', '24:00']], $tz, $from, $to) as [$a, $b]) {
			if ($b <= $lo || $a > $hi) continue;
			$l = date($bucketFmt, $a);
			$fee[$l]    = ($fee[$l] ?? 0) + ($cfg['daily_fee'] ?? 0);
			$rebate[$l] = ($rebate[$l] ?? 0) + ($cfg['daily_rebate'] ?? 0);
		}
		if (!empty($cfg['import_credit'])) {
			$grid = array_keys(array_filter($cfg['channels'], fn($c) => !empty($c['grid'])));
			[, , $max, $pay] = $cfg['import_credit'];
			$sofar = $over = [];
			foreach (windows([$cfg['import_credit']], $tz, $from, $to) as [$a, $b]) {
				if ($a > $hi) {
					if (strtotime(date('Y-m-d', $a)) <= $hi) $open += $pay;   // later today, not days to come
					continue;
				}
				$sofar[] = [$a, min($b, $hi + 60), 0, INF];
				$over[date('Y-m-d', $a)] = $b <= $hi + 60;
			}
			$used = [];   // Wh per day, all grid channels together
			foreach (inWindows($pdo, 'e_imp', $grid, $sofar, 'Y-m-d') as [, $day, $wh]) $used[$day] = ($used[$day] ?? 0) + $wh;
			foreach ($used as $day => $wh) {
				if (!$over[$day] && $wh / 1000 < $max) { $open += $pay; continue; }
				$l = date($bucketFmt, strtotime("$day 12:00"));
				$credit[$l] = ($credit[$l] ?? 0) + ($wh / 1000 < $max ? $pay : 0);
			}
		}
	}
	$out = ['fee_total' => round(array_sum($fee), 5), 'rebate_total' => round(array_sum($rebate), 5), 'credit_total' => $credit ? round(array_sum($credit), 5) : null,   // null: nothing decided yet
		'credit_open' => $open];
	// by the hour these mean nothing, so the day view only gets the totals
	if (!str_contains($bucketFmt, 'H')) {
		$out['fee']    = array_map(fn($l) => round($fee[$l] ?? 0, 5), $labels);
		$out['rebate'] = array_map(fn($l) => round($rebate[$l] ?? 0, 5), $labels);
		$out['credit'] = array_map(fn($l) => round($credit[$l] ?? 0, 5), $labels);
	}
	return $out;
}

function buckets(array $energy, array $labels, array $cfg): array
{
	$out = [];
	foreach ($cfg['channels'] as $ch => $c) {
		$imp = $exp = $fr = $cost = $earn = [];
		foreach ($labels as $l) {
			$imp[] = round(($energy[$ch][$l]['imp'] ?? 0) / 1000, 5);
			$exp[] = round(($energy[$ch][$l]['exp'] ?? 0) / 1000, 5);
			$fr[]  = round(($energy[$ch][$l]['imp_free'] ?? 0) / 1000, 5);
			$cost[] = round($energy[$ch][$l]['cost'] ?? 0, 5);
			$earn[] = round($energy[$ch][$l]['earn'] ?? 0, 5);
		}
		$out[$ch] = ['imp' => $imp, 'exp' => $exp, 'imp_total' => round(array_sum($imp), 5), 'exp_total' => round(array_sum($exp), 5)];
		if (!empty($cfg['free_import'])) $out[$ch] += ['imp_free' => $fr, 'imp_free_total' => round(array_sum($fr), 5)];
		if (!empty($cfg['import_rates']) && !empty($c['grid'])) $out[$ch] += ['cost' => $cost, 'cost_total' => round(array_sum($cost), 5)];
		if (!empty($cfg['export_rates']) && !empty($c['grid'])) $out[$ch] += ['earn' => $earn, 'earn_total' => round(array_sum($earn), 5), 'paid_total' => round(($energy[$ch]['paid'] ?? 0) / 1000, 5)];
	}
	return $out;
}

$a = $_GET['a'] ?? '';

try {
	switch ($a) {
	case 'live':
		// the logger's latest reading; ask the meter itself only if that is missing or old
		try {
			$r = db($cfg)->query('SELECT ts, data FROM em_live WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
			$d = $r && time() - $r['ts'] <= 10 ? json_decode($r['data'], true) : null;
		} catch (PDOException $e) { $d = null; }
		if ($d) {
			$ch = [];
			foreach ($cfg['channels'] as $i => $c) $ch[$i] = $d[$i] ?? [];
			out(['ts' => (int)$r['ts'], 'channels' => $ch]);
		}
		$ctx = stream_context_create(['http' => ['timeout' => 3]]);
		$raw = @file_get_contents(rtrim($cfg['device'], '/') . '/rpc/Shelly.GetStatus', false, $ctx);
		if ($raw === false) out(['error' => 'device unreachable'], 502);
		$s = json_decode($raw, true);
		$ch = [];
		foreach ($cfg['channels'] as $i => $c) {
			$em = $s["em1:$i"] ?? [];
			$ed = $s["em1data:$i"] ?? [];
			$ch[$i] = [
				'power' => $em['act_power'] ?? null, 'apparent' => $em['aprt_power'] ?? null,
				'voltage' => $em['voltage'] ?? null, 'current' => $em['current'] ?? null,
				'pf' => $em['pf'] ?? null, 'freq' => $em['freq'] ?? null,
				'imp_wh' => $ed['total_act_energy'] ?? null, 'exp_wh' => $ed['total_act_ret_energy'] ?? null,
			];
		}
		out(['ts' => $s['sys']['unixtime'] ?? time(), 'channels' => $ch]);

	case 'day':
		$d = DateTimeImmutable::createFromFormat('!Y-m-d', $_GET['date'] ?? '', $tz) ?: new DateTimeImmutable('today', $tz);
		$from = $d->getTimestamp();
		$to   = $d->modify('+1 day')->getTimestamp();   // DST-safe (23/25 h days)
		$pdo  = db($cfg);

		$st = $pdo->prepare('SELECT ts, ch, p_avg, p_min, p_max, v_avg FROM em_minute WHERE ts >= ? AND ts < ? ORDER BY ts');
		$st->execute([$from, $to]);
		$power = [];
		foreach ($st as $r) {
			$power[(int)$r['ch']][] = [(int)$r['ts'], round($r['p_avg'], 2), round($r['p_min'], 1), round($r['p_max'], 1),
				$r['v_avg'] === null ? null : round($r['v_avg'], 1)];
		}
		$labels = [];
		for ($t = $from; $t < $to; $t += 3600) $labels[] = date('Y-m-d H', $t);
		$labels = array_values(array_unique($labels));   // DST fall-back repeats an hour
		$e = buckets(periodEnergy($pdo, $cfg, $tz, $from, $to, 'Y-m-d H'), $labels, $cfg);
		$daily = daily($pdo, $cfg, $tz, $from, $to, 'Y-m-d H', $labels);
		out(['date' => $d->format('Y-m-d'), 'from' => $from, 'to' => $to,
			'labels' => array_map(fn($l) => substr($l, 11) . ':00', $labels), 'energy' => $e, 'daily' => $daily, 'power' => $power]);

	case 'month':
		$d = DateTimeImmutable::createFromFormat('!Y-m', $_GET['month'] ?? '', $tz) ?: new DateTimeImmutable('first day of this month midnight', $tz);
		$from = $d->getTimestamp();
		$to   = $d->modify('+1 month')->getTimestamp();
		$labels = [];
		for ($x = $d; $x->getTimestamp() < $to; $x = $x->modify('+1 day')) $labels[] = $x->format('Y-m-d');
		$pdo = db($cfg);
		$e = buckets(periodEnergy($pdo, $cfg, $tz, $from, $to, 'Y-m-d'), $labels, $cfg);
		$daily = daily($pdo, $cfg, $tz, $from, $to, 'Y-m-d', $labels);
		out(['month' => $d->format('Y-m'), 'labels' => array_map(fn($l) => (int)substr($l, 8), $labels), 'energy' => $e, 'daily' => $daily]);

	case 'bill':   // the retailer's billing period that has the given date in it
		[$end, $days] = ($cfg['bill_cycle'] ?? []) + ['', 0];
		$end = DateTimeImmutable::createFromFormat('!Y-m-d', $end, $tz);
		if (!$end || $days < 1) out(['error' => 'bill_cycle is not set in config.php'], 400);
		$d = DateTimeImmutable::createFromFormat('!Y-m-d', $_GET['date'] ?? '', $tz) ?: new DateTimeImmutable('today', $tz);
		$first = $end->modify('+1 day');
		$d = $first->modify(sprintf('%+d days', floor((int)$first->diff($d)->format('%r%a') / $days) * $days));
		$from = $d->getTimestamp();
		$to   = $d->modify("+$days days")->getTimestamp();
		$labels = [];
		for ($x = $d; $x->getTimestamp() < $to; $x = $x->modify('+1 day')) $labels[] = $x->format('Y-m-d');
		$pdo = db($cfg);
		out(['start' => $labels[0], 'end' => end($labels),
			'labels' => array_map(fn($l) => date($l === $labels[0] || str_ends_with($l, '-01') ? 'j M' : 'j', strtotime($l)), $labels),
			'energy' => buckets(periodEnergy($pdo, $cfg, $tz, $from, $to, 'Y-m-d'), $labels, $cfg),
			'daily' => daily($pdo, $cfg, $tz, $from, $to, 'Y-m-d', $labels)]);

	case 'year':
		$y = preg_match('/^\d{4}$/', $_GET['year'] ?? '') ? (int)$_GET['year'] : (int)date('Y');
		$d = (new DateTimeImmutable('now', $tz))->setDate($y, 1, 1)->setTime(0, 0);
		$from = $d->getTimestamp();
		$to   = $d->modify('+1 year')->getTimestamp();
		$labels = [];
		for ($m = 1; $m <= 12; $m++) $labels[] = sprintf('%04d-%02d', $y, $m);
		$pdo = db($cfg);
		$e = buckets(periodEnergy($pdo, $cfg, $tz, $from, $to, 'Y-m'), $labels, $cfg);
		$daily = daily($pdo, $cfg, $tz, $from, $to, 'Y-m', $labels);
		out(['year' => $y, 'labels' => ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'], 'energy' => $e, 'daily' => $daily]);

	case 'config':
		out(['channels' => $cfg['channels'], 'tz' => $cfg['tz']]);

	default:
		out(['error' => 'unknown action'], 400);
	}
} catch (PDOException $e) {
	error_log('shelly api: ' . $e->getMessage());
	out(['error' => 'database error'], 500);
}
