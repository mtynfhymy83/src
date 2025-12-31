<?php

namespace App\Database;

use Dotenv\Dotenv;
use PDO;
use PDOException;

class Connection {
    protected static $pdo = null;
    protected static $instance = null;

    private function __construct() {
        // Private constructor to prevent direct instantiation
    }

    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function getPdo() {
        if (self::$pdo === null) {
            try {
                $this->connect();
            } catch (\PDOException $e) {
                // Re-throw the exception so caller can handle it
                throw $e;
            } catch (\Exception $e) {
                // Convert any other exception to PDOException for consistency
                throw new \PDOException('Database connection failed: ' . $e->getMessage(), 0, $e);
            }
        }
        
        // Double check - if still null after connect(), something is wrong
        if (self::$pdo === null) {
            throw new \PDOException('Database connection failed: PDO instance is null after connection attempt');
        }
        
        return self::$pdo;
    }

    private function connect() {
        // Load environment variables if .env file exists
        $envPath = __DIR__ . '/../..';
        if (file_exists($envPath . '/.env')) {
            $dotenv = Dotenv::createImmutable($envPath);
            $dotenv->load();
        }

        // Read database connection parameters from environment variables
        $type = strtolower($_ENV['DB_TYPE'] ?? 'mysql');
        $database = $_ENV['DB_NAME'] ?? null;
        $host = $_ENV['DB_HOST'] ?? null;
        $port = $_ENV['DB_PORT'] ?? null;
        $charset = $_ENV['DB_CHARSET'] ?? 'utf8mb4';
        $username = $_ENV['DB_USERNAME'] ?? null;
        $password = $_ENV['DB_PASSWORD'] ?? null;
        $timeout = (int)($_ENV['DB_TIMEOUT'] ?? 5);
        
        // بررسی وجود متغیرهای ضروری
        if ($database === null || $host === null || $username === null) {
            throw new PDOException('Database configuration is incomplete. Please check your .env file for DB_NAME, DB_HOST, and DB_USERNAME.');
        }

        // Optimized PDO options for better performance
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_PERSISTENT => true, // Enable connection pooling
            PDO::ATTR_TIMEOUT => $timeout,
        ];

        if ($type === 'mysql') {
            $options[PDO::MYSQL_ATTR_INIT_COMMAND] = "SET NAMES $charset COLLATE {$charset}_unicode_ci";
        }

        $driverExtensions = [
            'mysql' => 'pdo_mysql',
            'pgsql' => 'pdo_pgsql',
            'sqlite' => 'pdo_sqlite'
        ];

        if (isset($driverExtensions[$type]) && !extension_loaded($driverExtensions[$type])) {
            throw new PDOException(
                "Database driver '{$type}' requires the PHP extension '{$driverExtensions[$type]}'. Please enable or install it.",
                0
            );
        }

        try {
            switch ($type) {
                case 'pgsql':
                    $pgCharset = strtoupper($charset === 'utf8mb4' ? 'utf8' : $charset);
                    $dsn = 'pgsql:host=' . $host;
                    if ($port) {
                        $dsn .= ';port=' . $port;
                    }
                    $dsn .= ';dbname=' . $database;
                    if ($charset) {
                        $dsn .= ";options='--client_encoding=" . $pgCharset . "'";
                    }
                    break;
                case 'sqlite':
                    $dsn = 'sqlite:' . $database;
                    break;
                case 'mysql':
                default:
                    $dsn = 'mysql:host=' . $host;
                    if ($port) {
                        $dsn .= ';port=' . $port;
                    }
                    $dsn .= ';dbname=' . $database;
                    if ($charset) {
                        $dsn .= ';charset=' . $charset;
                    }
                    break;
            }

            self::$pdo = new PDO($dsn, $username, $password, $options);
        } catch (PDOException $e) {
            throw new PDOException('Database connection failed: ' . $e->getMessage(), (int)$e->getCode(), $e);
        }
    }

    // Prevent cloning
    private function __clone() {}

    // Prevent unserialization
    public function __wakeup() {}
}
