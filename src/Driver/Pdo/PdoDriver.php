<?php

declare(strict_types=1);

namespace G\Orm\Driver\Pdo;

use G\Orm\Contract\Driver\ConnectionInterface;
use G\Orm\Contract\Driver\DriverInterface;
use G\Orm\Exception\ConnectionException;
use PDO;
use PDOException;
use SensitiveParameter;

/**
 * PDO-backed driver for MySQL/MariaDB, PostgreSQL, SQL Server and SQLite.
 *
 * Accepts either a ready-made DSN or discrete connection options from which a
 * DSN is built. PDO is configured for real prepared statements and exception
 * error mode by default; callers may override PDO attributes.
 */
final class PdoDriver implements DriverInterface
{
    /**
     * Recognised PDO driver names. MySQL is the default when no driver is
     * given; SQLite takes a file path (or in-memory) DSN shape; SQL Server
     * has its own DSN grammar (Server=/Database=) handled separately.
     */
    private const DRIVER_MYSQL = 'mysql';
    private const DRIVER_PGSQL = 'pgsql';
    private const DRIVER_SQLSRV = 'sqlsrv';
    private const DRIVER_SQLITE = 'sqlite';

    private const SQLITE_IN_MEMORY = ':memory:';

    /** Options every driver accepts. */
    private const COMMON_OPTIONS = ['driver', 'dsn', 'user', 'password', 'options'];

    /**
     * Discrete DSN parts per driver: option => keyword of the DSN. Drivers not
     * listed here fall back to the MySQL-shaped set (PDO itself rejects an
     * unknown driver at connection time).
     *
     * @var array<string, array<string, string>>
     */
    private const DSN_PARTS = [
        self::DRIVER_MYSQL => [
            'host' => 'host',
            'port' => 'port',
            'dbname' => 'dbname',
            'charset' => 'charset',
            'unix_socket' => 'unix_socket',
        ],
        self::DRIVER_PGSQL => [
            'host' => 'host',
            'port' => 'port',
            'dbname' => 'dbname',
            'charset' => 'client_encoding',
            'sslmode' => 'sslmode',
            'sslrootcert' => 'sslrootcert',
            'sslcert' => 'sslcert',
            'sslkey' => 'sslkey',
        ],
        self::DRIVER_SQLSRV => [
            'host' => 'Server',
            'dbname' => 'Database',
            'encrypt' => 'Encrypt',
            'trust_server_certificate' => 'TrustServerCertificate',
        ],
        self::DRIVER_SQLITE => [],
    ];

    /** MySQL has no TLS keyword in its DSN: option => PDO attribute. */
    private const MYSQL_TLS_OPTIONS = [
        'ssl_ca' => 'SSL_CA',
        'ssl_cert' => 'SSL_CERT',
        'ssl_key' => 'SSL_KEY',
    ];
    private const MYSQL_TLS_VERIFY = 'ssl_verify';
    /**
     * Open a connection.
     *
     * Recognised option keys:
     *   - dsn:        a complete PDO DSN (takes precedence over the parts below)
     *   - driver:     pdo driver name (mysql, pgsql, sqlsrv, sqlite); default "mysql"
     *   - host, port, dbname: every driver but sqlite
     *   - charset:    mysql and pgsql
     *   - unix_socket, ssl_ca, ssl_cert, ssl_key, ssl_verify: mysql
     *   - sslmode, sslrootcert, sslcert, sslkey: pgsql
     *   - encrypt, trust_server_certificate: sqlsrv
     *   - path:       database file for sqlite
     *   - user, password
     *   - options:    array<int, mixed> of extra PDO attributes
     *
     * Any other key is refused, so a misspelt or misplaced security option
     * cannot be ignored in silence.
     *
     * @param array<string, mixed> $options
     *
     * @throws ConnectionException
     */
    public function connect(#[SensitiveParameter] array $options): ConnectionInterface
    {
        $dsn = $this->resolveDsn($options);
        $user = isset($options['user']) ? $this->stringOption($options['user']) : null;
        $password = isset($options['password']) ? $this->stringOption($options['password']) : null;

        try {
            $pdo = new PDO($dsn, $user, $password, $this->pdoOptions($options, $dsn));
        } catch (PDOException $exception) {
            throw new ConnectionException(
                'Unable to open the database connection: ' . $exception->getMessage(),
                0,
                $exception
            );
        }

        return new PdoConnection($pdo);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resolveDsn(#[SensitiveParameter] array $options): string
    {
        $dsn = isset($options['dsn']) ? $this->stringOption($options['dsn']) : null;
        $driver = isset($options['driver']) ? $this->stringOption($options['driver']) : self::DRIVER_MYSQL;

        if ($dsn !== null) {
            $driver = strstr($dsn, ':', true) ?: $driver;
            $this->rejectUnknownOptions($options, $driver, []);

            return $dsn;
        }

        $keywords = self::DSN_PARTS[$driver] ?? self::DSN_PARTS[self::DRIVER_MYSQL];

        if ($driver === self::DRIVER_SQLITE) {
            $this->rejectUnknownOptions($options, $driver, ['path']);
            $path = isset($options['path']) ? $this->stringOption($options['path']) : self::SQLITE_IN_MEMORY;

            return self::DRIVER_SQLITE . ':' . $path;
        }

        $this->rejectUnknownOptions($options, $driver, [...array_keys($keywords), 'port']);

        if ($driver === self::DRIVER_SQLSRV && isset($options['host'], $options['port'])) {
            $options['host'] = $this->stringOption($options['host']) . ',' . $this->stringOption($options['port']);
        }

        $parts = [];
        foreach ($keywords as $option => $keyword) {
            if (isset($options[$option])) {
                $parts[] = $keyword . '=' . $this->dsnValue($driver, $option, $options[$option]);
            }
        }

        if ($parts === []) {
            throw new ConnectionException(
                'Cannot build a DSN: provide "dsn" or at least one connection part (host, dbname, ...).'
            );
        }

        return $driver . ':' . implode(';', $parts);
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string>         $parts
     */
    private function rejectUnknownOptions(
        #[SensitiveParameter] array $options,
        string $driver,
        array $parts
    ): void {
        $known = [...self::COMMON_OPTIONS, ...$parts];
        if ($driver === self::DRIVER_MYSQL) {
            $known = [...$known, ...array_keys(self::MYSQL_TLS_OPTIONS), self::MYSQL_TLS_VERIFY];
        }

        $unknown = array_diff(array_keys($options), $known);
        if ($unknown !== []) {
            throw new ConnectionException(sprintf(
                'Unknown connection option(s) for %s: %s. Accepted here: %s.',
                $driver,
                implode(', ', $unknown),
                implode(', ', $known),
            ));
        }
    }

    /**
     * Render one value of a DSN, refusing the characters that would start
     * another keyword.
     */
    private function dsnValue(string $driver, string $option, mixed $value): string
    {
        $value = $this->stringOption($value);

        if (strpbrk($value, ";\0") !== false) {
            throw new ConnectionException(sprintf('The connection option "%s" must not contain ";".', $option));
        }

        // libpq separates its keywords with spaces and reads quoted values.
        return $driver === self::DRIVER_PGSQL && preg_match('/[\s\'\\\\]/', $value) === 1
            ? "'" . addcslashes($value, "'\\") . "'"
            : $value;
    }

    private function stringOption(#[SensitiveParameter] mixed $value): string
    {
        if (!is_scalar($value)) {
            throw new ConnectionException('Connection options must be scalar values.');
        }

        return is_bool($value) ? (string) (int) $value : (string) $value;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<int, mixed>
     */
    private function pdoOptions(#[SensitiveParameter] array $options, string $dsn): array
    {
        $merged = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        if (str_starts_with($dsn, self::DRIVER_MYSQL . ':')) {
            $merged += $this->mysqlOptions($options);
        }

        // Last, so the caller may override any of the above.
        if (isset($options['options']) && is_array($options['options'])) {
            foreach ($options['options'] as $key => $value) {
                if (is_int($key)) {
                    $merged[$key] = $value;
                }
            }
        }

        return $merged;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<int, mixed>
     */
    private function mysqlOptions(#[SensitiveParameter] array $options): array
    {
        $attributes = [];

        // MySQL reports the rows *changed* by an UPDATE, so writing values the
        // row already holds would count 0 and look like a vanished row to the
        // unit of work. FOUND_ROWS makes it report the rows *matched*, as the
        // other engines do.
        $foundRows = $this->mysqlAttribute('FOUND_ROWS');
        if ($foundRows !== null) {
            $attributes[$foundRows] = true;
        }

        $tls = [];
        foreach (self::MYSQL_TLS_OPTIONS as $option => $name) {
            if (isset($options[$option])) {
                $tls[$this->requireMysqlAttribute($name)] = $this->stringOption($options[$option]);
            }
        }

        if (isset($options[self::MYSQL_TLS_VERIFY])) {
            $verify = filter_var($options[self::MYSQL_TLS_VERIFY], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

            // On its own the flag does not turn TLS on: the connection would
            // be opened in clear text.
            if ($verify === null || $tls === []) {
                throw new ConnectionException(
                    'The connection option "ssl_verify" expects a boolean and requires "ssl_ca", '
                    . 'or "ssl_cert" and "ssl_key".'
                );
            }

            $tls[$this->requireMysqlAttribute('SSL_VERIFY_SERVER_CERT')] = $verify;
        }

        return $attributes + $tls;
    }

    private function requireMysqlAttribute(string $name): int
    {
        return $this->mysqlAttribute($name)
            ?? throw new ConnectionException('TLS options require the pdo_mysql extension.');
    }

    /**
     * Value of a MySQL attribute, or null without pdo_mysql. Pdo\Mysql exists
     * from PHP 8.4; the PDO::MYSQL_* constants are deprecated from 8.5.
     */
    private function mysqlAttribute(string $name): ?int
    {
        foreach (['Pdo\Mysql::ATTR_', 'PDO::MYSQL_ATTR_'] as $prefix) {
            if (defined($prefix . $name)) {
                return filter_var(constant($prefix . $name), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
            }
        }

        return null;
    }
}
