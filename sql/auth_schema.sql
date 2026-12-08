-- Central authentication database (grocery_auth).
-- One row per grocery account. Several people share one account/login.
-- Each account has its own database (db_name), cloned from grocery_template.
-- db_host/db_user/db_pass are NULL when the default credentials apply
-- (local dev); on IONOS each database has its own user, stored here.

CREATE TABLE accounts (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name          VARCHAR(80)  NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    db_name       VARCHAR(64)  NOT NULL,
    db_host       VARCHAR(255) NULL,
    db_user       VARCHAR(64)  NULL,
    db_pass       VARCHAR(255) NULL,
    created_at    DATETIME     NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_accounts_name (name),
    UNIQUE KEY uq_accounts_db (db_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
