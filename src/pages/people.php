<?php
declare(strict_types=1);

require __DIR__ . '/../lookup_crud.php';

lookup_crud_page([
    'table'       => 'people',
    'page'        => 'people',
    'nav'         => '',
    'title'       => 'People',
    'has_sort'    => false,
    'delete_note' => 'Cook assignments for this person are removed.',
]);
