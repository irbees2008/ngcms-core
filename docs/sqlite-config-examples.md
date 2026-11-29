# SQLite Configuration Examples

> These configuration examples are historical and do not match the current
> installer (`dbtype = sqlite`, `dbpath`); see [SQLite integration](./sqlite-integration.md).

## Example 1: SQLite Configuration in config.php

```php
<?php
$config = array (
  // Database Configuration
  'dbtype' => 'pdo',
  'db_driver' => 'sqlite',  // 'sqlite' or 'mysql'
  
  // For SQLite
  'dbpath' => __DIR__ . '/database.sqlite',  // Absolute path
  
  // Common settings
  'prefix' => 'ng',
  
  // ... rest of configuration ...
);
?>
```

## Example 2: MySQL Configuration in config.php

```php
<?php
$config = array (
  // Database Configuration
  'dbtype' => 'pdo',
  'db_driver' => 'mysql',  // 'sqlite' or 'mysql'
  
  // For MySQL
  'dbhost' => 'localhost',
  'dbname' => 'ngcms_db',
  'dbuser' => 'root',
  'dbpasswd' => 'password',
  
  // Common settings
  'prefix' => 'ng',
  
  // ... rest of configuration ...
);
?>
```

## Example 3: Using both configurations with environment variable

```php
<?php
// Determine database type from environment or config
$dbType = getenv('DB_TYPE') ?: 'mysql';

if ($dbType === 'sqlite') {
    $config = array (
        'dbtype' => 'pdo',
        'db_driver' => 'sqlite',
        'dbpath' => dirname(__FILE__) . '/../data/database.sqlite',
        'prefix' => 'ng',
    );
} else {
    $config = array (
        'dbtype' => 'pdo',
        'db_driver' => 'mysql',
        'dbhost' => 'localhost',
        'dbname' => 'ngcms_db',
        'dbuser' => 'root',
        'dbpasswd' => '',
        'prefix' => 'ng',
    );
}
?>
```

## Directory Structure for SQLite

```
project_root/
├── engine/
│   ├── conf/
│   │   ├── config.php
│   │   └── database.sqlite       # Option 1: Store with config
│   └── classes/
├── data/
│   ├── database.sqlite           # Option 2: Store in separate data folder
│   ├── .htaccess                 # Protect from web access
│   └── backups/
│       ├── database.sqlite.2025-01-15
│       └── database.sqlite.2025-01-16
└── uploads/
```

## Security Configuration

### .htaccess for data folder protection

```apache
# Deny direct access to database files
<FilesMatch "\.(sqlite|sqlite3|db|db-wal|db-shm)$">
    <IfModule mod_authz_core.c>
        Require all denied
    </IfModule>
    <IfModule !mod_authz_core.c>
        Deny from all
    </IfModule>
</FilesMatch>

# Disable script execution in this directory
<FilesMatch "\.php$">
    <IfModule mod_authz_core.c>
        Require all denied
    </IfModule>
    <IfModule !mod_authz_core.c>
        Deny from all
    </IfModule>
</FilesMatch>
```

### File permissions

```bash
# SQLite database file should not be executable
chmod 640 data/database.sqlite
chmod 750 data/

# Alternative: readable/writable by web server only
chmod 600 data/database.sqlite
chmod 700 data/
```

## Backup and Restore Examples

Use SQLite's Online Backup API or the `sqlite3` `.backup` command as described
in [SQLite integration](./sqlite-integration.md#резервное-копирование). Copying
only the main database file can lose changes stored in the WAL. Never overwrite
an active database when restoring a backup.

## Performance Tuning for SQLite

```php
// After PDO connection is established
$pdo->exec('PRAGMA journal_mode = WAL');        // Write-Ahead Logging for better concurrency
$pdo->exec('PRAGMA synchronous = NORMAL');      // Balanced speed vs safety
$pdo->exec('PRAGMA cache_size = 10000');        // Increase page cache
$pdo->exec('PRAGMA temp_store = MEMORY');       // Use RAM for temp storage
$pdo->exec('PRAGMA mmap_size = 30000000');      // Memory-mapped I/O (30MB)
$pdo->exec('PRAGMA foreign_keys = ON');         // Enable foreign key constraints
```

## Maintenance for SQLite

```php
// Optimize database (run periodically)
$pdo->exec('VACUUM');                           // Reclaim unused space
$pdo->exec('ANALYZE');                          // Update query optimizer statistics
$pdo->exec('REINDEX');                          // Rebuild all indexes

// Check integrity
$result = $pdo->query('PRAGMA integrity_check');
$rows = $result->fetchAll();
if ($rows[0]['integrity_check'] === 'ok') {
    echo "Database is healthy\n";
} else {
    echo "Database corruption detected!\n";
}
```

## Migration Script: MySQL to SQLite

```php
<?php
/**
 * Migrate from MySQL to SQLite
 */

require_once 'engine/core.php';

// Source: MySQL
$mysqlConn = new NGPDO([
    'dbtype' => 'mysql',
    'host' => 'localhost',
    'db' => 'old_database',
    'user' => 'root',
    'pass' => ''
]);

// Target: SQLite
$sqliteConn = new NGPDO([
    'dbtype' => 'sqlite',
    'dbpath' => __DIR__ . '/database.sqlite'
]);

// Get all tables from MySQL
$tables = $mysqlConn->query("SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE()");

foreach ($tables as $table) {
    $tableName = $table['TABLE_NAME'];
    
    // Get table structure
    $structure = $mysqlConn->query("DESCRIBE `$tableName`");
    
    // Get table data
    $data = $mysqlConn->query("SELECT * FROM `$tableName`");
    
    // Create table in SQLite (adapt SQL syntax)
    $createSQL = $mysqlConn->query("SHOW CREATE TABLE `$tableName`")[0]['Create Table'];
    $createSQL = adaptSQLForSQLite($createSQL);
    $sqliteConn->query($createSQL);
    
    // Insert data
    foreach ($data as $row) {
        $columns = implode(', ', array_keys($row));
        $values = implode(', ', array_map(function($v) {
            return $v === null ? 'NULL' : "'" . addslashes($v) . "'";
        }, array_values($row)));
        
        $insertSQL = "INSERT INTO `$tableName` ($columns) VALUES ($values)";
        $sqliteConn->query($insertSQL);
    }
}

echo "Migration completed!\n";

function adaptSQLForSQLite($sql) {
    // Remove MySQL specific syntax
    $sql = str_replace('`', '"', $sql);
    $sql = preg_replace('/\s+USING BTREE/i', '', $sql);
    $sql = preg_replace('/\s+ENGINE\s*=\s*\w+/i', '', $sql);
    $sql = preg_replace('/\s+DEFAULT CHARSET[^;]*/i', '', $sql);
    $sql = preg_replace('/(INT|BIGINT)\s+UNSIGNED/i', '$1', $sql);
    $sql = str_ireplace('AUTO_INCREMENT', 'AUTOINCREMENT', $sql);
    return $sql;
}
?>
```

## Troubleshooting

### Problem: "database is locked"
**Solution:** Use WAL mode and increase timeout
```php
$pdo->setAttribute(PDO::ATTR_TIMEOUT, 5000);  // 5 second timeout
$pdo->exec('PRAGMA journal_mode = WAL');      // Better concurrency
```

### Problem: Slow queries with large datasets
**Solution:** Add indexes and optimize
```php
$pdo->exec('CREATE INDEX idx_name ON table_name(column_name)');
$pdo->exec('ANALYZE');
```

### Problem: File size growing too large
**Solution:** Use VACUUM to reclaim space
```php
$pdo->exec('VACUUM');
```
