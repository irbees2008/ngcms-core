<?php

/**
 * Storage only: callers must authorize the source user and exact target host,
 * verify the target's browser state, and revalidate the session on each request.
 */
class NGSSOStore
{
    private PDO $db;
    private string $sessionsTable;
    private string $ticketsTable;
    private string $bindingsTable;

    public function __construct(PDO $db, string $prefix)
    {
        if (!preg_match('/\A[a-zA-Z0-9_]{1,48}\z/D', $prefix)) {
            throw new InvalidArgumentException('Invalid SSO table prefix');
        }
        $this->db = $db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->sessionsTable = '`' . $prefix . '_sso_sessions`';
        $this->ticketsTable = '`' . $prefix . '_sso_tickets`';
        $this->bindingsTable = '`' . $prefix . '_sso_bindings`';
    }

    public function createTables(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS {$this->sessionsTable} (
            id VARCHAR(64) NOT NULL PRIMARY KEY,
            scope VARCHAR(24) NOT NULL,
            site_id VARCHAR(128) NOT NULL,
            user_id INTEGER NOT NULL,
            expires_at BIGINT NOT NULL
        )");
        $this->db->exec("CREATE TABLE IF NOT EXISTS {$this->ticketsTable} (
            ticket_hash VARCHAR(64) NOT NULL PRIMARY KEY,
            session_id VARCHAR(64) NOT NULL,
            target_host VARCHAR(253) NOT NULL,
            issuer_host VARCHAR(253) NOT NULL,
            state_hash VARCHAR(64) NOT NULL,
            expires_at BIGINT NOT NULL
        )");
        $this->db->exec("CREATE TABLE IF NOT EXISTS {$this->bindingsTable} (
            token_hash VARCHAR(64) NOT NULL PRIMARY KEY,
            session_id VARCHAR(64) NOT NULL,
            target_host VARCHAR(253) NOT NULL,
            target_user_id INTEGER NOT NULL
        )");
        $this->db->query("SELECT issuer_host FROM {$this->ticketsTable} WHERE 1 = 0");
    }

    public function createSession(string $scope, string $siteId, int $userId, int $expiresAt): string
    {
        if (!in_array($scope, ['multidomain', 'multisite_admin'], true) ||
            !preg_match('/\A[a-zA-Z0-9_]{1,128}\z/D', $siteId) ||
            $userId < 1 || $expiresAt <= time()) {
            throw new InvalidArgumentException('Invalid SSO session');
        }

        $id = bin2hex(random_bytes(32));
        $query = $this->db->prepare("INSERT INTO {$this->sessionsTable}
            (id, scope, site_id, user_id, expires_at) VALUES (?, ?, ?, ?, ?)");
        $query->execute([$id, $scope, $siteId, $userId, $expiresAt]);
        return $id;
    }

    public function getSession(string $id): ?array
    {
        if (!self::isToken($id)) {
            return null;
        }
        $query = $this->db->prepare("SELECT scope, site_id, user_id, expires_at FROM {$this->sessionsTable}
            WHERE id = ? AND expires_at > ?");
        $query->execute([$id, time()]);
        $session = $query->fetch(PDO::FETCH_ASSOC);
        return $session === false ? null : $session;
    }

    public function createTicket(string $sessionId, string $targetHost, string $state, int $expiresAt, ?string $issuerHost = null): string
    {
        $host = self::normalizeHost($targetHost);
        $issuer = self::normalizeHost($issuerHost ?? $targetHost);
        $session = $this->getSession($sessionId);
        if ($host === null || $issuer === null || !self::isToken($state) || $session === null ||
            $expiresAt <= time() || $expiresAt > (int) $session['expires_at'] || $expiresAt > time() + 120) {
            throw new InvalidArgumentException('Invalid SSO ticket');
        }
        $ticket = bin2hex(random_bytes(32));
        $query = $this->db->prepare("INSERT INTO {$this->ticketsTable}
            (ticket_hash, session_id, target_host, issuer_host, state_hash, expires_at) VALUES (?, ?, ?, ?, ?, ?)");
        $query->execute([hash('sha256', $ticket), $sessionId, $host, $issuer, hash('sha256', $state), $expiresAt]);
        return $ticket;
    }

    public function consumeTicket(string $ticket, string $targetHost, string $state): ?array
    {
        $host = self::normalizeHost($targetHost);
        if (!self::isToken($ticket) || !self::isToken($state) || $host === null) {
            return null;
        }
        $params = [hash('sha256', $ticket), $host, hash('sha256', $state), time()];
        $query = $this->db->prepare("SELECT session_id FROM {$this->ticketsTable}
            WHERE ticket_hash = ? AND target_host = ? AND state_hash = ? AND expires_at > ?");
        $query->execute($params);
        $sessionId = $query->fetchColumn();
        if ($sessionId === false) {
            return null;
        }
        $delete = $this->db->prepare("DELETE FROM {$this->ticketsTable}
            WHERE ticket_hash = ? AND target_host = ? AND state_hash = ? AND expires_at > ?");
        $params[3] = time();
        $delete->execute($params);
        if ($delete->rowCount() !== 1) {
            return null;
        }
        $session = $this->getSession($sessionId);
        if ($session === null) {
            return null;
        }
        $session['session_id'] = $sessionId;
        return $session;
    }

    public function inspectTicket(string $ticket, string $targetHost, string $state): ?array
    {
        $host = self::normalizeHost($targetHost);
        if (!self::isToken($ticket) || !self::isToken($state) || $host === null) {
            return null;
        }
        $query = $this->db->prepare("SELECT s.id AS session_id, s.scope, s.site_id, s.user_id, s.expires_at, t.issuer_host
            FROM {$this->ticketsTable} t INNER JOIN {$this->sessionsTable} s ON s.id = t.session_id
            WHERE t.ticket_hash = ? AND t.target_host = ? AND t.state_hash = ?
                AND t.expires_at > ? AND s.expires_at > ?");
        $now = time();
        $query->execute([hash('sha256', $ticket), $host, hash('sha256', $state), $now, $now]);
        $session = $query->fetch(PDO::FETCH_ASSOC);
        return $session === false ? null : $session;
    }

    public function revokeSession(string $id): void
    {
        if (!self::isToken($id)) {
            throw new InvalidArgumentException('Invalid SSO session ID');
        }
        $query = $this->db->prepare("DELETE FROM {$this->sessionsTable} WHERE id = ?");
        $query->execute([$id]);
    }

    public function revokeAllSessions(): void
    {
        $this->db->exec("DELETE FROM {$this->sessionsTable}");
    }

    public function createBinding(string $sessionId, string $targetHost, int $targetUserId): string
    {
        $host = self::normalizeHost($targetHost);
        if ($host === null || $targetUserId < 1 || $this->getSession($sessionId) === null) {
            throw new InvalidArgumentException('Invalid SSO authentication binding');
        }
        $token = 'sso' . bin2hex(random_bytes(16));
        $query = $this->db->prepare("INSERT INTO {$this->bindingsTable}
            (token_hash, session_id, target_host, target_user_id) VALUES (?, ?, ?, ?)");
        $query->execute([hash('sha256', $token), $sessionId, $host, $targetUserId]);
        return $token;
    }

    public function getBinding(string $token, string $targetHost): ?array
    {
        $host = self::normalizeHost($targetHost);
        if ($host === null || !preg_match('/\Asso[0-9a-f]{32}\z/D', $token)) {
            return null;
        }
        $query = $this->db->prepare("SELECT b.session_id, b.target_user_id
            FROM {$this->bindingsTable} b
            INNER JOIN {$this->sessionsTable} s ON s.id = b.session_id
            WHERE b.token_hash = ? AND b.target_host = ? AND s.expires_at > ?");
        $query->execute([hash('sha256', $token), $host, time()]);
        $binding = $query->fetch(PDO::FETCH_ASSOC);
        return $binding === false ? null : $binding;
    }

    public function removeExpired(): void
    {
        $now = time();
        $tickets = $this->db->prepare("DELETE FROM {$this->ticketsTable} WHERE expires_at <= ?");
        $tickets->execute([$now]);
        $sessions = $this->db->prepare("DELETE FROM {$this->sessionsTable} WHERE expires_at <= ?");
        $sessions->execute([$now]);
        $this->db->exec("DELETE FROM {$this->bindingsTable}
            WHERE session_id NOT IN (SELECT id FROM {$this->sessionsTable})");
    }

    private static function isToken(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{64}\z/D', $value) === 1;
    }

    private static function normalizeHost(string $host): ?string
    {
        if (strlen($host) > 253 || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return null;
        }
        return strtolower($host);
    }
}
