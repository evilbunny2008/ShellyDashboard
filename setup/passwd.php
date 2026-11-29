<?php
// Manage dashboard logins (stored as bcrypt hashes in ../users.php, which is gitignored).
//   php setup/passwd.php <user>            add user / change password (prompts)
//   php setup/passwd.php <user> <password> same, non-interactive
//   php setup/passwd.php -d <user>         delete user
//   php setup/passwd.php -l                list users
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$file  = dirname(__DIR__) . '/users.php';
$users = is_file($file) ? (require $file) : [];
$args  = array_slice($argv, 1);

function save(string $file, array $users): void
{
	ksort($users);
	$tmp = "$file.tmp";
	file_put_contents($tmp, "<?php\n// Dashboard logins — managed by setup/passwd.php\nreturn " . var_export($users, true) . ";\n");
	@chgrp($tmp, 'www-data');
	chmod($tmp, 0640);
	rename($tmp, $file);
}

if (($args[0] ?? '') === '-l') {
	echo $users ? implode("\n", array_keys($users)) . "\n" : "(no users)\n";
	exit;
}
if (($args[0] ?? '') === '-d' && isset($args[1])) {
	if (!isset($users[$args[1]])) exit("No such user.\n");
	unset($users[$args[1]]);
	save($file, $users);
	exit("Deleted {$args[1]}.\n");
}

$user = $args[0] ?? '';
if (!preg_match('/^[A-Za-z0-9._@-]{1,64}$/', $user)) {
	fwrite(STDERR, "Usage: php setup/passwd.php <user> [password] | -d <user> | -l\n(username: letters, digits, . _ @ -)\n");
	exit(1);
}

$pass = $args[1] ?? null;
if ($pass === null) {
	$tty = stream_isatty(STDIN);
	if ($tty) shell_exec('stty -echo');
	echo "Password for $user: ";
	$pass = rtrim((string)fgets(STDIN), "\r\n");
	echo "\nRepeat: ";
	$again = rtrim((string)fgets(STDIN), "\r\n");
	if ($tty) shell_exec('stty echo');
	echo "\n";
	if ($pass !== $again) exit("Passwords don't match.\n");
}
if (strlen($pass) < 8) exit("Password must be at least 8 characters.\n");

$new = !isset($users[$user]);
$users[$user] = password_hash($pass, PASSWORD_DEFAULT);
save($file, $users);
echo ($new ? "Added" : "Updated") . " $user.\n";
