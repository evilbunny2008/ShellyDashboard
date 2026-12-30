-- Shelly Pro 3EM statistics schema
CREATE DATABASE IF NOT EXISTS shelly CHARACTER SET utf8mb4;
USE shelly;

-- One row per channel per minute, written by the Node-RED "Shelly Logger" tab.
-- ts      = unix epoch of the minute start (UTC; bucket to local time in queries/PHP)
-- e_imp/e_exp = the meter's lifetime Wh counters at the end of that minute.
--               Energy for any period = counter difference, so nothing is lost
--               across gaps or restarts.
CREATE TABLE IF NOT EXISTS em_minute (
	ts      INT UNSIGNED     NOT NULL,
	ch      TINYINT UNSIGNED NOT NULL,
	n       SMALLINT UNSIGNED NOT NULL,   -- samples averaged (≈60)
	p_avg   FLOAT, p_min FLOAT, p_max FLOAT,  -- active power W (negative = export)
	s_avg   FLOAT,                         -- apparent power VA
	v_avg   FLOAT, i_avg FLOAT, pf_avg FLOAT, f_avg FLOAT,
	e_imp   DOUBLE,                        -- Wh, total_act_energy
	e_exp   DOUBLE,                        -- Wh, total_act_ret_energy
	PRIMARY KEY (ch, ts),
	KEY (ts)
) ENGINE=InnoDB;

-- Latest reading (single row, id = 1), refreshed every 2 s by the logger.
CREATE TABLE IF NOT EXISTS em_live (
	id   TINYINT UNSIGNED NOT NULL PRIMARY KEY,
	ts   INT UNSIGNED     NOT NULL,
	data TEXT             NOT NULL               -- JSON: per channel power, voltage, current, pf, freq and Wh counters
) ENGINE=InnoDB;
