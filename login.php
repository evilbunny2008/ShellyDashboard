<?php
require __DIR__ . '/auth.php';

// --- logout ---
if (($_POST['action'] ?? '') === 'logout') {
	auth_logout();
	header('Location: login.php');
	exit;
}

// --- simple per-IP throttle: 5 failures per 15 minutes ---
const THROTTLE_MAX = 5, THROTTLE_WINDOW = 900;
$tf = sys_get_temp_dir() . '/shelly-login-' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '');
$fails = array_filter(is_file($tf) ? (json_decode(file_get_contents($tf), true) ?: []) : [], fn($t) => $t > time() - THROTTLE_WINDOW);

$error = '';
$user = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$user = trim($_POST['user'] ?? '');
	if (count($fails) >= THROTTLE_MAX) {
		$error = 'Too many failed attempts. Try again in a few minutes.';
	} elseif (auth_login($user, $_POST['pass'] ?? '', !empty($_POST['remember']))) {
		@unlink($tf);
		header('Location: ./');
		exit;
	} else {
		$fails[] = time();
		file_put_contents($tf, json_encode(array_values($fails)), LOCK_EX);
		sleep(1);
		$error = 'Wrong username or password.';
	}
} elseif (auth_user() !== null) {
	header('Location: ./');
	exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Sign in · Energy Monitor</title>
<link rel="icon" href="favicon.svg" type="image/svg+xml">
<link rel="icon" href="favicon-32.png" type="image/png" sizes="32x32">
<link rel="apple-touch-icon" href="apple-touch-icon.png">
<meta name="theme-color" content="#3a6ea5">
<style>
:root { --bg: #f6f7f9; --card: #fff; --text: #1b1f24; --muted: #6a737d; --line: #e3e6ea; --accent: #3a6ea5; --err: #d1495b; }
@media (prefers-color-scheme: dark) {
	:root { --bg: #111418; --card: #1a1f25; --text: #e6e8eb; --muted: #8b949e; --line: #2b323a; --accent: #6ea4dc; --err: #ef6f7f; }
}
* { box-sizing: border-box; }
body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 16px;
	background: var(--bg); color: var(--text); font: 15px/1.4 system-ui, -apple-system, "Segoe UI", sans-serif; }
form { width: 100%; max-width: 340px; background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 24px; }
.brand { display: flex; align-items: center; gap: 10px; margin-bottom: 18px; }
.brand img { width: 32px; height: 32px; }
h1 { font-size: 19px; margin: 0; font-weight: 600; }
label { display: block; font-size: 13px; color: var(--muted); margin: 12px 0 4px; font-weight: 600; }
input[type=text], input[type=password] { width: 100%; padding: 9px 11px; font: inherit; color: var(--text);
	background: var(--bg); border: 1px solid var(--line); border-radius: 8px; }
input:focus { outline: 2px solid var(--accent); outline-offset: -1px; border-color: transparent; }
.remember { display: flex; align-items: center; gap: 8px; margin: 14px 0 18px; font-size: 14px; color: var(--muted); font-weight: 400; }
button { width: 100%; padding: 10px; border: 0; border-radius: 8px; background: var(--accent); color: #fff; font: inherit; font-weight: 600; cursor: pointer; }
.err { color: var(--err); font-size: 14px; margin: 0 0 4px; }
</style>
</head>
<body>
<form method="post" action="login.php">
	<div class="brand"><img src="favicon.svg" alt=""><h1>Energy Monitor</h1></div>
	<?php if ($error): ?><p class="err" role="alert"><?= htmlspecialchars($error) ?></p><?php endif ?>
	<label for="user">Username</label>
	<input type="text" id="user" name="user" value="<?= htmlspecialchars($user) ?>" autocomplete="username" autocapitalize="none" required autofocus>
	<label for="pass">Password</label>
	<input type="password" id="pass" name="pass" autocomplete="current-password" required>
	<label class="remember"><input type="checkbox" name="remember" value="1" checked> Keep me signed in for 30 days</label>
	<button type="submit">Sign in</button>
</form>
</body>
</html>
