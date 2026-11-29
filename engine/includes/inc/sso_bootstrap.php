<?php

function ngSSOConnectDatabase(array $config): PDO
{
    try {
        if (($config['dbtype'] ?? 'mysql') === 'sqlite') {
            $path = $config['dbpath'] ?? $config['dbname'] ?? '';
            if (!is_string($path) || $path === '' || !is_file($path)) {
                throw new RuntimeException('SSO SQLite database path is unavailable');
            }
            $db = new PDO('sqlite:' . $path);
        } else {
            $db = new PDO(
                'mysql:host=' . $config['dbhost'] . ';dbname=' . $config['dbname'] . ';charset=utf8mb4',
                $config['dbuser'],
                $config['dbpasswd']
            );
        }
    } catch (PDOException $exception) {
        error_log('SSO database connection failed: ' . $exception->getCode());
        throw new RuntimeException('SSO database connection failed');
    }
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $db;
}

function ngSSOLoadConfig(string $path): array
{
    if (!is_file($path)) {
        throw new RuntimeException('SSO site configuration is unavailable');
    }
    $config = null;
    include $path;
    if (!is_array($config)) {
        throw new RuntimeException('Invalid SSO site configuration');
    }
    return $config;
}

function ngSSOPrepareConfiguration(array $config, array $sites, string $masterSite): string
{
    $domains = $config['sso_domains'] ?? null;
    if (!is_string($domains)) {
        throw new InvalidArgumentException('Invalid SSO domain list');
    }
    $hosts = array_values(array_filter(array_map(static function ($value) {
        return strtolower(trim($value));
    }, preg_split('/\r\n|\r|\n/', $domains)), 'strlen'));
    if (count($hosts) < 2 || count($hosts) > 100 || count(array_unique($hosts)) !== count($hosts)) {
        throw new InvalidArgumentException('SSO requires distinct domains');
    }
    if (empty($config['use_multisite'])) {
        $sites = [$masterSite => ['active' => 1, 'domains' => $hosts]];
    }
    $policy = new NGSSOPolicy($sites, $hosts, $masterSite);
    if ($policy->hostForSite($masterSite) === null) {
        throw new InvalidArgumentException('SSO requires a master-site domain');
    }
    $siteConfigs = [$masterSite => $config];
    foreach ($hosts as $host) {
        $siteId = $policy->siteForHost($host);
        if ($siteId !== $masterSite && !isset($siteConfigs[$siteId])) {
            $path = root . 'conf/multi/' . $siteId . '/config.php';
            $siteConfigs[$siteId] = ngSSOLoadConfig($path);
        }
    }
    foreach ($siteConfigs as $siteConfig) {
        if (($siteConfig['auth_module'] ?? 'basic') !== 'basic' || ($siteConfig['auth_db'] ?? 'basic') !== 'basic') {
            throw new InvalidArgumentException('SSO requires the basic authentication module');
        }
    }
    $masterConfig = $siteConfigs[$masterSite];
    $store = new NGSSOStore(ngSSOConnectDatabase($masterConfig), $masterConfig['prefix'] ?? '');
    $store->createTables();
    foreach ($siteConfigs as $siteId => $siteConfig) {
        if ($siteId === $masterSite) {
            continue;
        }
        $accounts = new NGSSOServiceAccounts(
            ngSSOConnectDatabase($siteConfig),
            $siteConfig['uprefix'] ?? $siteConfig['prefix'] ?? '',
            $siteId
        );
        $accounts->createTable();
        $accounts->verifyStorage();
    }
    return implode("\n", $hosts);
}

function ngSSOSafeReturnPath($path): bool
{
    return is_string($path) && strlen($path) <= 2048 && str_starts_with($path, '/') &&
        !str_starts_with($path, '//') && !str_contains($path, '\\') &&
        !preg_match('/[\x00-\x1f\x7f]/', $path);
}

function ngSSOMaybeStartAuto(string $host, string $resolvedSite, string $masterSite, array $sites): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' ||
        strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'text/html') === false ||
        (int) ($_SESSION['ng_sso_auto_done_until'] ?? 0) > time() || !empty($_SESSION['ng_sso_auto_suppressed']) ||
        in_array($_GET['action'] ?? '', ['login', 'logout'], true)) {
        return;
    }
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    if (!is_string($script) || !ngSSOSafeReturnPath($uri) ||
        !preg_match('#\A((?:/[a-zA-Z0-9._~-]+)*)(/engine/admin\.php|/index\.php)\z#D', $script, $matches) ||
        preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $matches[1])) {
        return;
    }
    ngInitializeSSOAuth($host, $resolvedSite, $masterSite, $sites);
    $context = $GLOBALS['ngSSOContext'] ?? null;
    if (!is_array($context) || !$context['auto']) {
        return;
    }
    $candidates = array_values(array_filter($context['policy']->hosts(), static function (string $candidate) use ($host): bool {
        return $candidate !== $host;
    }));
    if (!$candidates) {
        $_SESSION['ng_sso_auto_done_until'] = time() + 60;
        return;
    }
    $source = array_shift($candidates);
    $dest = $matches[2] === '/engine/admin.php' ? 'admin' : 'site';
    $_SESSION['ng_sso_auto'] = ['expected' => $source, 'queue' => $candidates, 'dest' => $dest, 'return' => $uri];
    $endpoint = $matches[1] . '/engine/sso.php';
    header('Location: ' . $endpoint . '?' . http_build_query([
        'step' => 'start', 'source' => $source, 'dest' => $dest, 'auto' => '1',
    ], '', '&', PHP_QUERY_RFC3986), true, 303);
    exit;
}

function ngInitializeSSOAuth(string $host, string $resolvedSite, string $masterSite, array $sites): void
{
    unset($GLOBALS['ngSSOValidateAuth'], $GLOBALS['ngSSORevokeAuth'], $GLOBALS['ngSSOContext']);

    $https = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
    $authority = $_SERVER['HTTP_HOST'] ?? '';
    if (!$https || !is_string($authority) ||
        !preg_match('/\A([a-zA-Z0-9.-]+)(?::443)?\z/D', $authority, $matches) ||
        strtolower($matches[1]) !== $host) {
        return;
    }

    $masterConfig = ngSSOLoadConfig(root . 'conf/config.php');
    if (($masterConfig['sso_enabled'] ?? '0') !== '1') {
        if (isset($masterConfig['sso_domains']) && is_string($masterConfig['sso_domains']) &&
            isset($_COOKIE['zz_auth']) && is_string($_COOKIE['zz_auth']) && str_starts_with($_COOKIE['zz_auth'], 'sso')) {
            $store = new NGSSOStore(ngSSOConnectDatabase($masterConfig), $masterConfig['prefix'] ?? '');
            $GLOBALS['ngSSORevokeAuth'] = static function (string $token) use ($store, $host): bool {
                $binding = $store->getBinding($token, $host);
                if ($binding !== null) {
                    $store->revokeSession($binding['session_id']);
                }
                return true;
            };
        }
        return;
    }
    if (!isset($masterConfig['sso_domains']) || !is_string($masterConfig['sso_domains'])) {
        throw new RuntimeException('SSO domain configuration is unavailable');
    }
    $hosts = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $masterConfig['sso_domains'])), 'strlen'));
    if (empty($masterConfig['use_multisite'])) {
        $sites = [$masterSite => ['active' => 1, 'domains' => $hosts]];
    }
    $policy = new NGSSOPolicy($sites, $hosts, $masterSite);
    $expectedRoot = root . 'conf/' . ($resolvedSite === $masterSite ? '' : 'multi/' . $resolvedSite . '/');
    if ($policy->siteForHost($host) !== $resolvedSite ||
        realpath($expectedRoot) === false || realpath($expectedRoot) !== realpath(confroot)) {
        return;
    }

    $configs = [$masterSite => $masterConfig];
    $connections = [];
    $siteConfig = static function (string $siteId) use (&$configs, $sites): array {
        if (!isset($sites[$siteId]) || empty($sites[$siteId]['active']) ||
            !preg_match('/\A[a-zA-Z0-9_]{1,128}\z/D', $siteId)) {
            throw new RuntimeException('SSO site is unavailable');
        }
        if (!isset($configs[$siteId])) {
            $configs[$siteId] = ngSSOLoadConfig(root . 'conf/multi/' . $siteId . '/config.php');
        }
        return $configs[$siteId];
    };
    $siteDb = static function (string $siteId) use (&$connections, $siteConfig): PDO {
        if (isset($connections[$siteId])) {
            return $connections[$siteId];
        }
        return $connections[$siteId] = ngSSOConnectDatabase($siteConfig($siteId));
    };
    $userPrefix = static function (string $siteId) use ($siteConfig): string {
        $config = $siteConfig($siteId);
        $prefix = $config['uprefix'] ?? $config['prefix'] ?? '';
        if (!is_string($prefix) || !preg_match('/\A[a-zA-Z0-9_]{1,48}\z/D', $prefix)) {
            throw new RuntimeException('Invalid SSO user-table prefix');
        }
        return $prefix;
    };
    $masterPrefix = $masterConfig['prefix'] ?? '';
    $store = new NGSSOStore($siteDb($masterSite), $masterPrefix);
    $service = new NGSSOService($store, $policy, static function ($source, $target, $sourceUser, $targetUser) use ($siteDb, $userPrefix) {
        $accounts = new NGSSOServiceAccounts($siteDb($target), $userPrefix($target), $target);
        return $accounts->verify($source, $target, $sourceUser, $targetUser);
    });
    $loadUser = static function (string $siteId, int $userId) use ($siteDb, $userPrefix): ?array {
        $table = '`' . $userPrefix($siteId) . '_users`';
        $query = $siteDb($siteId)->prepare("SELECT * FROM $table WHERE id = ?");
        $query->execute([$userId]);
        $user = $query->fetch(PDO::FETCH_ASSOC);
        return $user === false ? null : $user;
    };
    $bridge = new NGSSOAuthBridge($store, $policy, $service, $host, $resolvedSite, $loadUser);
    $GLOBALS['ngSSOValidateAuth'] = [$bridge, 'validate'];
    $GLOBALS['ngSSORevokeAuth'] = [$bridge, 'revoke'];
    $GLOBALS['ngSSOContext'] = [
        'host' => $host,
        'site' => $resolvedSite,
        'master' => $masterSite,
        'policy' => $policy,
        'store' => $store,
        'service' => $service,
        'loadUser' => $loadUser,
        'accounts' => static function (string $siteId) use ($siteDb, $userPrefix): NGSSOServiceAccounts {
            return new NGSSOServiceAccounts($siteDb($siteId), $userPrefix($siteId), $siteId);
        },
        'auto' => ($masterConfig['sso_auto'] ?? '0') === '1',
    ];
}
