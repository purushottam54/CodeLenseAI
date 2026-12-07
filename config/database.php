<?php
/**
 * Database Configuration
 * PDO singleton with utf8mb4, exception mode, and persistent connections.
 */

class Database
{
    private static ?PDO $instance = null;

    // Connection credentials — override in secrets.php for production
    private const HOST = '127.0.0.1';
    private const PORT = 3306;
    private const NAME = 'codelens_ai';
    private const USER = 'root';
    private const PASS = '';
    private const CHARSET = 'utf8mb4';

    /**
     * Get the shared PDO instance (lazy singleton).
     */
    public static function connect(): PDO
    {
        if (self::$instance === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                self::HOST,
                self::PORT,
                self::NAME,
                self::CHARSET
            );

            self::$instance = new PDO($dsn, self::USER, self::PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_PERSISTENT         => true,
            ]);
        }

        return self::$instance;
    }

    /** Prevent cloning */
    private function __clone() {}

    /** Prevent unserialization */
    public function __wakeup()
    {
        throw new \Exception('Cannot unserialize singleton');
    }
}
