<?php

class NGSSOAuthBridge
{
    private NGSSOStore $store;
    private NGSSOPolicy $policy;
    private NGSSOService $service;
    private string $host;
    private string $siteId;
    private $loadUser;

    public function __construct(
        NGSSOStore $store,
        NGSSOPolicy $policy,
        NGSSOService $service,
        string $host,
        string $siteId,
        callable $loadUser
    ) {
        $this->store = $store;
        $this->policy = $policy;
        $this->service = $service;
        $this->host = $host;
        $this->siteId = $siteId;
        $this->loadUser = $loadUser;
    }

    public function validate(string $token, int $userId): bool
    {
        if ($this->policy->siteForHost($this->host) !== $this->siteId) {
            return false;
        }
        $binding = $this->store->getBinding($token, $this->host);
        if ($binding === null || (int) $binding['target_user_id'] !== $userId) {
            return false;
        }
        $session = $this->store->getSession($binding['session_id']);
        if ($session === null || ($sourceHost = $this->policy->hostForSite($session['site_id'])) === null) {
            return false;
        }
        $sourceUser = ($this->loadUser)($session['site_id'], (int) $session['user_id']);
        $targetUser = ($this->loadUser)($this->siteId, $userId);
        return is_array($sourceUser) && is_array($targetUser) &&
            $this->service->validateBinding($token, $sourceHost, $this->host, $sourceUser, $targetUser);
    }

    public function revoke(string $token): bool
    {
        if ($this->policy->siteForHost($this->host) !== $this->siteId) {
            return false;
        }
        $binding = $this->store->getBinding($token, $this->host);
        if ($binding !== null) {
            $this->service->revokeSession($binding['session_id']);
        }
        return true;
    }
}
