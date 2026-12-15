-- Run against grocery_template AND every existing account DB before deploying.
-- Recipe descriptions may also be joined on shopping-list suggestions, so
-- widen the raw quantity text field to retain that literal text without parsing.
ALTER TABLE shopping_list_items
    MODIFY COLUMN qty_text TEXT NULL;

ALTER TABLE recipe_items
    ADD COLUMN description VARCHAR(255) NULL AFTER item_id;

UPDATE recipe_items
SET description = CASE
    WHEN qty IS NOT NULL THEN CONCAT(
        TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM CAST(qty AS CHAR))),
        CASE WHEN unit IS NOT NULL AND unit <> '' THEN CONCAT(' ', unit) ELSE '' END,
        CASE WHEN qty_text IS NOT NULL AND qty_text <> '' THEN CONCAT(' ', qty_text) ELSE '' END
    )
    ELSE NULLIF(qty_text, '')
END;

ALTER TABLE recipe_items
    DROP COLUMN qty,
    DROP COLUMN unit,
    DROP COLUMN qty_text;
