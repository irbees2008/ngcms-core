<?php

$context = $GLOBALS['ngSSOContext'] ?? null;
if (!is_array($context) || !($auth_db instanceof auth_basic)) {
    http_response_code(404);
    exit('SSO unavailable');
}

$script = $_SERVER['SCRIPT_NAME'] ?? '';
if (!is_string($script) || !preg_match('#\A((?:/[a-zA-Z0-9._~-]+)*)/engine/sso\.php\z#D', $script, $matches) ||
    preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $matches[1])) {
    http_response_code(400);
    exit('Invalid SSO endpoint');
}
$basePath = $matches[1];
$endpoint = $basePath . '/engine/sso.php';
$step = $_GET['step'] ?? 'choose';
if (!is_string($step) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(400);
    exit('Invalid SSO request');
}

$redirect = static function (string $host, array $params) use ($endpoint): void {
    header('Location: https://' . $host . $endpoint . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986), true, 303);
    exit;
};
$destination = static function (string $dest) use ($basePath): string {
    return $dest === 'admin' ? $basePath . '/engine/admin.php' : $basePath . '/';
};
$fail = static function (): void {
    http_response_code(400);
    exit('SSO request rejected');
};

if ($step === 'choose') {
    $dest = $_GET['dest'] ?? 'site';
    if (!is_string($dest) || !in_array($dest, ['site', 'admin'], true)) {
        $fail();
    }
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>SSO</title><h1>' .
        htmlspecialchars($lang['sso_choose'] ?? 'SSO', ENT_QUOTES, 'UTF-8') . '</h1>';
    if (isset($_GET['failed'])) {
        echo '<p>' . htmlspecialchars($lang['sso_no_session'] ?? 'SSO unavailable', ENT_QUOTES, 'UTF-8') . '</p>';
    }
    echo '<ul>';
    foreach ($context['policy']->hosts() as $candidate) {
        if ($candidate === $context['host']) {
            continue;
        }
        $url = $endpoint . '?' . http_build_query(['step' => 'start', 'source' => $candidate, 'dest' => $dest], '', '&', PHP_QUERY_RFC3986);
        echo '<li><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($candidate, ENT_QUOTES, 'UTF-8') . '</a></li>';
    }
    echo '</ul>';
    exit;
}

if ($step === 'start') {
    $sourceHost = $_GET['source'] ?? '';
    $dest = $_GET['dest'] ?? 'site';
    if (!is_string($sourceHost) || !is_string($dest) || !in_array($dest, ['site', 'admin'], true) ||
        strtolower($sourceHost) === $context['host'] || $context['policy']->siteForHost($sourceHost) === null ||
        is_array($userROW ?? null)) {
        $fail();
    }
    $sourceHost = strtolower($sourceHost);
    $auto = ($_GET['auto'] ?? '') === '1';
    $autoState = $_SESSION['ng_sso_auto'] ?? null;
    if ($auto && (!is_array($autoState) || ($autoState['expected'] ?? null) !== $sourceHost ||
        ($autoState['dest'] ?? null) !== $dest || !ngSSOSafeReturnPath($autoState['return'] ?? null))) {
        $fail();
    }
    if (!$auto) {
        unset($_SESSION['ng_sso_auto']);
    }
    $state = bin2hex(random_bytes(32));
    $_SESSION['ng_sso_pending'] = [
        'state' => $state,
        'source' => $sourceHost,
        'dest' => $dest,
        'auto' => $auto,
        'return' => $auto ? $autoState['return'] : null,
        'expires' => time() + 120,
    ];
    $redirect($sourceHost, ['step' => 'authorize', 'target' => $context['host'], 'state' => $state]);
}

if ($step === 'authorize') {
    $targetHost = $_GET['target'] ?? '';
    $state = $_GET['state'] ?? '';
    if (!is_string($targetHost) || $targetHost === $context['host'] ||
        $context['policy']->siteForHost($targetHost) === null || !is_string($state) ||
        !preg_match('/\A[0-9a-f]{64}\z/D', $state)) {
        $fail();
    }
    $failure = ['step' => 'finish', 'state' => $state, 'failed' => '1'];
    if (!is_array($userROW ?? null)) {
        $redirect($targetHost, $failure);
    }
    if (random_int(1, 100) === 1) {
        $context['store']->removeExpired();
    }
    $existing = $_COOKIE['zz_auth'] ?? '';
    $binding = is_string($existing) && str_starts_with($existing, 'sso')
        ? $context['store']->getBinding($existing, $context['host']) : null;
    if ($binding !== null) {
        $sessionId = $binding['session_id'];
        $session = $context['store']->getSession($sessionId);
        $sourceHost = $session === null ? null : $context['policy']->hostForSite($session['site_id']);
        $sourceUser = $session === null ? null : ($context['loadUser'])($session['site_id'], (int) $session['user_id']);
    } else {
        $sourceHost = $context['host'];
        $sourceUser = ($context['loadUser'])($context['site'], (int) $userROW['id']);
        $scope = $context['site'] === $context['master'] && (int) ($sourceUser['status'] ?? 0) === 1
            ? 'multisite_admin' : 'multidomain';
        if (!is_array($sourceUser) ||
            !$context['policy']->allows($sourceHost, $targetHost, $scope, (int) $sourceUser['status'])) {
            $redirect($targetHost, $failure);
        }
        $sessionId = $context['service']->createSession($scope, $sourceHost, $sourceUser);
        $localState = bin2hex(random_bytes(32));
        $localTicket = $context['service']->issueTicket($sessionId, $sourceHost, $sourceHost, $localState, $sourceUser);
        $localToken = $context['service']->redeemTicket($localTicket, $sourceHost, $sourceHost, $localState, $sourceUser, $sourceUser);
        if ($localToken === null || !$auth_db->save_auth($sourceUser, $localToken)) {
            throw new RuntimeException('Cannot establish the source SSO session');
        }
    }
    if (!is_string($sourceHost) || !is_array($sourceUser) ||
        !$context['service']->sessionIsAuthorized($sessionId, $sourceHost, $targetHost, $sourceUser)) {
        $redirect($targetHost, $failure);
    }
    $ticket = $context['service']->issueTicket($sessionId, $sourceHost, $targetHost, $state, $sourceUser, $context['host']);
    $redirect($targetHost, ['step' => 'finish', 'state' => $state, 'ticket' => $ticket]);
}

if ($step === 'finish') {
    $state = $_GET['state'] ?? '';
    $pending = $_SESSION['ng_sso_pending'] ?? null;
    if (!is_string($state) || !is_array($pending) ||
        !isset($pending['state'], $pending['source'], $pending['dest'], $pending['expires']) ||
        !is_string($pending['state']) || !hash_equals($pending['state'], $state) ||
        $pending['expires'] < time() || !in_array($pending['dest'], ['site', 'admin'], true)) {
        $fail();
    }
    unset($_SESSION['ng_sso_pending']);
    if (isset($_GET['failed'])) {
        $autoState = $_SESSION['ng_sso_auto'] ?? null;
        if (!empty($pending['auto']) && is_array($autoState) && !empty($autoState['queue'])) {
            $source = array_shift($autoState['queue']);
            $autoState['expected'] = $source;
            $_SESSION['ng_sso_auto'] = $autoState;
            header('Location: ' . $endpoint . '?' . http_build_query([
                'step' => 'start', 'source' => $source, 'dest' => $pending['dest'], 'auto' => '1',
            ], '', '&', PHP_QUERY_RFC3986), true, 303);
            exit;
        }
        if (!empty($pending['auto']) && ngSSOSafeReturnPath($pending['return'] ?? null)) {
            $_SESSION['ng_sso_auto_done_until'] = time() + 60;
            unset($_SESSION['ng_sso_auto']);
            header('Location: ' . $pending['return'], true, 303);
            exit;
        }
        header('Location: ' . $endpoint . '?' . http_build_query([
            'step' => 'choose', 'dest' => $pending['dest'], 'failed' => '1',
        ], '', '&', PHP_QUERY_RFC3986), true, 303);
        exit;
    }
    if (is_array($userROW ?? null) || !isset($_GET['ticket']) || !is_string($_GET['ticket'])) {
        $fail();
    }
    $ticket = $_GET['ticket'];
    $session = $context['store']->inspectTicket($ticket, $context['host'], $state);
    $sourceHost = $session === null ? null : $context['policy']->hostForSite($session['site_id']);
    $sourceUser = $session === null ? null : ($context['loadUser'])($session['site_id'], (int) $session['user_id']);
    if ($session === null || !is_string($pending['source']) || $session['issuer_host'] !== $pending['source'] ||
        !is_string($sourceHost) || !is_array($sourceUser) ||
        !$context['service']->sessionIsAuthorized($session['session_id'], $sourceHost, $context['host'], $sourceUser)) {
        $fail();
    }
    if ($session['site_id'] === $context['site']) {
        $targetUser = ($context['loadUser'])($context['site'], (int) $sourceUser['id']);
    } else {
        $accounts = ($context['accounts'])($context['site']);
        $targetUser = $accounts->getOrCreate($session['site_id'], (int) $sourceUser['id']);
    }
    if (!is_array($targetUser) || checkBanned($ip, 'users', 'auth', $targetUser, $targetUser['name'])) {
        $fail();
    }
    $token = $context['service']->redeemTicket($ticket, $sourceHost, $context['host'], $state, $sourceUser, $targetUser);
    if ($token === null || !session_regenerate_id(true) || !$auth_db->save_auth($targetUser, $token)) {
        throw new RuntimeException('Cannot establish the target SSO session');
    }
    $_SESSION['ng_sso_auto_done_until'] = time() + 60;
    unset($_SESSION['ng_sso_auto']);
    $return = !empty($pending['auto']) && ngSSOSafeReturnPath($pending['return'] ?? null)
        ? $pending['return'] : $destination($pending['dest']);
    header('Location: ' . $return, true, 303);
    exit;
}

$fail();
