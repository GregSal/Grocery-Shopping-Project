<?php
declare(strict_types=1);

require __DIR__ . '/../lookup_crud.php';

lookup_crud_page([
    'table'       => 'meal_tags',
    'page'        => 'tags',
    'nav'         => 'recipes',
    'title'       => 'Meal tags',
    'has_sort'    => true,
    'has_description' => true,
    'delete_note' => 'The tag is removed from all recipes.',
]);
