-- Replace meal descriptions with preparation complexity and link recipes to
-- their meal time. Run against grocery_template AND every existing account DB
-- before deploying the updated application.

INSERT INTO meal_times (name, sort_order, enabled)
SELECT 'Supper', COALESCE((SELECT MAX(sort_order) FROM meal_times), 0) + 1, 1
WHERE NOT EXISTS (SELECT 1 FROM meal_times WHERE name = 'Supper');

ALTER TABLE recipes
    ADD COLUMN meal_time_id INT UNSIGNED NULL AFTER season_id;

UPDATE recipes r
LEFT JOIN meal_descriptions d ON d.id = r.description_id
SET r.meal_time_id = COALESCE(
    d.meal_time_id,
    (SELECT id FROM meal_times WHERE name = 'Supper' LIMIT 1)
);

ALTER TABLE recipes
    DROP FOREIGN KEY fk_recipes_description,
    DROP INDEX ix_recipes_description,
    DROP COLUMN description_id,
    MODIFY COLUMN meal_time_id INT UNSIGNED NOT NULL,
    ADD COLUMN complexity_id INT UNSIGNED NULL AFTER meal_time_id,
    ADD KEY ix_recipes_meal_time (meal_time_id),
    ADD CONSTRAINT fk_recipes_meal_time FOREIGN KEY (meal_time_id)
        REFERENCES meal_times (id) ON DELETE RESTRICT;

ALTER TABLE meal_descriptions
    DROP FOREIGN KEY fk_meal_descriptions_time,
    DROP INDEX ix_meal_descriptions_time,
    DROP COLUMN meal_time_id,
    CHANGE COLUMN summary description VARCHAR(255) NULL;

RENAME TABLE meal_descriptions TO meal_complexity;

DELETE FROM meal_complexity;

INSERT INTO meal_complexity (name, description, sort_order) VALUES
    ('Quick',            'Meal that takes less than 1/2 hour to prepare', 1),
    ('Regular',          'Meal that takes between 1/2 hour and 1 hour to prepare', 2),
    ('Long Preparation', 'Meal that takes more that 1 hour to prepare', 3),
    ('Extra Prep',       'Meal that requires preparation the day before', 4),
    ('None',             'Meal that requires no preparation e.g. Leftovers, eating out', 5);

ALTER TABLE recipes
    ADD KEY ix_recipes_complexity (complexity_id),
    ADD CONSTRAINT fk_recipes_complexity FOREIGN KEY (complexity_id)
        REFERENCES meal_complexity (id) ON DELETE SET NULL;

ALTER TABLE meal_complexity
    ADD UNIQUE KEY uq_meal_complexity_name (name);
