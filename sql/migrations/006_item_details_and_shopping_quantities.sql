-- Run against grocery_template AND every existing account DB after migration 005.
-- Preserve item defaults and recipe ingredient text under their new column names.
ALTER TABLE items
    CHANGE COLUMN qty_text details VARCHAR(255) NULL;

ALTER TABLE recipe_items
    CHANGE COLUMN description details VARCHAR(255) NULL;

-- Consolidate parsed list quantities before removing the separate columns.
UPDATE shopping_list_items
SET qty_text = CASE
    WHEN qty IS NOT NULL THEN CONCAT(
        TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM CAST(qty AS CHAR))),
        CASE WHEN unit IS NOT NULL AND unit <> '' THEN CONCAT(' ', unit) ELSE '' END,
        CASE WHEN qty_text IS NOT NULL AND qty_text <> '' THEN CONCAT(' ', qty_text) ELSE '' END
    )
    WHEN unit IS NOT NULL AND unit <> '' THEN CONCAT(
        unit,
        CASE WHEN qty_text IS NOT NULL AND qty_text <> '' THEN CONCAT(' ', qty_text) ELSE '' END
    )
    ELSE qty_text
END;

ALTER TABLE shopping_list_items
    DROP COLUMN qty,
    DROP COLUMN unit;
