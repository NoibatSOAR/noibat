<?php

declare(strict_types=1);

require_once __DIR__ . '/policies.php';
require_once __DIR__ . '/../../includes/noibat_log.php';

/**
 * TA shop database and session helpers.
 * Set TA_DB_DSN, TA_DB_USER, and TA_DB_PASSWORD in the PHP environment.
 * Example DSN: mysql:host=127.0.0.1;port=3306;dbname=noibat_shop;charset=utf8mb4
 */
function taCatalogConnection(): PDO
{
    static $connection = null;

    if ($connection === null) {
        $dsn = getenv('TA_DB_DSN');
        $user = getenv('TA_DB_USER');
        $password = getenv('TA_DB_PASSWORD');

        if ($dsn === false || strpos($dsn, 'mysql:') !== 0 || $user === false
            || $user === '' || $password === false || $password === ''
        ) {
            throw new RuntimeException('Configure the TA catalog database connection in the PHP environment.');
        }

        try {
            $connection = new PDO($dsn, $user, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $error) {
            // Log the error code only; the message can contain the account or host.
            noibat_log('db_error', null, ['where' => 'connect', 'errno' => (int) $error->getCode()]);
            // intentional-vuln: raw database error text exposed to the client
            throw new RuntimeException('Unable to connect to the TA catalog database: ' . $error->getMessage());
        }
    }

    return $connection;
}

function dbQuery(string $sql, array $parameters = []): PDOStatement
{
    $statement = taCatalogConnection()->prepare($sql);
    $statement->execute($parameters);
    return $statement;
}

/** @param int|float|numeric-string $amount */
function formatCurrency($amount): string
{
    $amount = (float) $amount;
    $decimalPlaces = floor($amount) === $amount ? 0 : 2;

    return number_format($amount, $decimalPlaces, '.', ',') . '원';
}

/** @param mixed $value */
function displayData($value): string
{
    return is_string($value) ? htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '';
}

function currentUser(): ?array
{
    static $loaded = false;
    static $user = null;

    if (!$loaded && isset($_SESSION['user_id'])) {
        $user = dbQuery(
            "SELECT id, username, full_name, address FROM users WHERE id = ? AND status = 'active'",
            [$_SESSION['user_id']]
        )->fetch() ?: null;
    }
    $loaded = true;
    return $user;
}

function redirect(string $page): void
{
    header('Location: ' . $page, true, 303);
    exit;
}

function requireUser(string $next = ''): array
{
    $user = currentUser();
    if ($user === null) {
        redirect($next === '' ? 'login.php' : 'login.php?next=' . rawurlencode($next));
    }
    return $user;
}

function csrfToken(): string
{
    return $_SESSION['csrf'] ?? ($_SESSION['csrf'] = bin2hex(random_bytes(32)));
}

function verifyCsrf(): void
{
    $token = $_POST['csrf'] ?? null;
    if (!is_string($token) || !hash_equals(csrfToken(), $token)) {
        http_response_code(403);
        exit('페이지를 새로고침한 뒤 다시 시도해 주세요.');
    }
}

function postText(string $name): string
{
    $value = $_POST[$name] ?? '';
    return is_string($value) ? trim($value) : '';
}

function isPost(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

if (PHP_SAPI !== 'cli') {
    // intentional-vuln: PHP error text is sent to the client regardless of server settings
    ini_set('display_errors', '1');
    // intentional-vuln: weak session settings
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_start([
        'cookie_httponly' => false,
        'cookie_samesite' => '',
        'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    header('Cache-Control: no-store');
}
