<?php

class NGSSOService
{
    private NGSSOStore $store;
    private NGSSOPolicy $policy;
    private $serviceAccountVerifier;

    /**
     * The verifier must check the separately provisioned service-account identity
     * against trusted data in the target site's database on every invocation.
     */
    public function __construct(NGSSOStore $store, NGSSOPolicy $policy, ?callable $serviceAccountVerifier = null)
    {
        $this->store = $store;
        $this->policy = $policy;
        $this->serviceAccountVerifier = $serviceAccountVerifier;
    }

    /**
     * The caller must have authenticated this user on the source host.
     */
    public function createSession(string $scope, string $sourceHost, array $user): string
    {
        $siteId = $this->policy->siteForHost($sourceHost);
        if ($siteId === null || !$this->isActiveUser($user) ||
            !$this->policy->allows($sourceHost, $sourceHost, $scope, (int) $user['status'])) {
            throw new DomainException('SSO session is not authorized');
        }
        return $this->store->createSession($scope, $siteId, (int) $user['id'], time() + 43200);
    }

    /**
     * The caller must re-read the source user from the authenticated site's database.
     */
    public function issueTicket(string $sessionId, string $sourceHost, string $targetHost, string $state, array $user, ?string $issuerHost = null): string
    {
        $issuerHost = $issuerHost ?? $sourceHost;
        if ($this->policy->siteForHost($issuerHost) === null ||
            !$this->sessionIsAuthorized($sessionId, $sourceHost, $targetHost, $user)) {
            throw new DomainException('SSO ticket is not authorized');
        }
        return $this->store->createTicket($sessionId, $targetHost, $state, time() + 60, $issuerHost);
    }

    /**
     * The source host and browser state must come from the target's server-side session.
     * Both users must be re-read from their own databases.
     */
    public function redeemTicket(string $ticket, string $sourceHost, string $targetHost, string $state, array $sourceUser, array $targetUser): ?string
    {
        $session = $this->store->consumeTicket($ticket, $targetHost, $state);
        if ($session === null ||
            !$this->bindingIsAllowed($session['session_id'], $sourceHost, $targetHost, $sourceUser, $targetUser)) {
            return null;
        }
        return $this->store->createBinding($session['session_id'], $targetHost, (int) $targetUser['id']);
    }

    public function sessionIsAuthorized(string $sessionId, string $sourceHost, string $targetHost, array $user): bool
    {
        $session = $this->store->getSession($sessionId);
        return $session !== null &&
            $this->isActiveUser($user) &&
            (int) $session['user_id'] === (int) $user['id'] &&
            $session['site_id'] === $this->policy->siteForHost($sourceHost) &&
            $this->policy->allows($sourceHost, $targetHost, $session['scope'], (int) $user['status']);
    }

    /**
     * Re-read both user records before invoking this for each authentication request.
     */
    public function validateBinding(string $token, string $sourceHost, string $targetHost, array $sourceUser, array $targetUser): bool
    {
        $binding = $this->store->getBinding($token, $targetHost);
        return $binding !== null && isset($targetUser['id']) &&
            (int) $binding['target_user_id'] === (int) $targetUser['id'] &&
            $this->bindingIsAllowed($binding['session_id'], $sourceHost, $targetHost, $sourceUser, $targetUser);
    }

    public function revokeSession(string $sessionId): void
    {
        $this->store->revokeSession($sessionId);
    }

    private function bindingIsAllowed(string $sessionId, string $sourceHost, string $targetHost, array $sourceUser, array $targetUser): bool
    {
        if (!$this->isActiveUser($targetUser) ||
            !$this->sessionIsAuthorized($sessionId, $sourceHost, $targetHost, $sourceUser)) {
            return false;
        }
        $sourceSite = $this->policy->siteForHost($sourceHost);
        $targetSite = $this->policy->siteForHost($targetHost);
        if ($sourceSite === $targetSite) {
            return (int) $sourceUser['id'] === (int) $targetUser['id'];
        }
        return (int) $targetUser['status'] === 1 &&
            is_callable($this->serviceAccountVerifier) &&
            ($this->serviceAccountVerifier)($sourceSite, $targetSite, $sourceUser, $targetUser) === true;
    }

    private function isActiveUser(array $user): bool
    {
        return isset($user['id'], $user['status'], $user['activation']) &&
            filter_var($user['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false &&
            filter_var($user['status'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false &&
            empty($user['activation']);
    }
}
