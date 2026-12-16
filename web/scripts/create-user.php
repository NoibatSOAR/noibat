<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../public/includes/config.php';

if ($argc !== 3 || !preg_match('/^[a-zA-Z0-9_.-]{1,50}$/D', $argv[1])
    || strlen($argv[2]) > 100 || !filter_var($argv[2], FILTER_VALIDATE_EMAIL)
) {
    fwrite(STDERR, "Usage: supply a username and email address, then pass the password on stdin.\n");
    exit(2);
}

$password = rtrim((string) fgets(STDIN, 74), "\r\n");
if (strlen($password) < 12 || strlen($password) > 72) {
    fwrite(STDERR, "Choose a password of 12 to 72 bytes.\n");
    exit(2);
}

try {
    dbQuery(
        'INSERT INTO users (username, email, password) VALUES (?, ?, ?)',
        [$argv[1], $argv[2], password_hash($password, PASSWORD_DEFAULT)]
    );
} catch (PDOException $error) {
    if ($error->getCode() !== '23000') {
        throw $error;
    }
    fwrite(STDERR, "That username or email is already in use.\n");
    exit(1);
}

echo "User created.\n";
