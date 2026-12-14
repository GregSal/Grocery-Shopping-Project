-- Per-account database schema (grocery_template).
-- This database is the reference/template: new account databases are cloned
-- from it (schema + rows). Keep it loadable into an empty database.
--
-- Design conventions (see plan): surrogate INT PKs everywhere, lookup tables
-- instead of enums where growth is plausible, qty/unit split into separate
-- columns with a raw-text fallback, nullable FKs for optional relationships.
-- Future extensions (brands, prices, units, finer routing) attach to these
-- keys without reshaping existing tables.

SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------- lookups

-- Key/value account settings (e.g. rotation_anchor_date).
CREATE TABLE settings (
    setting_key   VARCHAR(60)  NOT NULL,
    setting_value VARCHAR(255) NULL,
    PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Meal times (breakfast/lunch/dinner/supper/snack). `enabled` drives which rows
-- appear in the menu planner for this account.
CREATE TABLE meal_times (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name       VARCHAR(50)  NOT NULL,
    sort_order INT          NOT NULL DEFAULT 0,
    enabled    TINYINT(1)   NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_meal_times_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE seasons (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name        VARCHAR(50)  NOT NULL,
    description VARCHAR(255) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_seasons_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Preparation complexity is independent of meal time.
CREATE TABLE meal_complexity (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name        VARCHAR(50)  NOT NULL,
    description VARCHAR(255) NULL,
    sort_order  INT          NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_meal_complexity_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Account-customizable tags for meals/recipes.
CREATE TABLE meal_tags (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name        VARCHAR(50)  NOT NULL,
    description VARCHAR(255) NULL,
    sort_order  INT          NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_meal_tags_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Household members (cook assignment now; more uses later).
CREATE TABLE people (
    id   INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(50)  NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_people_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- items

CREATE TABLE categories (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name       VARCHAR(80)  NOT NULL,
    sort_order INT          NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_categories_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Master grocery items. Brand-neutral "product concepts": a future brands
-- table (+ item_brands junction with required/preferred/cheapest levels)
-- will reference items.id without changing this table.
CREATE TABLE items (
    id           INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    name         VARCHAR(100)  NOT NULL,
    category_id  INT UNSIGNED  NULL,
    default_qty  DECIMAL(10,3) NULL,
    default_unit VARCHAR(30)   NULL,
    qty_text     VARCHAR(80)   NULL,     -- raw quantity text when unparseable
    active       TINYINT(1)    NOT NULL DEFAULT 1,
    stocked      TINYINT(1)    NOT NULL DEFAULT 0,  -- keep-in-stock staple: suggested on every list
    PRIMARY KEY (id),
    UNIQUE KEY uq_items_name (name),
    KEY ix_items_category (category_id),
    CONSTRAINT fk_items_category FOREIGN KEY (category_id)
        REFERENCES categories (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- recipes

CREATE TABLE recipes (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name            VARCHAR(100) NOT NULL,
    season_id       INT UNSIGNED NULL,
    meal_time_id    INT UNSIGNED NOT NULL,
    complexity_id   INT UNSIGNED NULL,
    lunch_leftovers TINYINT(1)   NOT NULL DEFAULT 0,
    notes           TEXT         NULL,
    active          TINYINT(1)   NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_recipes_name (name),
    KEY ix_recipes_season (season_id),
    KEY ix_recipes_meal_time (meal_time_id),
    KEY ix_recipes_complexity (complexity_id),
    CONSTRAINT fk_recipes_season FOREIGN KEY (season_id)
        REFERENCES seasons (id) ON DELETE SET NULL,
    CONSTRAINT fk_recipes_meal_time FOREIGN KEY (meal_time_id)
        REFERENCES meal_times (id) ON DELETE RESTRICT,
    CONSTRAINT fk_recipes_complexity FOREIGN KEY (complexity_id)
        REFERENCES meal_complexity (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE recipe_tags (
    recipe_id INT UNSIGNED NOT NULL,
    tag_id    INT UNSIGNED NOT NULL,
    PRIMARY KEY (recipe_id, tag_id),
    KEY ix_recipe_tags_tag (tag_id),
    CONSTRAINT fk_recipe_tags_recipe FOREIGN KEY (recipe_id)
        REFERENCES recipes (id) ON DELETE CASCADE,
    CONSTRAINT fk_recipe_tags_tag FOREIGN KEY (tag_id)
        REFERENCES meal_tags (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE recipe_cooks (
    recipe_id INT UNSIGNED NOT NULL,
    person_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (recipe_id, person_id),
    KEY ix_recipe_cooks_person (person_id),
    CONSTRAINT fk_recipe_cooks_recipe FOREIGN KEY (recipe_id)
        REFERENCES recipes (id) ON DELETE CASCADE,
    CONSTRAINT fk_recipe_cooks_person FOREIGN KEY (person_id)
        REFERENCES people (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ingredient lines. qty/unit split for future unit conversion; qty_text
-- preserves the original free-form quantity when it could not be parsed.
CREATE TABLE recipe_items (
    id        INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    recipe_id INT UNSIGNED  NOT NULL,
    item_id   INT UNSIGNED  NOT NULL,
    qty       DECIMAL(10,3) NULL,
    unit      VARCHAR(30)   NULL,
    qty_text  VARCHAR(80)   NULL,
    PRIMARY KEY (id),
    KEY ix_recipe_items_recipe (recipe_id),
    KEY ix_recipe_items_item (item_id),
    CONSTRAINT fk_recipe_items_recipe FOREIGN KEY (recipe_id)
        REFERENCES recipes (id) ON DELETE CASCADE,
    CONSTRAINT fk_recipe_items_item FOREIGN KEY (item_id)
        REFERENCES items (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- menu

-- 4-week rotating menu. day_of_week: 1 = Monday ... 7 = Sunday (ISO-8601).
CREATE TABLE menu_slots (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    week_no      TINYINT      NOT NULL,            -- 1..4
    day_of_week  TINYINT      NOT NULL,            -- 1..7
    meal_time_id INT UNSIGNED NOT NULL,
    recipe_id    INT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_menu_slot (week_no, day_of_week, meal_time_id),
    KEY ix_menu_slots_recipe (recipe_id),
    CONSTRAINT fk_menu_slots_time FOREIGN KEY (meal_time_id)
        REFERENCES meal_times (id) ON DELETE CASCADE,
    CONSTRAINT fk_menu_slots_recipe FOREIGN KEY (recipe_id)
        REFERENCES recipes (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Skip one meal on one real-world date.
CREATE TABLE menu_skips (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    skip_date    DATE         NOT NULL,
    meal_time_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_menu_skip (skip_date, meal_time_id),
    CONSTRAINT fk_menu_skips_time FOREIGN KEY (meal_time_id)
        REFERENCES meal_times (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A rotation slot whose meal is leftovers from an earlier recipe
-- (e.g. Tuesday lunch = Monday dinner's leftovers).
CREATE TABLE menu_leftovers (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    week_no          TINYINT      NOT NULL,
    day_of_week      TINYINT      NOT NULL,
    meal_time_id     INT UNSIGNED NOT NULL,
    source_recipe_id INT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_menu_leftover (week_no, day_of_week, meal_time_id),
    KEY ix_menu_leftovers_recipe (source_recipe_id),
    CONSTRAINT fk_menu_leftovers_time FOREIGN KEY (meal_time_id)
        REFERENCES meal_times (id) ON DELETE CASCADE,
    CONSTRAINT fk_menu_leftovers_recipe FOREIGN KEY (source_recipe_id)
        REFERENCES recipes (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- stores

CREATE TABLE stores (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name       VARCHAR(80)  NOT NULL,
    sort_order INT          NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_stores_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Aisles/sections of a store; sort_order defines the shopping route.
CREATE TABLE store_sections (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    store_id   INT UNSIGNED NOT NULL,
    name       VARCHAR(80)  NOT NULL,
    sort_order INT          NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_store_sections (store_id, name),
    CONSTRAINT fk_store_sections_store FOREIGN KEY (store_id)
        REFERENCES stores (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Where an item is found in a given store. A future item_prices table keys
-- on the same (item, store) axis.
CREATE TABLE item_placements (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    store_id   INT UNSIGNED NOT NULL,
    item_id    INT UNSIGNED NOT NULL,
    section_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_item_placement (store_id, item_id),
    KEY ix_item_placements_item (item_id),
    KEY ix_item_placements_section (section_id),
    CONSTRAINT fk_item_placements_store FOREIGN KEY (store_id)
        REFERENCES stores (id) ON DELETE CASCADE,
    CONSTRAINT fk_item_placements_item FOREIGN KEY (item_id)
        REFERENCES items (id) ON DELETE CASCADE,
    CONSTRAINT fk_item_placements_section FOREIGN KEY (section_id)
        REFERENCES store_sections (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- lists

CREATE TABLE shopping_lists (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name       VARCHAR(80)  NOT NULL,
    status     VARCHAR(20)  NOT NULL DEFAULT 'building',  -- building|shopping|done
    created_at DATETIME     NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One line on a shopping list.
--   source: menu|manual|stocked  — where the line came from
--   state:  suggested|needed|skipped|in_cart
--           suggestions become needed (accept) or skipped (have at home)
CREATE TABLE shopping_list_items (
    id        INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    list_id   INT UNSIGNED  NOT NULL,
    item_id   INT UNSIGNED  NULL,          -- null for ad-hoc text lines
    name_text VARCHAR(100)  NULL,          -- ad-hoc name when item_id is null
    qty       DECIMAL(10,3) NULL,
    unit      VARCHAR(30)   NULL,
    qty_text  VARCHAR(80)   NULL,
    details   VARCHAR(255)  NULL,          -- list-specific amount, brand or other details
    source    VARCHAR(10)   NOT NULL DEFAULT 'manual',
    state     VARCHAR(10)   NOT NULL DEFAULT 'needed',
    recipe_id INT UNSIGNED  NULL,          -- provenance for menu suggestions
    PRIMARY KEY (id),
    KEY ix_sli_list (list_id),
    KEY ix_sli_item (item_id),
    KEY ix_sli_recipe (recipe_id),
    CONSTRAINT fk_sli_list FOREIGN KEY (list_id)
        REFERENCES shopping_lists (id) ON DELETE CASCADE,
    CONSTRAINT fk_sli_item FOREIGN KEY (item_id)
        REFERENCES items (id) ON DELETE CASCADE,
    CONSTRAINT fk_sli_recipe FOREIGN KEY (recipe_id)
        REFERENCES recipes (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
