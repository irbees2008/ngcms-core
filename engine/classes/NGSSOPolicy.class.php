<?php

class NGSSOPolicy
{
    private array $hostSites = [];
    private string $masterSite;

    public function __construct(array $sites, array $allowedHosts, string $masterSite)
    {
        if (!isset($sites[$masterSite]) || empty($sites[$masterSite]['active'])) {
            throw new InvalidArgumentException('SSO master site must be active');
        }
        $this->masterSite = $masterSite;
        $configuredHosts = [];
        $activeHosts = [];
        foreach ($sites as $siteId => $site) {
            if (!is_string($siteId) || !preg_match('/\A[a-zA-Z0-9_]{1,128}\z/D', $siteId) ||
                !is_array($site) || !isset($site['domains']) || !is_array($site['domains'])) {
                throw new InvalidArgumentException('Invalid SSO site configuration');
            }
            foreach ($site['domains'] as $domain) {
                if (!is_string($domain) || ($host = self::normalizeHost($domain)) === null) {
                    throw new InvalidArgumentException('Invalid SSO site domain');
                }
                if (isset($configuredHosts[$host]) && $configuredHosts[$host] !== $siteId) {
                    throw new InvalidArgumentException('SSO domain belongs to multiple sites');
                }
                $configuredHosts[$host] = $siteId;
                if (!empty($site['active'])) {
                    $activeHosts[$host] = $siteId;
                }
            }
        }
        foreach ($allowedHosts as $domain) {
            if (!is_string($domain) || ($host = self::normalizeHost($domain)) === null ||
                !isset($activeHosts[$host])) {
                throw new InvalidArgumentException('SSO domain is not an active configured site');
            }
            $this->hostSites[$host] = $activeHosts[$host];
        }
    }

    public function siteForHost(string $host): ?string
    {
        $host = self::normalizeHost($host);
        return $host === null ? null : ($this->hostSites[$host] ?? null);
    }

    public function hostForSite(string $siteId): ?string
    {
        foreach ($this->hostSites as $host => $site) {
            if ($site === $siteId) {
                return $host;
            }
        }
        return null;
    }

    public function hosts(): array
    {
        return array_keys($this->hostSites);
    }

    public function allows(string $sourceHost, string $targetHost, string $scope, int $userStatus): bool
    {
        $sourceSite = $this->siteForHost($sourceHost);
        $targetSite = $this->siteForHost($targetHost);
        if ($sourceSite === null || $targetSite === null) {
            return false;
        }
        if ($scope === 'multidomain') {
            return $sourceSite === $targetSite;
        }
        return $scope === 'multisite_admin' && $sourceSite === $this->masterSite && $userStatus === 1;
    }

    private static function normalizeHost(string $host): ?string
    {
        if ($host === '' || strlen($host) > 253 || str_ends_with($host, '.') ||
            filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return null;
        }
        return strtolower($host);
    }
}
