-- Full row snapshot of grocery_acct_dev; load after template_schema.sql.
-- WARNING: Loading this seed replaces all existing template table data.
SET NAMES utf8mb4;
/*M!999999\- enable the sandbox mode */
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

START TRANSACTION;

DELETE FROM `shopping_list_items`;
DELETE FROM `item_placements`;
DELETE FROM `menu_leftovers`;
DELETE FROM `menu_skips`;
DELETE FROM `menu_slots`;
DELETE FROM `recipe_cooks`;
DELETE FROM `recipe_items`;
DELETE FROM `recipe_tags`;
DELETE FROM `recipes`;
DELETE FROM `store_sections`;
DELETE FROM `items`;
DELETE FROM `categories`;
DELETE FROM `meal_complexity`;
DELETE FROM `meal_tags`;
DELETE FROM `meal_times`;
DELETE FROM `people`;
DELETE FROM `seasons`;
DELETE FROM `settings`;
DELETE FROM `shopping_lists`;
DELETE FROM `stores`;

INSERT INTO `categories` VALUES
(1,'Breakfast',8),
(2,'Canned Food',6),
(3,'Chinese Grocery',14),
(4,'Condiments',7),
(5,'Cooking Supply',11),
(6,'Drink',1),
(7,'Fruit',5),
(8,'Grain',4),
(9,'Household',13),
(10,'Meat',2),
(11,'Misc.',12),
(12,'Snack',9),
(13,'Vegetable',3);

INSERT INTO `meal_complexity` VALUES
(14,'Quick','Meal that takes less than 1/2 hour to prepare',1),
(15,'Regular','Meal that takes between 1/2 hour and 1 hour to prepare',2),
(16,'Long Preparation','Meal that takes more that 1 hour to prepare',3),
(17,'Extra Prep','Meal that requires preparation the day before',4),
(18,'None','Meal that requires no preparation e.g. Leftovers, eating out',5);

INSERT INTO `meal_tags` VALUES
(4,'Hot','Cooked meal served hot',1),
(5,'Cold','Meal that don\'t require heating up',2),
(6,'Vegetarian','Non-meat meal',3),
(7,'Travel','Meals which can be eaten on-the-go',4);

INSERT INTO `meal_times` VALUES
(1,'Breakfast',5,0),
(2,'Lunch',2,1),
(3,'Supper',1,1),
(4,'Snack',4,0);

INSERT INTO `people` VALUES
(5,'All');

INSERT INTO `seasons` VALUES
(1,'All Seasons','Good for all seasons'),
(2,'Summer','Cool meals for hot weather'),
(3,'Winter','Hot meals for cold weather'),
(4,'Special Occasions','Meals for special holidays');

INSERT INTO `settings` VALUES
('rotation_anchor_date','2026-12-16');

INSERT INTO `shopping_lists` VALUES
(4,'List Dec 21','building','2026-12-21 14:20:58');

INSERT INTO `stores` VALUES
(1,'Loblaws',1),
(2,'Metro',2),
(3,'Farm Boy',3);

INSERT INTO `items` VALUES
(1,'Pepperoni',NULL,NULL,NULL,NULL,NULL,1,1),
(2,'Deli meat',NULL,NULL,NULL,NULL,NULL,1,1),
(3,'Green onion',NULL,NULL,NULL,NULL,NULL,1,1),
(4,'Bananas',NULL,NULL,NULL,NULL,NULL,1,1),
(5,'Apples',NULL,NULL,NULL,NULL,NULL,1,1),
(6,'Bok choi',NULL,NULL,NULL,NULL,NULL,1,1),
(7,'Cucumber',NULL,NULL,NULL,NULL,NULL,1,1),
(8,'Pizza dough',NULL,NULL,NULL,'$5/4',NULL,1,1),
(9,'Meatballs',NULL,NULL,NULL,NULL,NULL,1,1),
(10,'Hot dogs',NULL,NULL,NULL,'$16/12$17.78/kg',NULL,1,1),
(11,'Hot dog buns',NULL,NULL,NULL,NULL,NULL,1,1),
(12,'Chicken burgers',NULL,NULL,NULL,NULL,NULL,1,1),
(13,'Chicken pot pie',NULL,NULL,NULL,'$13',NULL,1,1),
(14,'Orange juice',NULL,NULL,NULL,NULL,NULL,1,1),
(15,'Milk',NULL,NULL,NULL,NULL,NULL,1,1),
(16,'Ketchup',NULL,NULL,NULL,'$6.49/L',NULL,1,1),
(17,'Mustard',NULL,NULL,NULL,NULL,NULL,1,1),
(18,'Eggs',NULL,NULL,NULL,'$4/12',NULL,1,1),
(19,'Butter',NULL,NULL,NULL,NULL,NULL,1,1),
(20,'Shredded mozzarella',NULL,NULL,NULL,NULL,NULL,1,1),
(21,'Mayonnaise',NULL,NULL,NULL,'$8.42/L',NULL,1,1),
(22,'Marinara sauce',NULL,NULL,NULL,'$8.77/L',NULL,1,1),
(23,'Tomato sauce',NULL,NULL,NULL,NULL,NULL,1,1),
(25,'Peanut butter',NULL,NULL,NULL,NULL,NULL,1,1),
(26,'Jam',NULL,NULL,NULL,NULL,NULL,1,1),
(27,'Siracha mayonnaise',NULL,NULL,NULL,NULL,NULL,1,1),
(28,'Cooking oil',NULL,NULL,NULL,NULL,NULL,1,1),
(29,'Saeurkraut',NULL,NULL,NULL,NULL,NULL,1,1),
(30,'Noodle bowls',NULL,NULL,NULL,NULL,NULL,1,1),
(31,'Crackers',NULL,NULL,NULL,'$14.43/kg',NULL,1,1),
(32,'Cereal',NULL,NULL,NULL,NULL,NULL,1,1),
(33,'Tomatoes',NULL,NULL,NULL,NULL,NULL,1,1),
(34,'Frozen peas',NULL,NULL,NULL,NULL,NULL,1,1),
(35,'Crunchy hazelnut spread',NULL,NULL,NULL,NULL,NULL,1,1),
(36,'Bell pepper',NULL,NULL,NULL,NULL,NULL,1,1),
(37,'Bell pepper (green)',NULL,NULL,NULL,NULL,NULL,1,1),
(38,'Burger buns',NULL,NULL,NULL,NULL,NULL,1,1),
(39,'Sausage buns',NULL,NULL,NULL,NULL,NULL,1,1),
(40,'Bread',NULL,NULL,NULL,NULL,NULL,1,1),
(41,'Sausages',NULL,NULL,NULL,NULL,NULL,1,1),
(42,'Onion',NULL,NULL,NULL,NULL,NULL,1,1),
(43,'Onion (red)',NULL,NULL,NULL,NULL,NULL,1,1),
(44,'Garlic',NULL,NULL,NULL,NULL,NULL,1,1),
(45,'Ginger',NULL,NULL,NULL,NULL,NULL,1,1),
(46,'Frozen dumplings',NULL,NULL,NULL,NULL,NULL,1,1),
(47,'Noodles',NULL,NULL,NULL,NULL,NULL,1,1),
(48,'Sesame oil',NULL,NULL,NULL,NULL,NULL,1,1),
(50,'Soy sauce',NULL,NULL,NULL,NULL,NULL,1,1),
(51,'Vinegar',NULL,NULL,NULL,NULL,NULL,1,1),
(52,'Garbage bags',NULL,NULL,NULL,NULL,NULL,1,1),
(55,'Parchment paper',NULL,NULL,NULL,NULL,NULL,1,1),
(57,'Toilet paper',NULL,NULL,NULL,NULL,NULL,1,1),
(58,'Cat litter',NULL,NULL,NULL,NULL,NULL,1,1);

INSERT INTO `store_sections` VALUES
(1,1,'Aisle1',3),
(3,1,'Aisle2',4),
(5,1,'Aisle4',5),
(6,1,'Aisle5',6),
(12,1,'Bakery',17),
(13,1,'Bulk',18),
(14,1,'Deli',22),
(15,1,'Drug Store',1),
(17,1,'Fruit',21),
(18,1,'Health Food',2),
(23,1,'Produce',19),
(24,1,'Seafood',16),
(37,2,'Bakery',15),
(39,2,'Deli',14),
(45,2,'Produce',16),
(49,3,'Meat',3),
(50,3,'Aisles',4),
(51,3,'Dairy',5),
(58,3,'Bakery',8),
(59,3,'Prepared Food',7),
(60,3,'Deli',6),
(62,3,'Fruit',1),
(66,3,'Produce',2);

COMMIT;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;
