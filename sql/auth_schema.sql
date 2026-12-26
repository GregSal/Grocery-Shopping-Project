-- Central authentication database (grocery_auth).
-- One row per grocery account. Several people share one account/login.
-- Accounts may share a database. Rows with NULL name and password_hash
-- reserve an empty database for a future signup. NULL connection fields
-- inherit the configured default credentials.

CREATE TABLE accounts (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name          VARCHAR(80)  NULL,
    password_hash VARCHAR(255) NULL,
    db_name       VARCHAR(64)  NOT NULL,
    db_host       VARCHAR(255) NULL,
    db_port       SMALLINT UNSIGNED NULL,
    db_user       VARCHAR(64)  NULL,
    db_pass       VARCHAR(255) NULL,
    created_at    DATETIME     NOT NULL,
    database_state VARCHAR(16) NOT NULL DEFAULT 'ready',
    PRIMARY KEY (id),
    UNIQUE KEY uq_accounts_name (name),
    KEY idx_accounts_db (db_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE admin_login_attempts (
    client_key CHAR(64) NOT NULL PRIMARY KEY,
    failures INT UNSIGNED NOT NULL DEFAULT 0,
    expires_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
