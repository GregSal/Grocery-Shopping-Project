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
    ('Snack',     4, 1),
    ('Supper',    5, 1);

INSERT INTO meal_complexity (name, description, sort_order) VALUES
    ('Quick',            'Meal that takes less than 1/2 hour to prepare', 1),
    ('Regular',          'Meal that takes between 1/2 hour and 1 hour to prepare', 2),
    ('Long Preparation', 'Meal that takes more that 1 hour to prepare', 3),
    ('Extra Prep',       'Meal that requires preparation the day before', 4),
    ('None',             'Meal that requires no preparation e.g. Leftovers, eating out', 5);

INSERT INTO seasons (name, description) VALUES
    ('All year', 'Suitable in any season'),
    ('Summer',   'Warm-weather meals'),
    ('Winter',   'Cold-weather meals');

INSERT INTO meal_tags (name, description, sort_order) VALUES
    ('Hot',        'Cooked meal served hot', 1),
    ('Cold',       'Meal that don''t require heating up', 2),
    ('Vegetarian', 'Non-meat meal', 3),
    ('Travel',     'Meals which can be eaten on-the-go', 4);

INSERT INTO categories (name, sort_order) VALUES
    ('Produce',    1),
    ('Dairy',      2),
    ('Meat',       3),
    ('Bakery',     4),
    ('Frozen',     5),
    ('Pantry',     6),
    ('Household',  7);
