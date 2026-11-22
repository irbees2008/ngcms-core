<?php

function ngCookieNames(string $host): array
{
    $scope = substr(hash('sha256', strtolower($host)), 0, 32);

    return [
        'session' => 'NGSESSID' . $scope,
        'auth' => 'ngAuth' . $scope,
        'track' => 'ngTrack' . $scope,
    ];
}

function ngSelectScopedCookies(array &$cookies, array $names): void
{
    unset($cookies['zz_auth'], $cookies['ngTrackID']);
    if (isset($cookies[$names['auth']])) {
        $cookies['zz_auth'] = $cookies[$names['auth']];
    }
    if (isset($cookies[$names['track']])) {
        $cookies['ngTrackID'] = $cookies[$names['track']];
    }
}
