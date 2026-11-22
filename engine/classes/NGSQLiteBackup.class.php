<?php

class NGSQLiteBackup
{
    public const RETENTION_DAYS = ['never' => 0, 'week' => 7, 'month' => 30, 'halfyear' => 180, 'year' => 365];

    private $databasePath;
    private $directory;
    private $namePrefix;

    public function __construct(NGPDO $db, string $databasePath, string $directory)
    {
        if ($db->getDbType() !== 'sqlite') {
            throw new InvalidArgumentException('SQLite connection required');
        }
        $databasePath = realpath($databasePath);
        $directory = realpath($directory);
        if ($databasePath === false || !is_file($databasePath) || $directory === false || !is_dir($directory)) {
            throw new RuntimeException('SQLite database or backup directory does not exist');
        }
        $databaseList = $db->getDriver()->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC);
        $main = array_values(array_filter($databaseList, static function ($row) {
            return $row['name'] === 'main';
        }));
        if (count($main) !== 1 || realpath($main[0]['file']) !== $databasePath) {
            throw new RuntimeException('SQLite connection does not match the database path');
        }
        $this->databasePath = $databasePath;
        $this->directory = $directory;
        $this->namePrefix = 'sqlite_' . substr(hash('sha256', $databasePath), 0, 16) . '_';
    }

    public function create(): string
    {
        if (!class_exists('SQLite3') || !method_exists('SQLite3', 'backup')) {
            throw new RuntimeException('The PHP SQLite3 extension with backup support is required');
        }
        $name = $this->namePrefix . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.sqlite';
        $finalPath = $this->directory . DIRECTORY_SEPARATOR . $name;
        $path = $finalPath . '.tmp';
        $previousMask = umask(0077);
        try {
            $file = fopen($path, 'x+b');
        } finally {
            umask($previousMask);
        }
        if ($file === false) {
            throw new RuntimeException('Cannot create SQLite backup file');
        }
        fclose($file);
        try {
            $source = new SQLite3($this->databasePath, SQLITE3_OPEN_READONLY);
            $source->enableExceptions(true);
            try {
                $destination = new SQLite3($path, SQLITE3_OPEN_READWRITE);
                $destination->enableExceptions(true);
                try {
                    $destination->busyTimeout(5000);
                    if (!$source->backup($destination)) {
                        throw new RuntimeException('SQLite backup failed');
                    }
                } finally {
                    $destination->close();
                }
            } finally {
                $source->close();
            }
            $copy = new PDO('sqlite:' . $path);
            try {
                $result = $copy->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
            } finally {
                $copy = null;
            }
            if ($result !== ['ok']) {
                throw new RuntimeException('The SQLite backup failed its integrity check');
            }
            if (file_exists($finalPath) || is_link($finalPath) || !rename($path, $finalPath)) {
                throw new RuntimeException('Cannot publish SQLite backup');
            }
        } catch (Throwable $e) {
            if (!unlink($path)) {
                error_log('Unable to remove incomplete SQLite backup: ' . $path);
            }
            throw $e;
        }
        return $name;
    }

    public function list(): array
    {
        $files = [];
        $entries = scandir($this->directory);
        if ($entries === false) {
            throw new RuntimeException('Cannot list SQLite backups');
        }
        foreach ($entries as $name) {
            if (!$this->validName($name)) {
                continue;
            }
            $path = $this->directory . DIRECTORY_SEPARATOR . $name;
            if (is_file($path) && !is_link($path)) {
                $files[] = $name;
            }
        }
        rsort($files);
        return $files;
    }

    public function prune(string $retention, string $protectedName): void
    {
        if (!array_key_exists($retention, self::RETENTION_DAYS) || !$this->validName($protectedName)) {
            throw new InvalidArgumentException('Invalid SQLite backup retention or protected backup name');
        }
        $days = self::RETENTION_DAYS[$retention];
        if ($days === 0) {
            return;
        }
        $cutoff = time() - $days * 86400;
        foreach ($this->list() as $name) {
            if ($name === $protectedName) {
                continue;
            }
            $date = substr($name, strlen($this->namePrefix), 15);
            $created = DateTimeImmutable::createFromFormat('!Ymd_His', $date, new DateTimeZone('UTC'));
            if ($created === false || $created->format('Ymd_His') !== $date) {
                throw new RuntimeException('Invalid date in SQLite backup name: ' . $name);
            }
            if ($created->getTimestamp() < $cutoff &&
                !unlink($this->directory . DIRECTORY_SEPARATOR . $name)) {
                throw new RuntimeException('Cannot delete expired SQLite backup: ' . $name);
            }
        }
    }

    public function restore(string $name): void
    {
        if (!$this->validName($name)) {
            throw new InvalidArgumentException('Invalid SQLite backup name');
        }
        $path = $this->directory . DIRECTORY_SEPARATOR . $name;
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('SQLite backup not found');
        }
        if (!class_exists('SQLite3') || !method_exists('SQLite3', 'backup')) {
            throw new RuntimeException('The PHP SQLite3 extension with backup support is required for restoration');
        }
        $source = new SQLite3($path, SQLITE3_OPEN_READONLY);
        $source->enableExceptions(true);
        try {
            $result = $source->query('PRAGMA integrity_check');
            $rows = [];
            while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
                $rows[] = $row[0];
            }
            $result->finalize();
            if ($rows !== ['ok']) {
                throw new RuntimeException('The SQLite backup failed its integrity check');
            }
            $destination = new SQLite3($this->databasePath, SQLITE3_OPEN_READWRITE);
            $destination->enableExceptions(true);
            try {
                $destination->busyTimeout(5000);
                if (!$source->backup($destination)) {
                    throw new RuntimeException('SQLite restoration failed');
                }
            } finally {
                $destination->close();
            }
        } finally {
            $source->close();
        }
    }

    private function validName(string $name): bool
    {
        return (bool) preg_match('/^' . preg_quote($this->namePrefix, '/') . '\d{8}_\d{6}_[a-f0-9]{16}\.sqlite$/D', $name);
    }
}
