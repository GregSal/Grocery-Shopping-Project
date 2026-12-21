-- Run against grocery_template AND every existing account DB after migration 006.
ALTER TABLE items
    ADD COLUMN keeps_for INT NULL DEFAULT NULL AFTER details;
