-- Minimal seed data for grocery_template.
-- Real reference data (items, recipes, menu, stores) is loaded by the Access
-- migration (scripts/import_access.php); this file only guarantees the app
-- is usable on an empty template.

INSERT INTO settings (setting_key, setting_value) VALUES
    ('rotation_anchor_date', NULL);

INSERT INTO meal_times (name, sort_order, enabled) VALUES
    ('Breakfast', 1, 1),
    ('Lunch',     2, 1),
    ('Dinner',    3, 1),
    ('Snack',     4, 1);

INSERT INTO seasons (name, description) VALUES
    ('All year', 'Suitable in any season'),
    ('Summer',   'Warm-weather meals'),
    ('Winter',   'Cold-weather meals');

INSERT INTO meal_tags (name, sort_order) VALUES
    ('Quick',      1),
    ('Vegetarian', 2),
    ('Favourite',  3);

INSERT INTO categories (name, sort_order) VALUES
    ('Produce',    1),
    ('Dairy',      2),
    ('Meat',       3),
    ('Bakery',     4),
    ('Frozen',     5),
    ('Pantry',     6),
    ('Household',  7);
