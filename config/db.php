<?php
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/**
 * Generates or returns the active session CSRF token.
 */
function generateCsrfToken(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Renders a hidden HTML input containing the active CSRF token.
 */
function csrfField(): string
{
    $token = htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8');
    return '<input type="hidden" name="csrf_token" value="' . $token . '">';
}

/**
 * Constant-time validation of a submitted CSRF token.
 */
function verifyCsrfToken(?string $token): bool
{
    $expected = $_SESSION['csrf_token'] ?? '';
    return is_string($token) && $token !== '' && is_string($expected) && $expected !== ''
        && hash_equals($expected, $token);
}

// Read key=value pairs from local .env file
$envPath = __DIR__ . '/../.env';
if (file_exists($envPath)) {
    foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
        [$key, $val] = explode('=', $line, 2);
        $_ENV[trim($key)] = trim($val, " \t\n\r\0\x0B\"'");
    }
}

$host    = $_ENV['DB_HOST'] ?? 'localhost';
$port    = $_ENV['DB_PORT'] ?? '5432';
$dbname  = $_ENV['DB_NAME'] ?? 'neondb';
$user    = $_ENV['DB_USER'] ?? 'neondb_owner';
$pass    = $_ENV['DB_PASS'] ?? '';
$sslmode = $_ENV['DB_SSLMODE'] ?? 'require';

// Extract the Endpoint ID (the 'ep-...' part before the first dot in DB_HOST)
$endpointId = explode('.', $host)[0];

// Pass options=endpoint=<endpointId> so XAMPP's libpq works with Neon
$dsn = "pgsql:host=$host;port=$port;dbname=$dbname;sslmode=$sslmode;options=endpoint=$endpointId";

try {
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
} catch (PDOException $e) {
    error_log('Database connection failed: ' . $e->getMessage());
    http_response_code(500);
    die('A database error occurred. Please try again later.');
}

// LOAN DURATION TOGGLE
define('LOAN_DURATION_INTERVAL', '14 days');

/**
 * Forcefully and automatically returns any Issued loans past their due timestamp,
 * revokes member access, and increments available_copies in books.
 */
function syncExpiredLoansAutoReturn(PDO $pdo): void
{
    try {
        $pdo->beginTransaction();

        $sql = "
            WITH expired_loans AS (
                UPDATE borrowings
                SET loan_status = 'Returned',
                    return_date = CURRENT_DATE
                WHERE loan_status = 'Issued'
                  AND return_date IS NULL
                  AND due_date <= CURRENT_TIMESTAMP
                RETURNING book_id
            ),
            copy_increments AS (
                SELECT book_id, COUNT(*)::int AS returned_count
                FROM expired_loans
                GROUP BY book_id
            )
            UPDATE books b
            SET available_copies = LEAST(b.total_copies, b.available_copies + ci.returned_count)
            FROM copy_increments ci
            WHERE b.book_id = ci.book_id
        ";

        $pdo->exec($sql);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}

syncExpiredLoansAutoReturn($pdo);

?>