<?php
declare(strict_types=1);

const CONNECTION_FILE_MAGIC = "GROCDB\x01";
const CONNECTION_FILE_ITERATIONS = 600000;
const CONNECTION_FILE_MAX_BYTES = 4096;

function connection_file_validate(array $details): array
{
    foreach (['db_name', 'db_host', 'db_user', 'db_pass'] as $key) {
        if (!isset($details[$key]) || !is_string($details[$key])) {
            throw new DomainException('Invalid database connection in the file.');
        }
    }
    $name = $details['db_name'];
    $host = $details['db_host'];
    $user = $details['db_user'];
    $pass = $details['db_pass'];
    $port = db_optional_port($details['db_port'] ?? null);
    if ($name === '' || strlen($name) > 64 || preg_match('/[;=\x00-\x1f\x7f]/', $name)
        || $host === '' || strlen($host) > 255 || preg_match('/[;=\x00-\x20\x7f]/', $host)
        || $user === '' || strlen($user) > 64 || preg_match('/[\x00-\x1f\x7f]/', $user)
        || strlen($pass) > 255 || $port === null) {
        throw new DomainException('Invalid database connection in the file.');
    }
    return ['db_name' => $name, 'db_host' => $host, 'db_user' => $user, 'db_pass' => $pass, 'db_port' => $port];
}

function connection_file_effective(array $row, ?PDO $target = null): array
{
    $cfg = config();
    $host = $row['db_host'] ?: $cfg['db_host'];
    $port = $row['db_port'] ?? $cfg['db_port'];
    if ($target !== null && $row['db_port'] === null && strtolower($host) === 'localhost'
        && str_contains(strtolower((string)$target->getAttribute(PDO::ATTR_CONNECTION_STATUS)), 'unix socket')) {
        $port = (int)$target->query('SELECT @@port')->fetchColumn();
    }
    return connection_file_validate([
        'db_name' => $row['db_name'],
        'db_host' => $host,
        'db_user' => $row['db_user'] ?: $cfg['db_user'],
        'db_pass' => $row['db_pass'] ?? $cfg['db_pass'],
        'db_port' => $port,
    ]);
}

function connection_file_assert_exportable(array $row): PDO
{
    if ($row['db_name'] === '') {
        throw new DomainException('No database is connected.');
    }
    $target = registered_database_connection($row);
    if (database_protected($target)) {
        throw new DomainException('This database is protected.');
    }
    foreach (registered_database_rows($target) as $related) {
        if ($related['database_state'] !== 'ready') {
            throw new DomainException('This database is unavailable pending administrator recovery.');
        }
    }
    return $target;
}

function connection_file_key(string $password, string $salt): string
{
    if (!extension_loaded('openssl')) {
        throw new RuntimeException('Encrypted connection files require the PHP OpenSSL extension.');
    }
    if ($password === '') {
        throw new DomainException('A file password is required.');
    }
    return hash_pbkdf2('sha256', $password, $salt, CONNECTION_FILE_ITERATIONS, 32, true);
}

function connection_file_encode(array $details, string $password): string
{
    $details = connection_file_validate($details);
    $plain = '';
    foreach (['db_name', 'db_host', 'db_user', 'db_pass'] as $key) {
        $plain .= pack('n', strlen($details[$key])) . $details[$key];
    }
    $plain .= pack('n', $details['db_port']);
    $salt = random_bytes(16);
    $nonce = random_bytes(12);
    $header = CONNECTION_FILE_MAGIC . $salt . $nonce;
    $tag = '';
    $encrypted = openssl_encrypt($plain, 'aes-256-gcm', connection_file_key($password, $salt),
        OPENSSL_RAW_DATA, $nonce, $tag, $header, 16);
    if ($encrypted === false || strlen($tag) !== 16) {
        throw new RuntimeException('Could not encrypt the connection file.');
    }
    return $header . $tag . $encrypted;
}

function connection_file_decode(string $file, string $password): array
{
    $headerLength = strlen(CONNECTION_FILE_MAGIC) + 28;
    if (strlen($file) < $headerLength + 16 + 10 || strlen($file) > CONNECTION_FILE_MAX_BYTES
        || !str_starts_with($file, CONNECTION_FILE_MAGIC)) {
        throw new DomainException('Invalid or unsupported connection file.');
    }
    $header = substr($file, 0, $headerLength);
    $salt = substr($file, strlen(CONNECTION_FILE_MAGIC), 16);
    $nonce = substr($file, strlen(CONNECTION_FILE_MAGIC) + 16, 12);
    $tag = substr($file, $headerLength, 16);
    $plain = openssl_decrypt(substr($file, $headerLength + 16), 'aes-256-gcm',
        connection_file_key($password, $salt), OPENSSL_RAW_DATA, $nonce, $tag, $header);
    if ($plain === false) {
        throw new DomainException('The connection file is invalid or its password is incorrect.');
    }
    $offset = 0;
    $fields = [];
    foreach (['db_name', 'db_host', 'db_user', 'db_pass'] as $key) {
        if (strlen($plain) - $offset < 2) {
            throw new DomainException('Invalid connection file contents.');
        }
        $length = unpack('n', substr($plain, $offset, 2))[1];
        $offset += 2;
        if (strlen($plain) - $offset < $length) {
            throw new DomainException('Invalid connection file contents.');
        }
        $fields[$key] = substr($plain, $offset, $length);
        $offset += $length;
    }
    if (strlen($plain) - $offset !== 2) {
        throw new DomainException('Invalid connection file contents.');
    }
    $fields['db_port'] = unpack('n', substr($plain, $offset, 2))[1];
    return connection_file_validate($fields);
}

function connection_file_upload(array $upload, string $password): array
{
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !isset($upload['tmp_name'], $upload['size'])
        || !is_string($upload['tmp_name']) || !is_int($upload['size']) || $upload['size'] > CONNECTION_FILE_MAX_BYTES
        || !is_uploaded_file($upload['tmp_name'])) {
        throw new DomainException('Choose a valid connection file (maximum 4 KB).');
    }
    $file = file_get_contents($upload['tmp_name'], false, null, 0, CONNECTION_FILE_MAX_BYTES + 1);
    if ($file === false || strlen($file) > CONNECTION_FILE_MAX_BYTES) {
        throw new DomainException('Could not read the connection file.');
    }
    return connection_file_decode($file, $password);
}

function connection_file_download(string $file): never
{
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="grocery-connection.gdb"');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . strlen($file));
    echo $file;
    exit;
}
