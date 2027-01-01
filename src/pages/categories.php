<?php
declare(strict_types=1);

require __DIR__ . '/../lookup_crud.php';

lookup_crud_page([
    'table'       => 'categories',
    'page'        => 'categories',
    'nav'         => 'items',
    'title'       => 'Item categories',
    'has_sort'    => true,
    'reorder'     => true,
    'delete_note' => 'Items keep existing but lose this category.',
]);
