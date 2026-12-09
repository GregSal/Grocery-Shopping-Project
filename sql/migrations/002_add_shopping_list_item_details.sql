-- Run against grocery_template AND every existing account database.
ALTER TABLE shopping_list_items
    ADD COLUMN details VARCHAR(255) NULL AFTER qty_text;
