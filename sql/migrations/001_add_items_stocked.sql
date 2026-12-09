-- Migration 001: keep-in-stock flag on items.
--
-- Adds items.stocked, the "keep in stock" staple flag (imported from the
-- Access Food Item "Show" column). Stocked items are suggested on every
-- shopping list alongside menu suggestions.
--
-- Run against grocery_template AND every existing account database.

ALTER TABLE items
    ADD COLUMN stocked TINYINT(1) NOT NULL DEFAULT 0 AFTER active;
