-- Replace meal tags with the standard set and clear old recipe assignments.
-- Run against grocery_template AND every existing account DB.

ALTER TABLE meal_tags
    ADD COLUMN description VARCHAR(255) NULL AFTER name;

DELETE FROM recipe_tags;
DELETE FROM meal_tags;

INSERT INTO meal_tags (name, description, sort_order) VALUES
    ('Hot',        'Cooked meal served hot', 1),
    ('Cold',       'Meal that don''t require heating up', 2),
    ('Vegetarian', 'Non-meat meal', 3),
    ('Travel',     'Meals which can be eaten on-the-go', 4);
