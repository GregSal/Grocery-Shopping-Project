-- Run only against the existing authentication database, not household databases.
ALTER TABLE accounts
    MODIFY name VARCHAR(80) NULL,
    MODIFY password_hash VARCHAR(255) NULL,
    DROP INDEX uq_accounts_db,
    ADD INDEX idx_accounts_db (db_name);
