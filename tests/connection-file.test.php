<?php
declare(strict_types=1);

function config(): array
{
    return ['db_host' => '127.0.0.1', 'db_port' => 3307, 'db_user' => 'fixture', 'db_pass' => 'default secret'];
}
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/connection_file.php';

function check_file(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function reject_file(callable $operation): void
{
    try {
        $operation();
    } catch (DomainException $ex) {
        return;
    }
    throw new RuntimeException('Invalid connection file must be rejected.');
}

$details = connection_file_effective(['db_name' => 'household', 'db_host' => null, 'db_port' => null,
    'db_user' => null, 'db_pass' => null]);
check_file($details === ['db_name' => 'household', 'db_host' => '127.0.0.1', 'db_user' => 'fixture',
    'db_pass' => 'default secret', 'db_port' => 3307], 'Defaults must resolve to effective connection settings.');
$password = str_repeat('secret', 30);
$file = connection_file_encode($details, $password);
check_file(!str_contains($file, $details['db_pass']) && !str_contains($file, $details['db_user']),
    'Encrypted files must not expose connection details.');
check_file(connection_file_decode($file, $password) === $details, 'Round-trip must preserve all settings.');
check_file(connection_file_encode($details, $password) !== $file, 'Each export must use fresh randomness.');
reject_file(static fn() => connection_file_decode($file, 'wrong'));
reject_file(static fn() => connection_file_decode(substr($file, 0, -1), $password));
reject_file(static fn() => connection_file_decode($file . str_repeat('x', CONNECTION_FILE_MAX_BYTES), $password));
$tampered = $file;
$tampered[strlen($tampered) - 1] = chr(ord($tampered[strlen($tampered) - 1]) ^ 1);
reject_file(static fn() => connection_file_decode($tampered, $password));
$unsupported = $file;
$unsupported[6] = "\x02";
reject_file(static fn() => connection_file_decode($unsupported, $password));
reject_file(static fn() => connection_file_encode($details, ''));
reject_file(static fn() => connection_file_encode(array_replace($details, ['db_port' => 0]), $password));
reject_file(static fn() => connection_file_encode(array_replace($details, ['db_host' => 'server;dbname=auth']), $password));
$emptyPassword = array_replace($details, ['db_pass' => '']);
check_file(connection_file_decode(connection_file_encode($emptyPassword, 'x'), 'x') === $emptyPassword,
    'An explicit empty database password must survive export and import.');
echo "Connection file tests passed.\n";
