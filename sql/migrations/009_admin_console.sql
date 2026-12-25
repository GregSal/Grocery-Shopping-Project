-- Run against the auth database only, after migration 008.
ALTER TABLE accounts
    ADD COLUMN database_state VARCHAR(16) NOT NULL DEFAULT 'ready';

CREATE TABLE admin_login_attempts (
    client_key CHAR(64) NOT NULL PRIMARY KEY,
    failures INT UNSIGNED NOT NULL DEFAULT 0,
    expires_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
