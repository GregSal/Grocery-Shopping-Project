<?php
/**
 * Configuration loader.
 *
 * Defaults below are for local LAMPP development. Create a `config.local.php`
 * in the project root (gitignored) returning an array to override any key —
 * on IONOS that file carries the production DB credentials.
 */

declare(strict_types=1);

date_default_timezone_set('America/Toronto');

function config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }

    $defaults = [
        // Connection used for the auth DB and (by default) template and
        // account DBs.
        'db_host' => '127.0.0.1',
        'db_port' => 3306,
        'db_user' => 'root',
        'db_pass' => '',

        'auth_db'     => 'grocery_auth',
        'template_db' => 'grocery_template',

        // Null values inherit the corresponding default connection setting.
        'template_db_host' => null,
        'template_db_user' => null,
        'template_db_pass' => null,

        // Prefix used when naming new per-account databases (auto mode).
        'account_db_prefix' => 'grocery_acct_',

        // 'auto'   => provisioning may CREATE DATABASE itself (local LAMPP).
        // 'attach' => choose a reserved empty database or enter connection
        //             details for a pre-created or existing database.
        'provision_mode' => 'auto',

        // Base URL path where public/ is served (Apache Alias locally).
        'base_url' => '/grocery',

        'session_name' => 'grocerysid',
        'admin_username' => '',
        'admin_password_hash' => '',
        'admin_session_name' => 'groceryadminsid',
    ];

    $localFile = dirname(__DIR__) . '/config.local.php';
    $local = is_file($localFile) ? require $localFile : [];

    $config = array_merge($defaults, is_array($local) ? $local : []);
    return $config;
}
