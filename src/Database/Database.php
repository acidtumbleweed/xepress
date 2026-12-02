<?php

namespace Xepress\Database;

use PDO;

/**
 * A thin PDO wrapper. SQL stays portable so MySQL can be added later by passing a different DSN.
 */
final class Database
{
    private PDO $pdo;

    public function __construct(string $dsn, ?string $user = null, ?string $password = null)
    {
        $this->pdo = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        if ($this->Driver() === 'sqlite')
        {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
            $this->pdo->exec('PRAGMA journal_mode = WAL');
            $this->pdo->exec('PRAGMA busy_timeout = 5000');
        }
    }

    public static function Sqlite(string $file): self
    {
        return new self('sqlite:' . $file);
    }

    public function Driver(): string
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    /** @return array<int, array<string, mixed>> */
    public function All(string $sql, array $params = []): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return $statement->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function One(string $sql, array $params = []): ?array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch();
        return $row === false ? null : $row;
    }

    public function Value(string $sql, array $params = []): mixed
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        $value = $statement->fetchColumn();
        return $value === false ? null : $value;
    }

    /** Runs a statement and returns the number of affected rows. */
    public function Run(string $sql, array $params = []): int
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return $statement->rowCount();
    }

    public function Insert(string $sql, array $params = []): int
    {
        $this->Run($sql, $params);
        return (int)$this->pdo->lastInsertId();
    }

    public function Transaction(callable $work): mixed
    {
        $this->pdo->beginTransaction();
        try
        {
            $result = $work($this);
            $this->pdo->commit();
            return $result;
        }
        catch (\Throwable $e)
        {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function Pdo(): PDO
    {
        return $this->pdo;
    }
}
