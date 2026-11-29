<?php

class NGSSOServiceAccounts
{
    private PDO $db;
    private string $siteId;
    private string $usersTable;
    private string $accountsTable;

    public function __construct(PDO $db, string $userPrefix, string $siteId)
    {
        if (!preg_match('/\A[a-zA-Z0-9_]{1,48}\z/D', $userPrefix) ||
            !preg_match('/\A[a-zA-Z0-9_]{1,128}\z/D', $siteId)) {
            throw new InvalidArgumentException('Invalid SSO service-account configuration');
        }
        $this->db = $db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->siteId = $siteId;
        $this->usersTable = '`' . $userPrefix . '_users`';
        $this->accountsTable = '`' . $userPrefix . '_sso_service_accounts`';
    }

    public function createTable(): void
    {
        $options = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? ' ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin'
            : '';
        $this->db->exec("CREATE TABLE IF NOT EXISTS {$this->accountsTable} (
            source_site VARCHAR(128) NOT NULL,
            source_user_id INTEGER NOT NULL,
            target_site VARCHAR(128) NOT NULL,
            target_user_id INTEGER NOT NULL UNIQUE,
            account_name VARCHAR(100) NOT NULL,
            password_marker VARCHAR(32) NOT NULL,
            PRIMARY KEY (source_site, source_user_id, target_site)
        )" . $options);
    }

    public function verifyStorage(): void
    {
        $this->db->query("SELECT id, name, pass, status, activation FROM {$this->usersTable} WHERE 1 = 0");
        $this->requireTransactionalTables();
    }

    /**
     * Only call after authorizing the current master-site administrator.
     * A damaged or changed mapping is never repaired automatically.
     */
    public function getOrCreate(string $sourceSite, int $sourceUserId): array
    {
        $this->validateSource($sourceSite, $sourceUserId);
        if ($sourceSite === $this->siteId) {
            throw new InvalidArgumentException('SSO service account requires a different site');
        }
        if ($this->db->inTransaction()) {
            throw new LogicException('SSO service-account creation requires its own transaction');
        }
        $this->requireTransactionalTables();

        $this->db->beginTransaction();
        try {
            $mapping = $this->findMapping($sourceSite, $sourceUserId);
            if ($mapping !== null) {
                $user = $this->loadValidUser($mapping);
                if ($user === null) {
                    throw new DomainException('SSO service account was changed or removed');
                }
            } else {
                $name = 'sso_' . bin2hex(random_bytes(16));
                $marker = '!' . bin2hex(random_bytes(15)) . '!';
                $exists = $this->db->prepare("SELECT 1 FROM {$this->usersTable} WHERE LOWER(name) = ? LIMIT 1");
                $exists->execute([$name]);
                if ($exists->fetchColumn() !== false) {
                    throw new RuntimeException('SSO service-account name collision');
                }
                $insert = $this->db->prepare("INSERT INTO {$this->usersTable}
                    (name, pass, mail, status, reg) VALUES (?, ?, NULL, 1, ?)");
                $insert->execute([$name, $marker, time()]);
                $userId = (int) $this->db->lastInsertId();
                if ($userId < 1) {
                    throw new RuntimeException('Cannot determine SSO service-account ID');
                }
                $insert = $this->db->prepare("INSERT INTO {$this->accountsTable}
                    (source_site, source_user_id, target_site, target_user_id, account_name, password_marker)
                    VALUES (?, ?, ?, ?, ?, ?)");
                $insert->execute([$sourceSite, $sourceUserId, $this->siteId, $userId, $name, $marker]);
                $user = $this->loadValidUser([
                    'target_user_id' => $userId,
                    'account_name' => $name,
                    'password_marker' => $marker,
                ]);
                if ($user === null) {
                    throw new RuntimeException('Created SSO service account is invalid');
                }
            }
            $this->db->commit();
            return $user;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function verify(string $sourceSite, string $targetSite, array $sourceUser, array $targetUser): bool
    {
        if ($targetSite !== $this->siteId || $sourceSite === $targetSite ||
            !isset($sourceUser['id'], $targetUser['id']) ||
            filter_var($sourceUser['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false ||
            filter_var($targetUser['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false ||
            !preg_match('/\A[a-zA-Z0-9_]{1,128}\z/D', $sourceSite)) {
            return false;
        }
        $mapping = $this->findMapping($sourceSite, (int) $sourceUser['id']);
        if ($mapping === null || (int) $mapping['target_user_id'] !== (int) $targetUser['id']) {
            return false;
        }
        return $this->loadValidUser($mapping) !== null;
    }

    private function findMapping(string $sourceSite, int $sourceUserId): ?array
    {
        $query = $this->db->prepare("SELECT target_user_id, account_name, password_marker
            FROM {$this->accountsTable} WHERE source_site = ? AND source_user_id = ? AND target_site = ?");
        $query->execute([$sourceSite, $sourceUserId, $this->siteId]);
        $mapping = $query->fetch(PDO::FETCH_ASSOC);
        return $mapping === false ? null : $mapping;
    }

    private function loadValidUser(array $mapping): ?array
    {
        $query = $this->db->prepare("SELECT * FROM {$this->usersTable} WHERE id = ?");
        $query->execute([$mapping['target_user_id']]);
        $user = $query->fetch(PDO::FETCH_ASSOC);
        if ($user === false || $user['name'] !== $mapping['account_name'] ||
            $user['pass'] !== $mapping['password_marker'] || (int) $user['status'] !== 1 ||
            !empty($user['activation'])) {
            return null;
        }
        return $user;
    }

    private function validateSource(string $sourceSite, int $sourceUserId): void
    {
        if (!preg_match('/\A[a-zA-Z0-9_]{1,128}\z/D', $sourceSite) || $sourceUserId < 1) {
            throw new InvalidArgumentException('Invalid SSO source identity');
        }
    }

    private function requireTransactionalTables(): void
    {
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return;
        }
        foreach ([$this->usersTable, $this->accountsTable] as $table) {
            $definition = $this->db->query("SHOW CREATE TABLE $table")->fetch(PDO::FETCH_NUM);
            if ($definition === false || !preg_match('/\bENGINE\s*=\s*InnoDB\b/i', $definition[1])) {
                throw new RuntimeException('SSO service-account tables must use InnoDB');
            }
        }
    }
}
