<?php
declare(strict_types=1);

/** Quote database object names obtained from server metadata. */
function admin_quote_identifier(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

function admin_database_objects(PDO $db): array
{
    return [
        'tables' => $db->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM),
        'routines' => db_all($db, 'SELECT ROUTINE_NAME, ROUTINE_TYPE FROM information_schema.ROUTINES
            WHERE ROUTINE_SCHEMA = DATABASE()'),
        'events' => db_all($db, 'SELECT EVENT_NAME FROM information_schema.EVENTS
            WHERE EVENT_SCHEMA = DATABASE()'),
    ];
}

function admin_database_empty(PDO $db): bool
{
    return !array_filter(admin_database_objects($db));
}
