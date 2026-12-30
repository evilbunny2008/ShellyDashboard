<?php
// Checks the log against the meter's own 1-minute records (it keeps recording while WiFi, Node-RED or
// this server is down). Adds missing minutes and corrects those logged from few or no readings.
// Rows taken from the meter have no frequency (f_avg NULL); n stays the number of readings logged.
//   php setup/fill-gaps.php            the last 24 hours (for cron)
//   php setup/fill-gaps.php --all      everything the meter still holds
//   php setup/fill-gaps.php --dry-run  show what would be added (also with --all)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const FEW = 50;   // of 60: with fewer readings than this, trust the meter's own record instead

$cfg = require dirname(__DIR__) . '/config.php';
date_default_timezone_set($cfg['tz']);
$all = in_array('--all', $argv, true);
$dry = in_array('--dry-run', $argv, true);

$lock = fopen(sys_get_temp_dir() . '/shelly-fill-gaps-' . posix_geteuid() . '.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit;   // the previous run is still going

$d   = $cfg['db'];
$pdo = new PDO("mysql:host={$d['host']};dbname={$d['name']};charset=utf8mb4", $d['user'], $d['pass'], [
	PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM, PDO::ATTR_EMULATE_PREPARES => false,
]);

// The meter's records for $ch from $from up to but not including $to: [minute => [field => value]]
function records(array $cfg, int $ch, int $from, int $to): array
{
	$ctx = stream_context_create(['http' => ['timeout' => 10]]);
	$out = [];
	for ($t = $from; $t < $to;) {
		$raw = false;
		for ($try = 0; $try < 3 && $raw === false; $try++) {
			if ($try) sleep(2);
			$raw = @file_get_contents(rtrim($cfg['device'], '/') . "/rpc/EM1Data.GetData?id=$ch&ts=$t&end_ts=" . ($to - 60), false, $ctx);
		}
		if ($raw === false) throw new RuntimeException('meter did not answer');
		$r = json_decode($raw, true);
		foreach ($r['data'] ?? [] as $b) {
			if ($b['period'] != 60) continue;
			foreach ($b['values'] as $i => $v) {
				$m = $b['ts'] + $i * 60;
				if ($m >= $from && $m < $to && $m % 60 === 0) $out[$m] = array_combine($r['keys'], $v);
			}
		}
		$next = $r['next_record_ts'] ?? 0;
		if ($next <= $t) break;
		$t = $next;
		usleep(300000);   // go easy on the meter
	}
	return $out;
}

$since = $all ? 0 : time() - 86400;
$end   = time() - 180;   // leave the newest minutes to the logger
$cols  = ['p_avg', 'p_min', 'p_max', 's_avg', 'v_avg', 'i_avg', 'pf_avg'];
$put   = $pdo->prepare('INSERT INTO em_minute (ts, ch, n, ' . implode(', ', $cols) . ', f_avg, e_imp, e_exp) VALUES (?, ?, 0, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?)
	ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(fn($c) => "$c = IF(n < " . FEW . ", VALUES($c), $c)", $cols)) . ',
	f_avg = IF(n < ' . FEW . ', NULL, f_avg), e_imp = IF(n = 0, VALUES(e_imp), e_imp), e_exp = IF(n = 0, VALUES(e_exp), e_exp)');
$added = $fixed = $moved = $lost = 0;
try {
	foreach (array_keys($cfg['channels']) as $ch) {
		$q = $pdo->prepare('SELECT ts, n, f_avg, p_avg, e_imp, e_exp FROM em_minute WHERE ch = ? AND ts >= ? AND ts <= ? ORDER BY ts');
		$q->execute([$ch, $since, $end]);
		$rows = $runs = []; $prev = null;
		foreach ($q as $r) {
			$t = (int)$r[0];
			$rows[$t] = $r;
			$todo = $prev === null ? [] : range($prev, $t, 60);   // minutes missing before this row...
			$todo = array_slice($todo, 1, -1);
			if ($r[1] < FEW && $r[2] !== null) $todo[] = $t;       // ...and the row itself if it had few or no readings
			foreach ($todo as $m) {
				$l = count($runs) - 1;
				if ($l >= 0 && $m - end($runs[$l]) <= 600) $runs[$l][] = $m; else $runs[] = [$m];
			}
			$prev = $t;
		}
		foreach ($runs as $run) {
			$rec = records($cfg, $ch, $run[0], end($run) + 60);
			// lifetime counters: carried forward over missing minutes, never past the next real reading
			$imp = $exp = null;
			for ($t = $run[0] - 60; $t >= $run[0] - 86400 && $imp === null; $t -= 60) if (($rows[$t][1] ?? 0) > 0) [$imp, $exp] = [$rows[$t][4], $rows[$t][5]];
			$cap = $pdo->prepare('SELECT MIN(e_imp), MIN(e_exp) FROM em_minute WHERE ch = ? AND ts > ? AND n > 0');
			$cap->execute([$ch, end($run)]);
			[$ci, $ce] = $cap->fetch();
			$todo = array_flip($run);
			$back = [[], []];   // the lowest real counter at or after each minute of the run
			for ($t = end($run); $t >= $run[0]; $t -= 60) {
				if (($rows[$t][1] ?? 0) > 0) { $ci = $rows[$t][4] ?? $ci; $ce = $rows[$t][5] ?? $ce; }
				$back[0][$t] = $ci; $back[1][$t] = $ce;
			}
			$a = $f = 0;
			if (!$dry) $pdo->beginTransaction();
			for ($m = $run[0]; $m <= end($run); $m += 60) {
				$old = $rows[$m] ?? null;
				$real = $old && $old[1] > 0;
				$v = $rec[$m] ?? null;
				if ($real) { $imp = $old[4] ?? $imp; $exp = $old[5] ?? $exp; }
				elseif ($v) {
					if ($imp !== null) $imp = min($back[0][$m] ?? INF, $imp + $v['total_act_energy']);
					if ($exp !== null) $exp = min($back[1][$m] ?? INF, $exp + $v['total_act_ret_energy']);
				}
				if (!isset($todo[$m])) continue;
				if (!$v) { $lost++; continue; }
				$p = ($v['total_act_energy'] - $v['total_act_ret_energy']) * 60;
				$s = $v['avg_voltage'] * $v['avg_current'];
				if (!$dry) $put->execute([$m, $ch, $p, $v['min_act_power'], $v['max_act_power'], $s, $v['avg_voltage'], $v['avg_current'],
					$s > 0 ? min(1, abs($p) / $s) : null, $imp, $exp]);
				if ($old) { $f++; if (abs($p - $old[3]) > 20) $moved++; } else $a++;
			}
			if (!$dry) $pdo->commit();
			$added += $a; $fixed += $f;
			if (!$all) printf("%s ch %d: %s %d missing, %d with few readings\n", date('Y-m-d H:i', $run[0]), $ch, $dry ? 'would fill' : 'filled', $a, $f);
		}
	}
} catch (RuntimeException $e) {
	if ($pdo->inTransaction()) $pdo->rollBack();
	fwrite(STDERR, date('c') . ' fill-gaps: ' . $e->getMessage() . "\n");
	exit(1);
}
if ($all || $dry) echo "total: $added missing, $fixed with few readings ($moved of them more than 20 W out), $lost not held by the meter\n";
