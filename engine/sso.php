<?php

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
include_once __DIR__ . '/core.php';
require_once root . 'includes/inc/sso_bootstrap.php';

$masterSite = is_string($multimaster ?? null) && $multimaster !== '' ? $multimaster : 'main';
ngInitializeSSOAuth($cookieHost, $multiDomainName ?: $masterSite, $masterSite, is_array($multiconfig ?? null) ? $multiconfig : []);
require root . 'includes/inc/sso_request.php';
