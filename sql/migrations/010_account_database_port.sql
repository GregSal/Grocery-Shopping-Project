-- Run against the authentication database only, after migration 009.
ALTER TABLE accounts ADD COLUMN db_port SMALLINT UNSIGNED NULL AFTER db_host;
