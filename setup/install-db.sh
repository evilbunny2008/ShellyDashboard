#!/bin/sh
# Creates the shelly database, tables and DB user (password taken from ../config.php).
# Run as root:  sh setup/install-db.sh
set -e
DIR=$(dirname "$0")
PW=$(php -r 'echo (require "'"$DIR"'/../config.php")["db"]["pass"];')
{
	cat "$DIR/schema.sql"
	echo "CREATE USER IF NOT EXISTS 'shelly'@'localhost' IDENTIFIED BY '$PW';"
	echo "CREATE USER IF NOT EXISTS 'shelly'@'127.0.0.1' IDENTIFIED BY '$PW';"
	echo "GRANT SELECT, INSERT, UPDATE ON shelly.* TO 'shelly'@'localhost', 'shelly'@'127.0.0.1';"
	echo "FLUSH PRIVILEGES;"
} | mariadb -u root -p
echo "Done. Node-RED DB user: shelly   password: $PW"
