# Shelly Dashboard

A self-hosted replacement for the Shelly Cloud energy views, for the **Shelly Pro 3EM** on a single-phase or three-phase supply. Readings are polled locally over Modbus TCP by Node-RED, logged to MariaDB once a minute, and shown on a small PHP dashboard. Nothing leaves your network.

- **Live view.** Power, voltage, current, power factor and frequency per channel, refreshed every 2 seconds straight from the meter, plus today's energy in and out.
- **History.** Day view with 1-minute power and voltage curves and hourly energy. Month and year views with daily and monthly energy bars and per-channel totals.
- **Exact energy totals.** The meter's own lifetime Wh counters are stored with every row, so totals for any period are counter differences. Gaps, restarts and database outages don't lose energy; it shows up in the next logged hour.
- **Login.** Username/password sign-in with bcrypt hashes, HMAC-signed cookies and brute-force throttling.
- **MQTT.** Energy counters are also published as retained messages for Home Assistant or anything else on your broker.
- Light and dark themes, mobile-friendly, time-zone and DST aware.

## Screenshots

*Made-up data and prices, not a real home.*

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="screenshots/day-dark.png">
  <img src="screenshots/day-light.png" alt="Day view: live tiles for mains, battery and solar, power and voltage curves, hourly energy and totals with costs">
</picture>

<details>
<summary>Month view</summary>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="screenshots/month-dark.png">
  <img src="screenshots/month-light.png" alt="Month view: daily energy and totals with costs">
</picture>

</details>

## How it fits together

```
Shelly Pro 3EM ──Modbus TCP──▶ Node-RED ──▶ MQTT  shelly/fast/*      (1 s power readings)
      │                          │      └─▶ MQTT  shelly/energy/em1:N (Wh counters, retained)
      │                          └──────▶ MariaDB shelly.em_minute    (1 row / channel / minute)
      │                                            │
      └──── local RPC (live tiles) ────▶ PHP dashboard (api.php) ◀──┘
```

## Requirements

- Shelly Pro 3EM set to the **monophase** profile, even on a three-phase supply (see [Example layouts](#example-layouts)), with **Modbus TCP enabled** (device web UI → Settings → Modbus)
- Node-RED with [`node-red-contrib-modbus`](https://flows.nodered.org/node/node-red-contrib-modbus) and [`node-red-node-mysql`](https://flows.nodered.org/node/node-red-node-mysql)
- An MQTT broker
- MariaDB 10.5+ (or MySQL 8)
- A web server with PHP 8.1+ and `pdo_mysql`, served over **HTTPS** (the login cookie is `Secure`)

## Installation

### 1. Get the code

```sh
git clone https://github.com/evilbunny2008/ShellyDashboard.git /usr/src/ShellyDashboard
ln -s /usr/src/ShellyDashboard /var/www/shelly     # or point your vhost root at it
```

### 2. Configure

```sh
cd /usr/src/ShellyDashboard
cp config.php.sample config.php
chgrp www-data config.php && chmod 640 config.php
openssl rand -hex 32        # paste into 'secret'
openssl rand -base64 18     # paste into db 'pass'
```

Edit `config.php`:

| Key | Purpose |
|---|---|
| `db` | Database connection. The DB user is created from these values in step 3. |
| `device` | Base URL of the meter, e.g. `http://192.168.0.100`. Used by the live view. |
| `tz` | Time zone for day, month and year boundaries, e.g. `Australia/Sydney`. |
| `secret` | **Required.** At least 32 random characters; signs login cookies. Changing it logs everyone out. |
| `channels` | Name and in/out labels for `em1:0`–`em1:2` (see [Example layouts](#example-layouts)). `'grid' => true` marks a channel on the incoming mains, so its import is labelled free / paid. |
| `free_import` | Free grid import windows in local time, e.g. `[['11:00', '14:00']]`. Import inside them is shown apart from the rest in the energy chart, tiles and totals. Empty (the default) turns it off. |
| `import_rates` | Import rates in local time in c/kWh including any tax, e.g. `[['00:00', '16:00', 30], ['16:00', '23:00', 45 * 1.1], ['23:00', '24:00', 30]]`. Overlapping windows add up, and import outside every window counts as free, so leave free periods out. Shown as import cost in the same places as the export earnings below, with the net of the two in the totals. Empty (the default) turns it off. |
| `export_rates` | Paid export windows in local time with a rate in c/kWh, e.g. `[['15:00', '21:00', 3], ['17:00', '19:00', 7, 12]]`. Overlapping windows add up, and the optional fourth value limits the kWh paid per day at that rate, so this pays 3c from 3pm to 9pm, plus 7c on the first 12 kWh from 5pm to 7pm. Shown as export earnings on the grid tile, in the energy chart's popup and in the totals, along with the kWh that earned it, for channels marked `'grid' => true`. Empty (the default) turns it off. |
| `daily_fee` | Daily connection (supply) fee in dollars, including any tax, e.g. `1.50`. Counted for every day with data and included in the net cost. `0` (the default) turns it off. |
| `daily_rebate` | Daily rebate or concession in dollars, taken off the net cost for every day with data. The net cost is then shown both with and without it. As on a bill, a negative net cost means you are in credit. A bill's rebate divided by its number of days, e.g. `28.00 / 28`. `0` (the default) turns it off. |
| `import_credit` | Daily credit for importing very little in a window, as `[start, end, kWh, dollars]`, e.g. `['17:00', '19:00', 0.05, 1]` for $1 when less than 50 Wh is imported from 5pm to 7pm. Shown as – until the window is over or the limit is reached; until then the net cost is shown both with and without the credit. Empty (the default) turns it off. |
| `import_extra` | Import in W that your retailer's meter counts and the Shelly misses, such as a constant trickle while a battery holds the grid near zero. Work it out by comparing a bill with the **Bill** view. Added to the import cost only, whenever an import rate applies; the kWh shown and the low-import credit stay as measured. `0` (the default) turns it off. |
| `bill_cycle` | Your retailer's billing period, as `[last day of any bill, days in a bill]`, e.g. `['2026-01-31', 28]`. Adds a **Bill** view next to Month, with the same daily bars and totals. Empty (the default) leaves it out. |

### 3. Create the database

```sh
sh setup/install-db.sh      # asks for the MariaDB root password
```

This creates the `shelly` database, the `em_minute` table and a `shelly` user with only SELECT, INSERT and UPDATE rights. It uses the password from `config.php`.

### 4. Import the Node-RED flow

1. Install `node-red-node-mysql` (Manage palette → Install).
2. Import `setup/node-red-shelly-logger.json` (Menu → Import). This adds a **Shelly Logger** tab.
3. Open the nodes flagged as unconfigured and select **your own** Modbus client (the meter's IP, port 502, unit ID 1) and MQTT broker.
4. Open the **shelly db** config node and enter the DB user and password from `config.php`.
5. Deploy.

The tab has three parts, all reading the meter over the same Modbus client:

- **Power poller.** Reads input registers 2000–2059 (FC4) every second and publishes one JSON object per channel on `shelly/fast/em1:N`, plus all three as an array on `shelly/fast/all`:

  ```json
  [{"channel":0,"ts":1764400000,"voltage":244.8,"current":12.67,"power":-3041.5,"apparent":3105.2,"pf":0.98,"freq":50.0}, …]
  ```

  Readings are only passed on when the meter's own timestamp changes, so a missed or repeated poll doesn't double-count.
- **Energy counters.** Reads registers 2300–2359 every 10 seconds and publishes the import/export Wh counters (retained) on `shelly/energy/em1:N`.
- **Minute logger.** Rolls the 1-second readings from `shelly/fast/all` into one `em_minute` row per channel per minute (average, min and max power, plus the latest counters). If a minute has no readings, it repeats the last good one with `n = 0`, for up to 15 minutes; `setup/fill-gaps.php` later swaps those for the meter's own records.

If you already poll the meter elsewhere and publish `shelly/fast/all` in the same shape, delete the poller nodes.

### 5. Set up the web server

An example for nginx, with the dashboard at the root of its own site:

```nginx
server
{
	listen 443 ssl;
	server_name shelly.example.com;
	root /var/www/shelly;
	index index.php;

	ssl_certificate     /path/to/fullchain.pem;
	ssl_certificate_key /path/to/privkey.pem;

	location ~* \.php$
	{
		try_files $uri =404;
		fastcgi_pass unix:/run/php/php-fpm.sock;
		fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
		include fastcgi_params;
	}

	location ^~ /.git
	{
		deny all;
	}

	location ^~ /setup/
	{
		deny all;
	}

	location /
	{
		try_files $uri $uri/ =404;
	}
}
```

**Keep the two `deny all` blocks**, or their equivalent in another web server. `.git` has the whole repository, including your local commits and any login saved in a remote's URL, and nothing in `setup/` needs to be reached from a browser. If the dashboard is in a folder of another site, put the folder in front, e.g. `/shelly/.git`.

Check it by opening `/.git/config` in a browser. It should be refused.

### 6. Add a login

```sh
php setup/passwd.php admin          # generates and prints a random password
```

Then browse to the site and sign in. Logins are stored as bcrypt hashes in `users.php`, which is gitignored.

| Command | |
|---|---|
| `php setup/passwd.php <user>` | Add a user, or reset their password, to a random 16-character password (printed once) |
| `php setup/passwd.php <user> <password>` | Add a user or set this password (minimum 8 characters) |
| `php setup/passwd.php -p <user>` | Same, but prompts for the password so it stays out of your shell history |
| `php setup/passwd.php -l` | List users |
| `php setup/passwd.php -d <user>` | Delete a user |

Changing a password signs that user out everywhere. Five failed sign-ins from one IP within 15 minutes locks that IP out for the rest of the window.

### 7. (Optional) Fill gaps from the meter

The meter keeps its own 1-minute records, so minutes lost to WiFi or restarts can be added later, and minutes logged from fewer than 50 readings corrected. Rows taken from the meter have no `f_avg`; `n` stays the number of readings logged. Energy counters that were logged are never changed.

```sh
php setup/fill-gaps.php --all --dry-run   # show what would be added
php setup/fill-gaps.php --all             # check everything the meter still holds
```

To keep it filled, run it from cron, e.g. in `/etc/cron.d/shelly-fill-gaps` (adjust the path):

```
7-59/10 * * * * www-data php /var/www/shelly/setup/fill-gaps.php 2>&1 | logger -t shelly-fill-gaps
```

### 8. (Optional) Turn off Shelly Cloud

Once local logging is working, disable Cloud in the device web UI (Settings → Shelly Cloud), or run:

```sh
curl -X POST -d '{"id":1,"method":"Cloud.SetConfig","params":{"config":{"enable":false}}}' http://<meter-ip>/rpc
```

This stops remote access through the Shelly app.

## Example layouts

The meter has three current clamps (CTs) and three voltage inputs (A, B, C). In the **monophase** profile each channel `em1:N` is an independent meter, using CT *N* and voltage input A, B or C respectively. Both layouts below use that profile; `config.php.sample` contains both.

### Single-phase supply, three circuits

Bridge the A, B and C voltage terminals to the one phase, and put a CT on each circuit you want to measure:

```php
'channels' => [
	0 => ['name' => 'Mains',   'imp' => 'Grid import', 'exp' => 'Grid export', 'grid' => true],
	1 => ['name' => 'Battery', 'imp' => 'Charged',     'exp' => 'Discharged'],
	2 => ['name' => 'Solar',   'imp' => 'Consumed',    'exp' => 'Produced'],
],
```

### Three-phase supply, one CT per phase

Connect phases L1, L2 and L3 to voltage terminals A, B and C, and put CT 1, 2 and 3 on the matching incoming phases. Each CT must be on the same phase as its voltage input, or power and power factor will be wrong.

```php
'channels' => [
	0 => ['name' => 'Phase L1', 'imp' => 'Grid import', 'exp' => 'Grid export', 'grid' => true],
	1 => ['name' => 'Phase L2', 'imp' => 'Grid import', 'exp' => 'Grid export', 'grid' => true],
	2 => ['name' => 'Phase L3', 'imp' => 'Grid import', 'exp' => 'Grid export', 'grid' => true],
],
```

Each phase is metered separately, so import on one phase and export on another at the same moment are both counted rather than cancelling out. Many retailers bill three-phase sites on the **net** across all phases instead, so per-phase totals can be higher than your bill. The **triphase** device profile, which reports a combined net total, is not supported yet.

### Sign convention

Positive power increments the meter's **import** counter (`total_act_energy`); negative power increments the **export** counter (`total_act_ret_energy`). The `imp` and `exp` labels name those two directions for each channel. If a CT clamp is fitted the other way round, either flip it or enable **Reverse** for that channel in the device settings.

## Reference

### Modbus registers (monophase profile, input registers / FC4)

32-bit values are sent low word first. Each channel *N* occupies a 20-register block.

| Register | Type | Value |
|---|---|---|
| 2000 + 20N | uint32 | Timestamp of last update |
| 2003 + 20N | float | Voltage (V) |
| 2005 + 20N | float | Current (A) |
| 2007 + 20N | float | Active power (W) |
| 2009 + 20N | float | Apparent power (VA) |
| 2011 + 20N | float | Power factor |
| 2016 + 20N | float | Frequency (Hz) |
| 2310 + 20N | float | Total active energy, import (Wh) |
| 2312 + 20N | float | Total active energy, export (Wh) |

### MQTT topics

| Topic | Payload |
|---|---|
| `shelly/fast/em1:N`, `shelly/fast/all` | 1 s readings (from the poller in the flow) |
| `shelly/energy/em1:N` (retained, every 10 s) | `{"channel":0,"import_wh":134578.23,"export_wh":106405.81}` |

### Database

`em_minute`: one row per channel per minute, primary key `(ch, ts)`, about 1.6 million rows (roughly 150 MB) per year.

| Column | |
|---|---|
| `ts` | Unix time of the minute start (UTC) |
| `ch` | Channel 0–2 |
| `n` | Number of 1 s samples in the minute; 0 if the row was filled in |
| `p_avg`, `p_min`, `p_max` | Active power, W (negative = export) |
| `s_avg`, `v_avg`, `i_avg`, `pf_avg`, `f_avg` | Apparent power, voltage, current, power factor, frequency |
| `e_imp`, `e_exp` | Lifetime import and export counters (Wh) at the end of the minute |

Energy for a period is the counter at its end minus the counter at the end of the previous period. Negative steps, for example after a meter reset, are ignored.

### API

All endpoints need a signed-in session and return JSON (`401` otherwise).

| Request | Returns |
|---|---|
| `api.php?a=live` | Current readings and counters from the meter |
| `api.php?a=day&date=YYYY-MM-DD` | Minute power and voltage curves and hourly energy |
| `api.php?a=month&month=YYYY-MM` | Daily energy |
| `api.php?a=bill&date=YYYY-MM-DD` | Daily energy for the billing period with that date in it |
| `api.php?a=year&year=YYYY` | Monthly energy |

## Files

| Path | |
|---|---|
| `index.php` | Dashboard |
| `login.php`, `auth.php` | Sign-in page and session handling |
| `api.php` | JSON API |
| `config.php.sample` | Configuration template (`config.php` is gitignored) |
| `chart.js` | Bundled [Chart.js](https://www.chartjs.org) 4.5.1 (MIT) |
| `setup/schema.sql`, `setup/install-db.sh` | Database schema and installer |
| `setup/node-red-shelly-logger.json` | Node-RED flow: 1 s poller, energy counters and minute logger |
| `setup/passwd.php` | User management (CLI only) |
| `setup/fill-gaps.php` | Fills and corrects the log from the meter's own 1-minute records (CLI only) |

## License

Released into the public domain; see [LICENSE](LICENSE). Chart.js is MIT licensed.
