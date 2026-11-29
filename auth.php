<?php
// Login handling for the Shelly dashboard.
// Users live in users.php (gitignored): ['name' => password_hash(...)], managed with setup/passwd.php.
// The login cookie is "user|expiry|hmac" signed with config secret + the user's password hash,
// so changing a password (or the secret) signs that user out everywhere.

const AUTH_COOKIE = 'shelly_auth';
const AUTH_REMEMBER = 30 * 86400;   // "keep me signed in"
const AUTH_SESSION  = 12 * 3600;    // otherwise

function auth_secret(): string
{
	static $s;
	if ($s === null) {
		$s = (require __DIR__ . '/config.php')['secret'] ?? '';
		if (strlen($s) < 32) {
			http_response_code(500);
			exit("Set a 'secret' of at least 32 characters in config.php (e.g. openssl rand -hex 32).");
		}
	}
	return $s;
}

function auth_users(): array
{
	$f = __DIR__ . '/users.php';
	return is_file($f) ? (require $f) : [];
}

function auth_sig(string $user, int $exp, string $hash): string
{
	return hash_hmac('sha256', "$user|$exp|$hash", auth_secret());
}

function auth_user(): ?string
{
	$p = explode('|', $_COOKIE[AUTH_COOKIE] ?? '');
	if (count($p) !== 3) return null;
	[$user, $exp, $sig] = $p;
	$users = auth_users();
	if (!isset($users[$user]) || (int)$exp < time()) return null;
	return hash_equals(auth_sig($user, (int)$exp, $users[$user]), $sig) ? $user : null;
}

function auth_set_cookie(string $value, int $expires): void
{
	setcookie(AUTH_COOKIE, $value, [
		'expires' => $expires, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
	]);
}

function auth_login(string $user, string $pass, bool $remember): bool
{
	$users = auth_users();
	// verify against a dummy hash for unknown users so timing doesn't reveal valid names
	$hash = $users[$user] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
	if (!password_verify($pass, $hash) || !isset($users[$user])) return false;
	$exp = time() + ($remember ? AUTH_REMEMBER : AUTH_SESSION);
	auth_set_cookie("$user|$exp|" . auth_sig($user, $exp, $hash), $remember ? $exp : 0);
	return true;
}

function auth_logout(): void
{
	auth_set_cookie('', 1);
}

// Call at the top of every protected page. $api = true answers 401 JSON instead of redirecting.
function require_login(bool $api = false): string
{
	$u = auth_user();
	if ($u !== null) return $u;
	if ($api) {
		http_response_code(401);
		header('Content-Type: application/json');
		exit('{"error":"login required"}');
	}
	header('Location: login.php');
	exit;
}
