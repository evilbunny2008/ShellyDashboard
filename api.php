<?php
// JSON API for the Shelly dashboard.
//   ?a=live                         live readings straight from the device (read-only RPC)
//   ?a=day&date=YYYY-MM-DD          minute power curve + hourly energy for one local day
//   ?a=month&month=YYYY-MM          daily energy for one month
//   ?a=year&year=YYYY               monthly energy for one year
// With 'free_import' set in config.php, each channel also has imp_free: the part of imp that
// fell inside the free windows. imp itself is always the whole import.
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

// Free-import windows ('free_import' in config.php, local "HH:MM" pairs) as epoch ranges
// [a, b) for every local day overlapping $from..$to. Built per day, so DST shifts are handled.
function freeWindows(array $cfg, DateTimeZone $tz, int $from, int $to): array
{
	$out = [];
	if (empty($cfg['free_import'])) return $out;
	$day = (new DateTimeImmutable("@$from"))->setTimezone($tz)->setTime(0, 0);
	for (; $day->getTimestamp() < $to; $day = $day->modify('+1 day')) {
		foreach ($cfg['free_import'] as [$s, $e]) {
			[$sh, $sm] = array_map('intval', explode(':', $s));
			[$eh, $em] = array_map('intval', explode(':', $e));
			$a = max($from, $day->setTime($sh, $sm)->getTimestamp());
			$b = min($to, $eh === 24 ? $day->modify('+1 day')->getTimestamp() : $day->setTime($eh, $em)->getTimestamp());
			if ($b > $a) $out[] = [$a, $b];
		}
	}
	return $out;
}

// Adds 'imp_free' (Wh): the part of each channel's import that fell inside the free windows.
// Uses the counters at the end of the minute before each boundary, so it is exact to the minute.
function addFree(PDO $pdo, array $energy, array $windows, string $bucketFmt): array
{
	if (!$windows) return $energy;
	// skip windows with no data at all (before logging began, or still to come)
	[$lo, $hi] = $pdo->query('SELECT MIN(ts), MAX(ts) FROM em_minute')->fetch(PDO::FETCH_NUM);
	$pieces = [];   // [start, end), cut at each hour for hourly buckets
	foreach ($windows as [$a, $b]) {
		if ($lo === null || $b <= $lo || $a > $hi) continue;
		if (str_contains($bucketFmt, 'H')) {
			for ($t = intdiv($a, 3600) * 3600 + 3600; $t < $b; $t += 3600) { $pieces[] = [$a, $t]; $a = $t; }
		}
		$pieces[] = [$a, $b];
	}
	$at = [];       // [ch][boundary] => counter; normally every minute has a row, so one query gets them all
	foreach (array_chunk(array_values(array_unique(array_merge([], ...$pieces))), 1000) as $ts) {
		$q = $pdo->prepare('SELECT ts, ch, e_imp FROM em_minute WHERE e_imp IS NOT NULL AND ts IN (' . implode(',', array_fill(0, count($ts), '?')) . ')');
		$q->execute(array_map(fn($t) => $t - 60, $ts));
		foreach ($q as $r) $at[(int)$r['ch']][$r['ts'] + 60] = (float)$r['e_imp'];
	}
	// a boundary in a gap uses the last counter before it, as energy() does
	$st = $pdo->prepare('SELECT e_imp FROM em_minute WHERE ch = ? AND ts < ? AND ts >= ? AND e_imp IS NOT NULL ORDER BY ts DESC LIMIT 1');
	$c = function (int $ch, int $t) use ($st, &$at) {
		if (!array_key_exists($t, $at[$ch] ?? [])) {
			$st->execute([$ch, $t, $t - 172800]);
			$v = $st->fetchColumn();
			$at[$ch][$t] = $v === false ? null : (float)$v;
		}
		return $at[$ch][$t];
	};
	foreach (array_keys($energy) as $ch) {
		foreach ($pieces as [$a, $b]) {
			$l = date($bucketFmt, $a);
			$ca = $c($ch, $a); $cb = $c($ch, $b);
			if ($ca === null || $cb === null || !isset($energy[$ch][$l])) continue;
			$energy[$ch][$l]['imp_free'] = min($energy[$ch][$l]['imp'], ($energy[$ch][$l]['imp_free'] ?? 0) + max(0, $cb - $ca));
		}
	}
	return $energy;
}

function buckets(array $energy, array $labels, array $channels, bool $free): array
{
	$out = [];
	foreach ($channels as $ch => $_) {
		$imp = $exp = $fr = [];
		foreach ($labels as $l) {
			$imp[] = round(($energy[$ch][$l]['imp'] ?? 0) / 1000, 5);
			$exp[] = round(($energy[$ch][$l]['exp'] ?? 0) / 1000, 5);
			$fr[]  = round(($energy[$ch][$l]['imp_free'] ?? 0) / 1000, 5);
		}
		$out[$ch] = ['imp' => $imp, 'exp' => $exp, 'imp_total' => round(array_sum($imp), 5), 'exp_total' => round(array_sum($exp), 5)];
		if ($free) $out[$ch] += ['imp_free' => $fr, 'imp_free_total' => round(array_sum($fr), 5)];
	}
	return $out;
}

$a = $_GET['a'] ?? '';

try {
	switch ($a) {
	case 'live':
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
		$e = buckets(addFree($pdo, energy($pdo, $from, $to, 'Y-m-d H'), freeWindows($cfg, $tz, $from, $to), 'Y-m-d H'), $labels, $cfg['channels'], !empty($cfg['free_import']));
		out(['date' => $d->format('Y-m-d'), 'from' => $from, 'to' => $to,
			'labels' => array_map(fn($l) => substr($l, 11) . ':00', $labels), 'energy' => $e, 'power' => $power]);

	case 'month':
		$d = DateTimeImmutable::createFromFormat('!Y-m', $_GET['month'] ?? '', $tz) ?: new DateTimeImmutable('first day of this month midnight', $tz);
		$from = $d->getTimestamp();
		$to   = $d->modify('+1 month')->getTimestamp();
		$labels = [];
		for ($x = $d; $x->getTimestamp() < $to; $x = $x->modify('+1 day')) $labels[] = $x->format('Y-m-d');
		$pdo = db($cfg);
		$e = buckets(addFree($pdo, energy($pdo, $from, $to, 'Y-m-d'), freeWindows($cfg, $tz, $from, $to), 'Y-m-d'), $labels, $cfg['channels'], !empty($cfg['free_import']));
		out(['month' => $d->format('Y-m'), 'labels' => array_map(fn($l) => (int)substr($l, 8), $labels), 'energy' => $e]);

	case 'year':
		$y = preg_match('/^\d{4}$/', $_GET['year'] ?? '') ? (int)$_GET['year'] : (int)date('Y');
		$d = (new DateTimeImmutable('now', $tz))->setDate($y, 1, 1)->setTime(0, 0);
		$from = $d->getTimestamp();
		$to   = $d->modify('+1 year')->getTimestamp();
		$labels = [];
		for ($m = 1; $m <= 12; $m++) $labels[] = sprintf('%04d-%02d', $y, $m);
		$pdo = db($cfg);
		$e = buckets(addFree($pdo, energy($pdo, $from, $to, 'Y-m'), freeWindows($cfg, $tz, $from, $to), 'Y-m'), $labels, $cfg['channels'], !empty($cfg['free_import']));
		out(['year' => $y, 'labels' => ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'], 'energy' => $e]);

	case 'config':
		out(['channels' => $cfg['channels'], 'tz' => $cfg['tz']]);

	default:
		out(['error' => 'unknown action'], 400);
	}
} catch (PDOException $e) {
	error_log('shelly api: ' . $e->getMessage());
	out(['error' => 'database error'], 500);
}
