<?php
//
// Copyright (C) 2006-2014 Next Generation CMS (http://ngcms.org/)
// Name: configuration.php
// Description: Configuration managment
// Author: Vitaly Ponomarev, Alexey Zinchenko
//
// Protect against hack attempts
if (!defined('NGCMS')) {
    exit('HAL');
}
$lang = LoadLang('configuration', 'admin');
function twigmkSelect($params)
{
    $values = '';
    if (isset($params['values']) && is_array($params['values'])) {
        foreach ($params['values'] as $k => $v) {
            $values .= '<option value="' . $k . '"' . (($k == $params['value']) ? ' selected="selected"' : '') . '>' . $v . '</option>';
        }
    }
    return '<select ' . ((isset($params['id']) && $params['id']) ? 'id="' . $params['id'] . '" ' : '') . 'name="' . $params['name'] . '">' . $values . '</select>';
}
function twigmkSelectYN($params)
{
    global $lang;
    $params['values'] = [1 => $lang['yesa'], 0 => $lang['noa']];
    return twigmkSelect($params);
}
function twigmkSelectNY($params)
{
    global $lang;
    $params['values'] = [0 => $lang['noa'], 1 => $lang['yesa']];
    return twigmkSelect($params);
}
$twig->addFunction(new \Twig\TwigFunction('mkSelect', 'twigmkSelect'));
$twig->addFunction(new \Twig\TwigFunction('mkSelectYN', 'twigmkSelectYN'));
$twig->addFunction(new \Twig\TwigFunction('mkSelectNY', 'twigmkSelectNY'));
//
// Save system config
function systemConfigSave()
{
    global $lang, $config, $mysql, $notify, $userROW, $multiDomainName;
    // Check for permissions
    if (!checkPermission(['plugin' => '#admin', 'item' => 'configuration'], null, 'modify')) {
        msg(['type' => 'error', 'text' => $lang['perm.denied']], 1, 1);
        ngSYSLOG(['plugin' => '#admin', 'item' => 'configuration', 'ds_id' => $id], ['action' => 'saveConfig'], null, [0, 'SECURITY.PERM']);
        return false;
    }
    // Check for security token
    if ((!isset($_REQUEST['token'])) || ($_REQUEST['token'] != genUToken('admin.configuration'))) {
        msg(['type' => 'error', 'text' => $lang['error.security.token'], 'info' => $lang['error.security.token#desc']]);
        ngSYSLOG(['plugin' => '#admin', 'item' => 'configuration', 'ds_id' => $id], ['action' => 'saveConfig'], null, [0, 'SECURITY.TOKEN']);
        return false;
    }
    $save_con = $_REQUEST['save_con'];
    if (is_null($save_con) || !is_array($save_con)) {
        return false;
    }
    if (($save_con['dbtype'] ?? '') === 'sqlite' && !empty($save_con['auto_backup']) &&
        (!isset($save_con['auto_backup_time']) ||
            filter_var($save_con['auto_backup_time'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false)) {
        msg(['type' => 'error', 'text' => $lang['sqlite_backup_invalid_interval']]);
        return false;
    }
    if (($save_con['dbtype'] ?? '') === 'sqlite' && isset($save_con['sqlite_backup_retention'])) {
        require_once root . 'classes/NGSQLiteBackup.class.php';
        if (!is_string($save_con['sqlite_backup_retention']) ||
            !array_key_exists($save_con['sqlite_backup_retention'], NGSQLiteBackup::RETENTION_DAYS)) {
            msg(['type' => 'error', 'text' => $lang['sqlite_backup_invalid_retention']]);
            return false;
        }
    }
    $smiliesMode = $save_con['smilies_mode'] ?? ($config['smilies_mode'] ?? 'emoji');
    $save_con['smilies_mode'] = in_array($smiliesMode, ['emoji', 'images'], true) ? $smiliesMode : 'emoji';
    $contentFormat = $save_con['content_format'] ?? (($config['use_bbcodes'] ?? false) ? 'bbcode' : 'disabled');
    $save_con['content_format'] = in_array($contentFormat, ['disabled', 'bbcode', 'markdown'], true) ? $contentFormat : 'bbcode';
    $save_con['use_bbcodes'] = ($save_con['content_format'] === 'disabled') ? '0' : '1';
    // Determine which config to save
    $siteId = trim($_REQUEST['site_id'] ?? '');
    $configFile = confroot . 'config.php';
    if ($siteId) {
        // Validate site ID
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $siteId)) {
            msg(['type' => 'error', 'text' => $lang['multisite_invalid_id']]);
            return false;
        }
        // Check if site exists in multiconfig
        $multiconfig = [];
        if (is_file(confroot . 'multiconfig.php')) {
            include confroot . 'multiconfig.php';
        }
        if (!isset($multiconfig[$siteId])) {
            msg(['type' => 'error', 'text' => $lang['multisite_not_found']]);
            return false;
        }
        // Use site-specific config
        $configFile = confroot . 'multi/' . $siteId . '/config.php';
        // Create directory if not exists
        $siteConfigDir = confroot . 'multi/' . $siteId;
        if (!is_dir($siteConfigDir)) {
            if (!@mkdir($siteConfigDir, 0755, true)) {
                msg(['type' => 'error', 'text' => $lang['multisite_mkdir_error']]);
                return false;
            }
        }
    }
    $ssoMaster = is_string($GLOBALS['multimaster'] ?? null) && $GLOBALS['multimaster'] !== ''
        ? $GLOBALS['multimaster'] : 'main';
    $canManageSSO = !$siteId && (int) ($userROW['status'] ?? 0) === 1 &&
        (empty($multiDomainName) || $multiDomainName === $ssoMaster) &&
        realpath(confroot) === realpath(root . 'conf/');
    $ssoSubmitted = $canManageSSO && array_key_exists('sso_enabled', $save_con);
    require_once root . 'includes/inc/sso_bootstrap.php';
    $oldSettings = is_file($configFile) ? ngSSOLoadConfig($configFile) : [];
    foreach (['uprefix', 'use_multisite'] as $key) {
        if (!array_key_exists($key, $save_con) && array_key_exists($key, $oldSettings)) {
            $save_con[$key] = $oldSettings[$key];
        }
    }
    if (!$ssoSubmitted) {
        foreach (['sso_enabled', 'sso_auto', 'sso_domains'] as $key) {
            if (array_key_exists($key, $oldSettings)) {
                $save_con[$key] = $oldSettings[$key];
            } else {
                unset($save_con[$key]);
            }
        }
    } elseif (!is_string($save_con['sso_enabled']) || !in_array($save_con['sso_enabled'], ['0', '1'], true) ||
        !isset($save_con['sso_auto'], $save_con['sso_domains']) || !is_string($save_con['sso_auto']) ||
        !in_array($save_con['sso_auto'], ['0', '1'], true) || !is_string($save_con['sso_domains'])) {
        msg(['type' => 'error', 'text' => $lang['sso_config_error']]);
        return false;
    }
    // Check if DB connection params are correct (only for main config)
    if (!$siteId) {
        try {
            $dbType = strtolower((string) ($save_con['dbtype'] ?? 'mysql'));
            $dbParams = ['dbtype' => $dbType];
            if ($dbType === 'sqlite') {
                $dbParams['dbpath'] = $save_con['dbpath'] ?? $save_con['dbname'] ?? '';
                if (!$dbParams['dbpath']) {
                    msgSticker($lang['dbcheck_error'], 'error');
                    return false;
                }
            } else {
                $dbParams['host'] = $save_con['dbhost'];
                $dbParams['user'] = $save_con['dbuser'];
                $dbParams['pass'] = $save_con['dbpasswd'];
                $dbParams['db'] = $save_con['dbname'];
            }
            $sx = NGEngine::getInstance();
            $sx->set('db', new NGPDO($dbParams));
            $sx->set('legacyDB', new NGLegacyDB(false));
            $sx->getLegacyDB()->connect('', '', '');
            $sqlTest = $sx->getLegacyDB();
        } catch (Exception $e) {
            msgSticker($lang['dbcheck_error'], 'error');
            return false;
        }
    }
    $hasSsoConfigChanges = static function (array $newSettings) use ($oldSettings): bool {
        foreach (['sso_enabled', 'sso_domains', 'use_multisite', 'dbtype', 'dbhost', 'dbuser', 'dbpasswd',
            'dbname', 'dbpath', 'prefix', 'uprefix', 'auth_module', 'auth_db'] as $key) {
            if (($oldSettings[$key] ?? '') !== ($newSettings[$key] ?? '')) {
                return true;
            }
        }
        return false;
    };
    $ssoConfigChanged = !$siteId && $hasSsoConfigChanges($save_con);
    if ($ssoSubmitted || (!$siteId && $ssoConfigChanged && ($oldSettings['sso_enabled'] ?? '0') === '1')) {
        if ($save_con['sso_enabled'] === '1' &&
            (empty($_SERVER['HTTPS']) || strtolower((string) $_SERVER['HTTPS']) === 'off')) {
            msg(['type' => 'error', 'text' => $lang['sso_https_required']]);
            return false;
        }
        try {
            if ($save_con['sso_enabled'] === '1') {
                $ssoSites = is_array($GLOBALS['multiconfig'] ?? null) ? $GLOBALS['multiconfig'] : [];
                $save_con['sso_domains'] = ngSSOPrepareConfiguration($save_con, $ssoSites, $ssoMaster);
            }
            if (($oldSettings['sso_enabled'] ?? '0') === '1' && $hasSsoConfigChanges($save_con)) {
                $oldStore = new NGSSOStore(ngSSOConnectDatabase($oldSettings), $oldSettings['prefix'] ?? '');
                $oldStore->revokeAllSessions();
            }
        } catch (Throwable $exception) {
            error_log('SSO configuration failed: ' . get_class($exception) . ' (' . $exception->getCode() . ')');
            msg(['type' => 'error', 'text' => $lang['sso_config_error'], 'info' => $lang['sso_config_error_desc']]);
            return false;
        }
    }
    // Save our UUID or regenerate LOST UUID
    $save_con['UUID'] = $config['UUID'];
    if ($save_con['UUID'] == '') {
        $save_con['UUID'] = md5(mt_rand() . mt_rand()) . md5(mt_rand() . mt_rand());
    }
    // Manage "load_profiler" variable
    $save_con['load_profiler'] = intval($save_con['load_profiler']);
    if (($save_con['load_profiler'] > 0) && ($save_con['load_profiler'] < 86400)) {
        $save_con['load_profiler'] = time() + $save_con['load_profiler'];
    } else {
        $save_con['load_profiler'] = 0;
    }
    // Prepare resulting config content
    $fcData = "<?php\n" . '$config = ' . var_export($save_con, true) . "\n;?>";
    // Try to save config
    $fcHandler = @fopen($configFile, 'w');
    if ($fcHandler) {
        fwrite($fcHandler, $fcData);
        fclose($fcHandler);
        msgSticker($lang['msgo_saved']);
        //msg(array("text" => $lang['msgo_saved']));
    } else {
        msg(['type' => 'error', 'text' => $lang['msge_save_error'], 'info' => $lang['msge_save_error#desc']]);
        return false;
    }
    ngSYSLOG(['plugin' => '#admin', 'item' => 'configuration', 'ds_id' => $id], ['action' => 'saveConfig', 'list' => $fcData], null, [1, '']);
    return true;
}
//
// Show configuration form
function systemConfigEditForm()
{
    global $lang, $AUTH_CAPABILITIES, $PHP_SELF, $twig, $multiconfig, $multiDomainName, $userROW;
    // Check for token
    if (!checkPermission(['plugin' => '#admin', 'item' => 'configuration'], null, 'details')) {
        msg(['type' => 'error', 'text' => $lang['perm.denied']], 1, 1);
        ngSYSLOG(['plugin' => '#admin', 'item' => 'configuration', 'ds_id' => $id], ['action' => 'showConfig'], null, [0, 'SECURITY.PERM']);
        return false;
    }
    $auth_modules = [];
    $auth_dbs = [];
    foreach ($AUTH_CAPABILITIES as $k => $v) {
        if ($v['login']) {
            $auth_modules[$k] = $k;
        }
        if ($v['db']) {
            $auth_dbs[$k] = $k;
        }
    }
    // Determine which config to load
    $siteId = trim($_REQUEST['site_id'] ?? '');
    $configFile = confroot . 'config.php';
    $currentSite = '';
    if ($siteId) {
        // Validate site ID
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $siteId)) {
            msg(['type' => 'error', 'text' => $lang['multisite_invalid_id']]);
            $siteId = '';
        } else {
            // Load multiconfig to check if site exists
            $multiconfig = [];
            if (is_file(confroot . 'multiconfig.php')) {
                include confroot . 'multiconfig.php';
            }
            if (!isset($multiconfig[$siteId])) {
                msg(['type' => 'error', 'text' => $lang['multisite_not_found']]);
                $siteId = '';
            } else {
                // Use site-specific config
                $siteConfigFile = confroot . 'multi/' . $siteId . '/config.php';
                if (is_file($siteConfigFile)) {
                    $configFile = $siteConfigFile;
                    $currentSite = $siteId;
                } else {
                    msg(['type' => 'warning', 'text' => $lang['multisite_config_not_found']]);
                }
            }
        }
    }
    // Load config file from configuration
    // Now in $config we have original version of configuration data
    include $configFile;
    // Load multiconfig if exists
    $multiconfig = [];
    $multimaster = '';
    if (is_file(confroot . 'multiconfig.php')) {
        @include confroot . 'multiconfig.php';
    }
    // UI change: lock selection of auth modules in configuration.
    // Ensure non-empty fallback values so select is not blank.
    $currentAuthModule = (isset($config['auth_module']) && $config['auth_module']) ? $config['auth_module'] : 'basic';
    $currentAuthDB     = (isset($config['auth_db']) && $config['auth_db']) ? $config['auth_db'] : 'basic';
    $auth_modules = [$currentAuthModule => $currentAuthModule];
    $auth_dbs     = [$currentAuthDB => $currentAuthDB];
    $load_profiler = $config['load_profiler'] - time();
    if (($load_profiler < 0) || ($load_profiler > 86400)) {
        $config['load_profiler'] = 0;
    }
    $mConfig = [];
    if (is_array($multiconfig)) {
        foreach ($multiconfig as $k => $v) {
            $v['key'] = $k;
            $mConfig[] = $v;
        }
    }
    // Set default timeZone if it's empty
    if (!$config['timezone']) {
        $config['timezone'] = 'Europe/Moscow';
    }
    // Use a copy of config with sane defaults for template binding
    $cfgForTpl = $config;
    $cfgForTpl['auth_module'] = $currentAuthModule;
    $cfgForTpl['auth_db'] = $currentAuthDB;
    $cfgForTpl['content_format'] = $config['content_format'] ?? (!empty($config['use_bbcodes']) ? 'bbcode' : 'disabled');
    $isMaster = empty($multiDomainName) || $multiDomainName === ($multimaster ?: 'main');
    // Format timezone list with UTC offset
    $timezoneList = [];
    foreach (timezone_identifiers_list() as $timezone) {
        try {
            $dateTime = new DateTime('now', new DateTimeZone($timezone));
            $offset = $dateTime->format('P');
            $displayName = "(UTC{$offset}) " . str_replace('_', ' ', $timezone);
            $timezoneList[$timezone] = $displayName;
        } catch (Exception $e) {
            $timezoneList[$timezone] = $timezone;
        }
    }
    $tVars = [
        //	SYSTEM CONFIG is available via `config` variable
        'config'                => $cfgForTpl,
        'list'                  => [
            'captcha_font' => ListFiles('trash', 'ttf'),
            'wm_font'      => ListFiles('trash', 'ttf'),
            'theme'        => ListFiles('../templates', ''),
            'admin_skin'   => ListFiles('skins', ''),
            'default_lang' => ListFiles('lang', ''),
            'wm_image'     => ListFiles('trash', ['gif', 'png'], 2),
            'auth_module'  => $auth_modules,
            'auth_db'      => $auth_dbs,
            'timezoneList' => $timezoneList,
        ],
        'php_self'              => $PHP_SELF,
        'timestamp_active_now'  => LangDate($config['timestamp_active'], time()),
        'timestamp_updated_now' => LangDate($config['timestamp_updated'], time()),
        'timestamp_admin_news_now' => date($config['timestamp_admin_news'] ?: 'd.m.Y H:i', time()),
        'token'                 => genUToken('admin.configuration'),
        'multiConfig'           => $mConfig,
        'currentSite'           => $currentSite,
        'siteId'                => $siteId,
        'multiDomainName'       => $multiDomainName ?? 'main',
        'isMainSite'            => $isMaster,
        'canManageMultisite'    => $isMaster
            && checkPermission(['plugin' => '#admin', 'item' => 'configuration'], null, 'modify'),
        'canManageSSO'          => $isMaster && !$currentSite && (int) ($userROW['status'] ?? 0) === 1 &&
            checkPermission(['plugin' => '#admin', 'item' => 'configuration'], null, 'modify'),
    ];
    //
    // Fill parameters for multiconfig
    //
    $multiList = [];
    $tmpline = '';
    if (is_array($multiconfig)) {
        foreach ($multiconfig as $mid => $mline) {
            $tmpdom = implode("\n", $mline['domains']);
            $tmpline .= "<tr class='contentEntry1'><td>" . ($mline['active'] ? 'On' : 'Off') . "</td><td>$mid</td><td>" . ($tmpdom ? $tmpdom : '-не указано-') . "</td><td>&nbsp;</td></tr>\n";
        }
    }
    $tvars['vars']['multilist'] = $tmpline;
    $tvars['vars']['defaultSection'] = (isset($_REQUEST['selectedOption']) && $_REQUEST['selectedOption']) ? htmlspecialchars($_REQUEST['selectedOption'], ENT_COMPAT | ENT_HTML401, 'UTF-8') : 'news';
    $xt = $twig->loadTemplate('skins/' . $config['admin_skin'] . '/tpl/configuration.tpl');
    return $xt->render($tVars);
}
//
// Add new multisite
//
function multisiteAdd()
{
    global $lang, $twig, $config, $multiDomainName;
    // Check permissions
    if (!checkPermission(['plugin' => '#admin', 'item' => 'configuration'], null, 'modify')) {
        msg(['type' => 'error', 'text' => $lang['perm.denied']], 1, 1);
        return false;
    }
    // Multisite management is only available on main site
    if (!empty($multiDomainName) && $multiDomainName !== 'main') {
        msg(['type' => 'error', 'text' => $lang['multisite_only_main']]);
        return false;
    }
    // Check for security token
    if ((!isset($_REQUEST['token'])) || ($_REQUEST['token'] != genUToken('admin.multisite'))) {
        msg(['type' => 'error', 'text' => $lang['error.security.token']]);
        return false;
    }
    $siteId = trim($_POST['site_id'] ?? '');
    $domains = trim($_POST['domains'] ?? '');
    $active = intval($_POST['active'] ?? 1);
    $langCode = trim($_POST['lang_code'] ?? 'ru'); // Language code for the site
    $multilangEnabled = intval($_POST['multilang_enabled'] ?? 1); // Enable multilang translations
    // Database configuration
    $dbType = trim($_POST['db_type'] ?? 'shared'); // 'shared' or 'separate'
    $dbConfig = [];
    if ($dbType === 'separate') {
        // Separate database configuration
        $dbConfig = [
            'type' => 'separate',
            'host' => trim($_POST['db_host'] ?? ''),
            'name' => trim($_POST['db_name'] ?? ''),
            'user' => trim($_POST['db_user'] ?? ''),
            'password' => trim($_POST['db_password'] ?? ''),
            'prefix' => trim($_POST['db_prefix_sep'] ?? ''), // Can be empty
        ];
        // Validate required fields
        if (empty($dbConfig['host']) || empty($dbConfig['name']) || empty($dbConfig['user'])) {
            msg(['type' => 'error', 'text' => $lang['multisite_db_required_fields']]);
            return false;
        }
        // Validate prefix if provided
        if (!empty($dbConfig['prefix']) && !preg_match('/^[a-zA-Z0-9_]+$/', $dbConfig['prefix'])) {
            msg(['type' => 'error', 'text' => $lang['multisite_invalid_prefix']]);
            return false;
        }
    } else {
        // Shared database with separate prefix
        $dbPrefix = trim($_POST['db_prefix'] ?? '');
        // Validate db_prefix
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $dbPrefix)) {
            msg(['type' => 'error', 'text' => $lang['multisite_invalid_prefix']]);
            return false;
        }
        $dbConfig = [
            'type' => 'shared',
            'prefix' => $dbPrefix
        ];
    }
    // Validate site ID (only alphanumeric and underscore)
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $siteId)) {
        msg(['type' => 'error', 'text' => $lang['multisite_invalid_id']]);
        return false;
    }
    // Check if prefix already exists in database (only for shared type)
    global $mysql;
    if ($dbType === 'shared') {
        try {
            $testTable = $dbConfig['prefix'] . '_plugins';
            $result = $mysql->select("SHOW TABLES LIKE " . db_squote($testTable));
            if (!empty($result)) {
                msg(['type' => 'error', 'text' => str_replace('{prefix}', $dbConfig['prefix'], $lang['multisite_prefix_exists'])]);
                return false;
            }
        } catch (Exception $e) {
            // Continue if table check fails
        }
    }
    // Parse domains (one per line)
    $domainList = array_filter(array_map('trim', explode("\n", str_replace("\r", "", $domains))));
    if (empty($domainList)) {
        msg(['type' => 'error', 'text' => $lang['multisite_no_domains']]);
        return false;
    }
    // Load current multiconfig
    $multiconfig = [];
    $multimaster = 'main';
    if (is_file(confroot . 'multiconfig.php')) {
        include confroot . 'multiconfig.php';
    }
    // Ensure main site exists in multiconfig with current domain
    if (!isset($multiconfig['main']) || empty($multiconfig['main']['domains'])) {
        // Extract domain from config home_url
        $mainDomain = parse_url($config['home_url'], PHP_URL_HOST);
        if (!$mainDomain) {
            $mainDomain = $_SERVER['HTTP_HOST'] ?? 'localhost';
        }
        $multiconfig['main'] = [
            'domains' => [$mainDomain],
            'active' => 1
        ];
    }
    // Check if site already exists
    if (isset($multiconfig[$siteId])) {
        msg(['type' => 'error', 'text' => $lang['multisite_already_exists']]);
        return false;
    }
    // Test connection to separate database if needed
    if ($dbType === 'separate') {
        // Check: same host + same db name + same prefix as main site = literally the same tables
        $sameAsMain = (
            ($dbConfig['host'] === $config['dbhost']) &&
            ($dbConfig['name'] === $config['dbname']) &&
            ($dbConfig['prefix'] === $config['prefix'])
        );
        if ($sameAsMain) {
            msg(['type' => 'error', 'text' => $lang['multisite_same_as_main'] ?? 'Отдельная БД совпадает с основной (одинаковые хост, имя БД и префикс). Используйте тип «Общая база данных» или укажите другой префикс / другую базу.']);
            return false;
        }
        try {
            // Try to connect to the separate database
            $testConnection = new mysqli(
                $dbConfig['host'],
                $dbConfig['user'],
                $dbConfig['password'],
                $dbConfig['name']
            );
            if ($testConnection->connect_error) {
                msg(['type' => 'error', 'text' => str_replace('{error}', $testConnection->connect_error, $lang['multisite_db_error'])]);
                return false;
            }
            // If same host+db but different prefix — warn that it works like shared mode
            if (($dbConfig['host'] === $config['dbhost']) && ($dbConfig['name'] === $config['dbname'])) {
                msg(['type' => 'info', 'text' => $lang['multisite_same_db_diff_prefix'] ?? 'Внимание: используется та же физическая БД что и у основного сайта, но с другим префиксом. Это эквивалентно режиму «Общая база данных».']);
            }
            // Check if prefix already exists in that database
            if (!empty($dbConfig['prefix'])) {
                $testTable = $dbConfig['prefix'] . '_plugins';
                $checkResult = $testConnection->query("SHOW TABLES LIKE '" . $testConnection->real_escape_string($testTable) . "'");
                if ($checkResult && $checkResult->num_rows > 0) {
                    $testConnection->close();
                    msg(['type' => 'error', 'text' => str_replace('{prefix}', $dbConfig['prefix'], $lang['multisite_prefix_exists'] ?? 'Таблицы с префиксом {prefix} уже существуют в целевой БД.')]);
                    return false;
                }
            }
            // Connection test passed
            $testConnection->close();
            msg(['type' => 'info', 'text' => $lang['multisite_db_test_success']]);
        } catch (Exception $e) {
            msg(['type' => 'error', 'text' => str_replace('{error}', $e->getMessage(), $lang['multisite_db_error'])]);
            return false;
        }
    }
    // Add new site to config
    $multiconfig[$siteId] = [
        'domains' => $domainList,
        'active' => $active,
        'lang' => $langCode,  // Add language code
        'multilang_enabled' => $multilangEnabled,  // Enable/disable translations
        'db' => $dbConfig  // Add database configuration
    ];
    // Save multiconfig.php
    $configContent = "<?php\n\n";
    $configContent .= "// Multisite configuration\n";
    $configContent .= "// Generated: " . date('Y-m-d H:i:s') . "\n\n";
    $configContent .= '$multimaster = ' . var_export($multimaster, true) . ";\n\n";
    $configContent .= '$multiconfig = ' . var_export($multiconfig, true) . ";\n";
    if (!@file_put_contents(confroot . 'multiconfig.php', $configContent)) {
        msg(['type' => 'error', 'text' => $lang['multisite_save_error']]);
        return false;
    }
    // Create config directory for new site
    $siteConfigDir = confroot . 'multi/' . $siteId;
    if (!is_dir($siteConfigDir)) {
        if (!@mkdir($siteConfigDir, 0755, true)) {
            msg(['type' => 'warning', 'text' => $lang['multisite_mkdir_error']]);
        }
    }
    // Copy all configuration files to new site
    if (is_dir($siteConfigDir)) {
        $configFiles = [
            'config.php',
            'plugdata.php',
            'cron.php',
            'perm.default.php',
            'perm.rules.php',
            'rewrite.php',
            'urlconf.php',
            'robots.txt'
        ];
        foreach ($configFiles as $file) {
            if (is_file(confroot . $file)) {
                @copy(confroot . $file, $siteConfigDir . '/' . $file);
            }
        }
        // Copy extras directory with plugin settings
        if (is_dir(confroot . 'extras')) {
            $extrasSource = confroot . 'extras';
            $extrasTarget = $siteConfigDir . '/extras';
            // Recursive copy function
            $copyDir = function ($src, $dst) use (&$copyDir) {
                if (!is_dir($dst)) {
                    @mkdir($dst, 0755, true);
                }
                $files = @scandir($src);
                if ($files) {
                    foreach ($files as $file) {
                        if ($file != '.' && $file != '..') {
                            if (is_dir($src . '/' . $file)) {
                                $copyDir($src . '/' . $file, $dst . '/' . $file);
                            } else {
                                @copy($src . '/' . $file, $dst . '/' . $file);
                            }
                        }
                    }
                }
            };
            $copyDir($extrasSource, $extrasTarget);
        }
        // Create minimal plugins.php for new multisite (only essential plugins)
        $minimalPlugins = [
            'active' => [
                'auth_basic' => 'auth_basic',
                'ng-helpers' => 'ng-helpers',
                'uprofile' => 'uprofile',
            ],
            'actions' => [
                'auth' => [
                    'auth_basic' => 'auth_basic/auth_basic.php',
                ],
                'core' => [
                    'ng-helpers' => 'ng-helpers/src/helpers.php',
                ],
                'ppages' => [
                    'uprofile' => 'uprofile/uprofile.php',
                ],
                'rpc' => [
                    'uprofile' => 'uprofile/uprofile.php',
                ],
            ],
            'installed' => [
                'auth_basic' => 1,
                'ng-helpers' => 1,
                'uprofile' => 1,
            ],
        ];
        $pluginsContent = "<?php \$array = " . var_export($minimalPlugins, true) . ";\n";
        @file_put_contents($siteConfigDir . '/plugins.php', $pluginsContent);
        // Create upload directories for multisite
        $uploadsBasePath = rtrim($config['images_dir'], '/\\');
        $uploadsBasePath = dirname($uploadsBasePath); // Go from /uploads/images to /uploads
        $multisiteUploadsPath = $uploadsBasePath . '/multi/' . $siteId;
        $uploadDirs = ['avatars', 'files', 'dsn', 'images'];
        foreach ($uploadDirs as $dir) {
            $dirPath = $multisiteUploadsPath . '/' . $dir;
            if (!is_dir($dirPath)) {
                @mkdir($dirPath, 0755, true);
            }
        }
        // Update config.php with new db settings, URLs and title
        $configFile = $siteConfigDir . '/config.php';
        if (is_file($configFile)) {
            $configContent = file_get_contents($configFile);
            // Update database configuration based on type
            if ($dbType === 'separate') {
                // Separate database
                $configContent = preg_replace(
                    "/'dbhost'\s*=>\s*'[^']*'/",
                    "'dbhost' => '{$dbConfig['host']}'",
                    $configContent
                );
                $configContent = preg_replace(
                    "/'dbname'\s*=>\s*'[^']*'/",
                    "'dbname' => '{$dbConfig['name']}'",
                    $configContent
                );
                $configContent = preg_replace(
                    "/'dbuser'\s*=>\s*'[^']*'/",
                    "'dbuser' => '{$dbConfig['user']}'",
                    $configContent
                );
                $configContent = preg_replace(
                    "/'dbpasswd'\s*=>\s*'[^']*'/",
                    "'dbpasswd' => '{$dbConfig['password']}'",
                    $configContent
                );
                $configContent = preg_replace(
                    "/'prefix'\s*=>\s*'[^']*'/",
                    "'prefix' => '{$dbConfig['prefix']}'",
                    $configContent
                );
            } else {
                // Shared database with prefix
                $configContent = preg_replace(
                    "/'prefix'\s*=>\s*'[^']*'/",
                    "'prefix' => '{$dbConfig['prefix']}'",
                    $configContent
                );
            }
            // Also update uprefix if it is explicitly present in the config
            // (by default uprefix == prefix; without this fix shared-type multisite
            //  keeps pointing at the main site's users table)
            $configContent = preg_replace(
                "/'uprefix'\s*=>\s*'[^']*'/",
                "'uprefix' => '{$dbConfig['prefix']}'",
                $configContent
            );
            // Update URLs (use first domain from list)
            $firstDomain = $domainList[0];
            $siteUrl = 'http://' . $firstDomain;
            $configContent = preg_replace(
                "/'home_url'\s*=>\s*'[^']*'/",
                "'home_url' => '{$siteUrl}'",
                $configContent
            );
            $configContent = preg_replace(
                "/'admin_url'\s*=>\s*'[^']*'/",
                "'admin_url' => '{$siteUrl}/engine'",
                $configContent
            );
            // Update title (use site_id as title)
            $configContent = preg_replace(
                "/'home_title'\s*=>\s*'[^']*'/",
                "'home_title' => '{$siteId}'",
                $configContent
            );
            // Enable multisite mode in the generated config
            $configContent = preg_replace(
                "/'use_multisite'\s*=>\s*'[^']*'/",
                "'use_multisite' => '1'",
                $configContent
            );
            // Get uploads base path from config
            $uploadsBasePath = rtrim($config['images_dir'], '/\\');
            $uploadsBasePath = dirname($uploadsBasePath); // Go from /uploads/images to /uploads
            $multisiteUploadsDir = $uploadsBasePath . '/multi/' . $siteId;
            // Update upload URLs and directories (avatars, files, attach, images)
            $configContent = preg_replace(
                "/'avatars_url'\s*=>\s*'[^']*'/",
                "'avatars_url' => '{$siteUrl}/uploads/multi/{$siteId}/avatars'",
                $configContent
            );
            $configContent = preg_replace(
                "/'avatars_dir'\s*=>\s*'[^']*'/",
                "'avatars_dir' => '{$multisiteUploadsDir}/avatars/'",
                $configContent
            );
            $configContent = preg_replace(
                "/'files_url'\s*=>\s*'[^']*'/",
                "'files_url' => '{$siteUrl}/uploads/multi/{$siteId}/files'",
                $configContent
            );
            $configContent = preg_replace(
                "/'files_dir'\s*=>\s*'[^']*'/",
                "'files_dir' => '{$multisiteUploadsDir}/files/'",
                $configContent
            );
            $configContent = preg_replace(
                "/'attach_url'\s*=>\s*'[^']*'/",
                "'attach_url' => '{$siteUrl}/uploads/multi/{$siteId}/dsn'",
                $configContent
            );
            $configContent = preg_replace(
                "/'attach_dir'\s*=>\s*'[^']*'/",
                "'attach_dir' => '{$multisiteUploadsDir}/dsn/'",
                $configContent
            );
            $configContent = preg_replace(
                "/'images_url'\s*=>\s*'[^']*'/",
                "'images_url' => '{$siteUrl}/uploads/multi/{$siteId}/images'",
                $configContent
            );
            $configContent = preg_replace(
                "/'images_dir'\s*=>\s*'[^']*'/",
                "'images_dir' => '{$multisiteUploadsDir}/images/'",
                $configContent
            );
            if (file_put_contents($configFile, $configContent) === false) {
                msg(['type' => 'error', 'text' => str_replace('{file}', $configFile, $lang['multisite_config_write_error'] ?? 'Не удалось записать файл конфигурации {file}. Проверьте права доступа.')]);
                return false;
            }
        }
    }
    // Create clean database tables from template (engine/trash/tables.sql)
    try {
        global $mysql, $config;
        // Determine target database connection and prefix
        if ($dbType === 'separate') {
            // Create new connection for separate database
            $targetMysql = new mysqli(
                $dbConfig['host'],
                $dbConfig['user'],
                $dbConfig['password'],
                $dbConfig['name']
            );
            if ($targetMysql->connect_error) {
                msg(['type' => 'error', 'text' => str_replace('{error}', $targetMysql->connect_error, $lang['multisite_db_error'])]);
                return false;
            }
            $targetMysql->set_charset('utf8mb4');
            $targetPrefix = !empty($dbConfig['prefix']) ? $dbConfig['prefix'] : '';
        } else {
            // Use main database connection
            $targetMysql = $mysql;
            $targetPrefix = $dbConfig['prefix'];
        }
        // Load MAIN site config to get source prefix
        $mainConfigFile = root . 'conf/config.php';
        if (is_file($mainConfigFile)) {
            // Save current config, load main config temporarily
            $currentConfig = $config;
            include $mainConfigFile;
            $sourcePrefix = $config['prefix'];
            $config = $currentConfig; // Restore current config
        } else {
            $sourcePrefix = 'ng'; // Default fallback
        }
        // Load SQL template
        $sqlFile = dirname(__DIR__) . '/trash/tables.sql'; // engine/trash/tables.sql
        if (!file_exists($sqlFile)) {
            msg(['type' => 'error', 'text' => str_replace('{file}', $sqlFile, $lang['multisite_sql_template_not_found'])]);
            msg(['type' => 'info', 'text' => str_replace('{dir}', __DIR__, $lang['multisite_current_dir'])]);
            if ($dbType === 'separate') {
                $targetMysql->close();
            }
            return false;
        }
        $sqlContent = file_get_contents($sqlFile);
        if ($sqlContent === false) {
            msg(['type' => 'error', 'text' => $lang['multisite_sql_read_error']]);
            if ($dbType === 'separate') {
                $targetMysql->close();
            }
            return false;
        }
        // Split SQL by semicolon (simple approach like install.php)
        $dbsql = explode(';', $sqlContent);
        $createdCount = 0;
        $failedTables = [];
        $createdTables = [];
        // Create tables (same logic as install.php)
        for ($i = 0; $i < count($dbsql); $i++) {
            $prefixedTable = $targetPrefix ? $targetPrefix . '_' : '';
            $dbCreateString = str_replace('XPREFIX_', $prefixedTable, $dbsql[$i]);
            if (!trim($dbCreateString)) {
                continue;
            }
            // Check if this is a CREATE TABLE statement
            if (preg_match('/CREATE TABLE `(.+?)`/', $dbCreateString, $match)) {
                $tname = $match[1];
                if ($dbType === 'separate') {
                    // Use mysqli for separate database
                    $result = $targetMysql->query($dbCreateString);
                    if (!$result) {
                        $failedTables[] = $tname . ': ' . $targetMysql->error;
                    } else {
                        $createdCount++;
                        $createdTables[] = $tname;
                    }
                } else {
                    // Use existing $mysql object for shared database
                    $mysql->query($dbCreateString);
                    if ($mysql->db_errno()) {
                        $failedTables[] = $tname . ': ' . $mysql->db_error();
                    } else {
                        $createdCount++;
                        $createdTables[] = $tname;
                    }
                }
            }
        }
        // Verify tables were actually created
        if ($createdCount > 0) {
            $prefixPattern = $targetPrefix ? $targetPrefix . '_%' : '%';
            if ($dbType === 'separate') {
                // Use mysqli for separate database
                $verifyResult = $targetMysql->query("SHOW TABLES LIKE '{$prefixPattern}'");
                $actualCount = $verifyResult ? $verifyResult->num_rows : 0;
            } else {
                // Use existing $mysql for shared database
                $verifyResult = $mysql->select("SHOW TABLES LIKE " . db_squote($prefixPattern));
                $actualCount = count($verifyResult);
            }
            if ($actualCount > 0) {
                msg(['type' => 'info', 'text' => str_replace(['{count}', '{attempts}'], [$actualCount, $createdCount], $lang['multisite_tables_created'])]);
            } else {
                msg(['type' => 'error', 'text' => $lang['multisite_tables_not_created']]);
                if (!empty($createdTables)) {
                    msg(['type' => 'info', 'text' => str_replace('{tables}', implode(', ', array_slice($createdTables, 0, 5)), $lang['multisite_attempt_create'])]);
                }
                if ($dbType === 'separate') {
                    $targetMysql->close();
                }
                return false; // Stop if no tables created
            }
        } else {
            msg(['type' => 'error', 'text' => $lang['multisite_sql_create_failed']]);
            if ($dbType === 'separate') {
                $targetMysql->close();
            }
            return false; // Stop if no CREATE TABLE statements found
        }
        if (!empty($failedTables)) {
            $errors = implode(' | ', array_slice($failedTables, 0, 3)) . (count($failedTables) > 3 ? '...' : '');
            msg(['type' => 'warning', 'text' => str_replace('{errors}', $errors, $lang['multisite_table_errors'])]);
        }
        // Copy admin user from main site
        try {
            $sourceUsersTable = $sourcePrefix . '_users';
            $targetUsersTableName = $targetPrefix ? $targetPrefix . '_users' : 'users';
            // Get target table structure to filter fields
            $targetColumns = [];
            if ($dbType === 'separate') {
                $columnsResult = $targetMysql->query("SHOW COLUMNS FROM `{$targetUsersTableName}`");
                if ($columnsResult) {
                    while ($col = $columnsResult->fetch_assoc()) {
                        $targetColumns[] = $col['Field'];
                    }
                }
            } else {
                $columnsResult = $mysql->select("SHOW COLUMNS FROM `{$targetUsersTableName}`");
                foreach ($columnsResult as $col) {
                    $targetColumns[] = $col['Field'];
                }
            }
            // Find admin user (status = 1) from main database
            $adminResult = $mysql->select("SELECT * FROM `{$sourceUsersTable}` WHERE `status` = 1 LIMIT 1");
            if (!empty($adminResult)) {
                $admin = $adminResult[0];
                // Build a clean admin record — only copy essential auth fields,
                // reset session/activation fields to ensure working login on new site.
                $cleanAdmin = [
                    'name'       => $admin['name'],
                    'mail'       => $admin['mail'] ?? '',
                    'pass'       => $admin['pass'] ?? '',
                    'status'     => 1,            // super admin — cannot be deleted
                    'reg'        => time(),
                    'last'       => 0,
                    'news'       => 0,
                    'where_from' => $admin['where_from'] ?? '',
                    'info'       => $admin['info'] ?? '',
                    'avatar'     => '',           // no avatar on new site
                    'activation' => '',           // empty = active, no email confirmation needed
                    'authcookie' => '',           // force re-login
                    'newpw'      => '',
                    'ip'         => '',
                ];
                // Keep only fields that exist in the target table
                $filteredAdmin = array_intersect_key($cleanAdmin, array_flip($targetColumns));
                if (!empty($filteredAdmin)) {
                    // Check if admin already exists in target DB
                    $adminExists = false;
                    if ($dbType === 'separate') {
                        $checkResult = $targetMysql->query("SELECT COUNT(*) as cnt FROM `{$targetUsersTableName}` WHERE `status` = 1");
                        $checkRow = $checkResult ? $checkResult->fetch_assoc() : null;
                        $adminExists = $checkRow && $checkRow['cnt'] > 0;
                    } else {
                        $checkResult = $mysql->select("SELECT COUNT(*) as cnt FROM `{$targetUsersTableName}` WHERE `status` = 1");
                        $adminExists = !empty($checkResult) && $checkResult[0]['cnt'] > 0;
                    }
                    if ($adminExists) {
                        msg(['type' => 'info', 'text' => $lang['multisite_admin_already_exists'] ?? 'Администратор уже существует в целевой БД']);
                    } else {
                        // Insert clean admin record
                        if ($dbType === 'separate') {
                            $fields = array_keys($filteredAdmin);
                            $values = array_map(function ($v) use ($targetMysql) {
                                return $v === null ? 'NULL' : "'" . $targetMysql->real_escape_string((string)$v) . "'";
                            }, array_values($filteredAdmin));
                            $insertSQL = "INSERT INTO `{$targetUsersTableName}` (`" . implode('`, `', $fields) . "`) VALUES (" . implode(', ', $values) . ")";
                            $targetMysql->query($insertSQL);
                            if ($targetMysql->error) {
                                msg(['type' => 'warning', 'text' => str_replace('{error}', $targetMysql->error, $lang['multisite_admin_insert_error'])]);
                            } else {
                                msg(['type' => 'info', 'text' => str_replace('{name}', $admin['name'], $lang['multisite_admin_copied'])]);
                            }
                        } else {
                            $fields = array_keys($filteredAdmin);
                            $values = array_map(fn($v) => $v === null ? 'NULL' : db_squote($v), array_values($filteredAdmin));
                            $insertSQL = "INSERT INTO `{$targetUsersTableName}` (`" . implode('`, `', $fields) . "`) VALUES (" . implode(', ', $values) . ")";
                            $mysql->query($insertSQL);
                            if ($mysql->db_errno()) {
                                msg(['type' => 'warning', 'text' => str_replace('{error}', $mysql->db_error(), $lang['multisite_admin_insert_error'])]);
                            } else {
                                msg(['type' => 'info', 'text' => str_replace('{name}', $admin['name'], $lang['multisite_admin_copied'])]);
                            }
                        }
                    }
                } else {
                    msg(['type' => 'warning', 'text' => $lang['multisite_no_compat_fields']]);
                }
            } else {
                msg(['type' => 'warning', 'text' => $lang['multisite_admin_not_found']]);
            }
        } catch (Exception $e) {
            msg(['type' => 'warning', 'text' => str_replace('{error}', $e->getMessage(), $lang['multisite_admin_copy_error'])]);
        }
        // Close separate database connection if used
        if ($dbType === 'separate' && isset($targetMysql)) {
            $targetMysql->close();
        }
    } catch (Exception $e) {
        msg(['type' => 'error', 'text' => str_replace('{error}', $e->getMessage(), $lang['multisite_db_creation_error'])]);
        if ($dbType === 'separate' && isset($targetMysql)) {
            $targetMysql->close();
        }
        return false;
    }
    // Create OSPanel structure for multisite domain
    if (DIRECTORY_SEPARATOR == '\\' && !empty($domainList)) {
        // Windows environment - create junction links for each domain
        $baseDir = dirname(dirname(dirname(__DIR__))); // Go up to /home/it parent
        $itPath = $baseDir;
        foreach ($domainList as $domain) {
            $domainPath = dirname($baseDir) . DIRECTORY_SEPARATOR . $domain;
            // Create junction link if not exists
            if (!file_exists($domainPath)) {
                // Using exec to create junction
                $command = 'mklink /J "' . $domainPath . '" "' . $itPath . '"';
                @exec($command, $output, $returnCode);
                if ($returnCode === 0) {
                    // Create .osp directory and project.ini
                    $ospDir = $domainPath . DIRECTORY_SEPARATOR . '.osp';
                    if (!is_dir($ospDir)) {
                        @mkdir($ospDir, 0755, true);
                    }
                    $projectIni = "[{$domain}]\n\nphp_engine = PHP-8.3\n";
                    @file_put_contents($ospDir . DIRECTORY_SEPARATOR . 'project.ini', $projectIni);
                    msg(['type' => 'info', 'text' => str_replace('{domain}', $domain, $lang['multisite_ospanel_created'])]);
                } else {
                    msg(['type' => 'warning', 'text' => str_replace('{domain}', $domain, $lang['multisite_ospanel_failed'])]);
                }
            }
        }
    }
    msgSticker($lang['multisite_added']);
    return true;
}
//
// Delete multisite
//
function multisiteDelete()
{
    global $lang, $multiDomainName;
    // Check permissions
    if (!checkPermission(['plugin' => '#admin', 'item' => 'configuration'], null, 'modify')) {
        msg(['type' => 'error', 'text' => $lang['perm.denied']], 1, 1);
        return false;
    }
    // Multisite management is only available on main site
    if (!empty($multiDomainName) && $multiDomainName !== 'main') {
        msg(['type' => 'error', 'text' => $lang['multisite_only_main']]);
        return false;
    }
    // Check for security token
    if ((!isset($_REQUEST['token'])) || ($_REQUEST['token'] != genUToken('admin.multisite'))) {
        msg(['type' => 'error', 'text' => $lang['error.security.token']]);
        return false;
    }
    $siteId = trim($_GET['site_id'] ?? '');
    // Load current multiconfig
    $multiconfig = [];
    $multimaster = 'main';
    if (is_file(confroot . 'multiconfig.php')) {
        include confroot . 'multiconfig.php';
    }
    // Ensure main site exists in multiconfig with current domain
    global $config;
    if (!isset($multiconfig['main']) || empty($multiconfig['main']['domains'])) {
        // Extract domain from config home_url
        $mainDomain = parse_url($config['home_url'], PHP_URL_HOST);
        if (!$mainDomain) {
            $mainDomain = $_SERVER['HTTP_HOST'] ?? 'localhost';
        }
        $multiconfig['main'] = [
            'domains' => [$mainDomain],
            'active' => 1
        ];
    }
    // Check if site exists
    if (!isset($multiconfig[$siteId])) {
        msg(['type' => 'error', 'text' => $lang['multisite_not_found']]);
        return false;
    }
    // Don't allow deleting master site
    if ($siteId == $multimaster) {
        msg(['type' => 'error', 'text' => $lang['multisite_cannot_delete_master']]);
        return false;
    }
    // Delete all database tables with this site's prefix
    try {
        // Load site config to get db prefix
        $siteConfigFile = confroot . 'multi/' . $siteId . '/config.php';
        if (is_file($siteConfigFile)) {
            // Read config to get prefix
            $siteConfig = [];
            include $siteConfigFile;
            $sitePrefix = $siteConfig['prefix'] ?? $siteId;
            global $mysql;
            // Get all tables with this prefix
            $result = $mysql->select("SHOW TABLES LIKE " . db_squote($sitePrefix . '_%'));
            $droppedCount = 0;
            foreach ($result as $row) {
                $tableName = reset($row);
                try {
                    $mysql->query("DROP TABLE IF EXISTS `{$tableName}`");
                    $droppedCount++;
                } catch (Exception $e) {
                    // Continue even if one table fails
                }
            }
            if ($droppedCount > 0) {
                msg(['type' => 'info', 'text' => str_replace('{count}', $droppedCount, $lang['multisite_tables_dropped'])]);
            }
        }
        // Delete config directory
        if (is_dir(confroot . 'multi/' . $siteId)) {
            $deleteDir = function ($dir) use (&$deleteDir) {
                if (!is_dir($dir)) return;
                $files = array_diff(scandir($dir), ['.', '..']);
                foreach ($files as $file) {
                    $path = $dir . '/' . $file;
                    is_dir($path) ? $deleteDir($path) : @unlink($path);
                }
                @rmdir($dir);
            };
            $deleteDir(confroot . 'multi/' . $siteId);
        }
    } catch (Exception $e) {
        msg(['type' => 'warning', 'text' => str_replace('{error}', $e->getMessage(), $lang['multisite_delete_error'])]);
    }
    // Remove site from config
    unset($multiconfig[$siteId]);
    // Save multiconfig.php
    $configContent = "<?php\n\n";
    $configContent .= "// Multisite configuration\n";
    $configContent .= "// Generated: " . date('Y-m-d H:i:s') . "\n\n";
    $configContent .= '$multimaster = ' . var_export($multimaster, true) . ";\n\n";
    $configContent .= '$multiconfig = ' . var_export($multiconfig, true) . ";\n";
    if (!@file_put_contents(confroot . 'multiconfig.php', $configContent)) {
        msg(['type' => 'error', 'text' => $lang['multisite_save_error']]);
        return false;
    }
    msgSticker($lang['multisite_deleted']);
    return true;
}
//
// Show multisite management page
//
function multisiteManage()
{
    global $lang, $twig, $config, $PHP_SELF, $multiDomainName;
    // Check permissions
    if (!checkPermission(['plugin' => '#admin', 'item' => 'configuration'], null, 'details')) {
        msg(['type' => 'error', 'text' => $lang['perm.denied']], 1, 1);
        return false;
    }
    // Multisite management is only available on main site
    if (!empty($multiDomainName) && $multiDomainName !== 'main') {
        msg(['type' => 'error', 'text' => $lang['multisite_only_main']]);
        return false;
    }
    // Load multiconfig
    $multiconfig = [];
    $multimaster = 'main';
    if (is_file(confroot . 'multiconfig.php')) {
        include confroot . 'multiconfig.php';
    }
    // Ensure main site exists in multiconfig with current domain
    if (!isset($multiconfig['main']) || empty($multiconfig['main']['domains'])) {
        // Extract domain from config home_url
        $mainDomain = parse_url($config['home_url'], PHP_URL_HOST);
        if (!$mainDomain) {
            $mainDomain = $_SERVER['HTTP_HOST'] ?? 'localhost';
        }
        $multiconfig['main'] = [
            'domains' => [$mainDomain],
            'active' => 1
        ];
        // Save updated multiconfig.php
        $configContent = "<?php\n\n";
        $configContent .= "// Multisite configuration\n";
        $configContent .= "// Generated: " . date('Y-m-d H:i:s') . "\n\n";
        $configContent .= '$multimaster = ' . var_export($multimaster, true) . ";\n\n";
        $configContent .= '$multiconfig = ' . var_export($multiconfig, true) . ";\n";
        @file_put_contents(confroot . 'multiconfig.php', $configContent);
    }
    $mConfig = [];
    if (is_array($multiconfig)) {
        foreach ($multiconfig as $k => $v) {
            $v['key'] = $k;
            $v['is_master'] = ($k == $multimaster);
            $mConfig[] = $v;
        }
    }
    $tVars = [
        'multiConfig' => $mConfig,
        'multimaster' => $multimaster,
        'token' => genUToken('admin.multisite'),
        'php_self' => $PHP_SELF,
        'lang' => $lang,
    ];
    $xt = $twig->loadTemplate('skins/' . $config['admin_skin'] . '/tpl/multisite.tpl');
    return $xt->render($tVars);
}
//
// Toggle multisite status
//
function multisiteToggle()
{
    global $lang, $multiDomainName;
    // Check permissions
    if (!checkPermission(['plugin' => '#admin', 'item' => 'configuration'], null, 'modify')) {
        msg(['type' => 'error', 'text' => $lang['perm.denied']], 1, 1);
        return false;
    }
    // Multisite management is only available on main site
    if (!empty($multiDomainName) && $multiDomainName !== 'main') {
        msg(['type' => 'error', 'text' => $lang['multisite_only_main']]);
        return false;
    }
    // Check for security token
    if ((!isset($_REQUEST['token'])) || ($_REQUEST['token'] != genUToken('admin.multisite'))) {
        msg(['type' => 'error', 'text' => $lang['error.security.token']]);
        return false;
    }
    $siteId = trim($_GET['site_id'] ?? '');
    // Load current multiconfig
    $multiconfig = [];
    $multimaster = 'main';
    if (is_file(confroot . 'multiconfig.php')) {
        include confroot . 'multiconfig.php';
    }
    // Ensure main site exists in multiconfig with current domain
    global $config;
    if (!isset($multiconfig['main']) || empty($multiconfig['main']['domains'])) {
        // Extract domain from config home_url
        $mainDomain = parse_url($config['home_url'], PHP_URL_HOST);
        if (!$mainDomain) {
            $mainDomain = $_SERVER['HTTP_HOST'] ?? 'localhost';
        }
        $multiconfig['main'] = [
            'domains' => [$mainDomain],
            'active' => 1
        ];
    }
    // Check if site exists
    if (!isset($multiconfig[$siteId])) {
        msg(['type' => 'error', 'text' => $lang['multisite_not_found']]);
        return false;
    }
    // Toggle active status
    $multiconfig[$siteId]['active'] = empty($multiconfig[$siteId]['active']) ? 1 : 0;
    // Save multiconfig.php
    $configContent = "<?php\n\n";
    $configContent .= "// Multisite configuration\n";
    $configContent .= "// Generated: " . date('Y-m-d H:i:s') . "\n\n";
    $configContent .= '$multimaster = ' . var_export($multimaster, true) . ";\n\n";
    $configContent .= '$multiconfig = ' . var_export($multiconfig, true) . ";\n";
    if (!@file_put_contents(confroot . 'multiconfig.php', $configContent)) {
        msg(['type' => 'error', 'text' => $lang['multisite_save_error']]);
        return false;
    }
    msgSticker($lang['multisite_toggled']);
    return true;
}
//
//
// Check if SAVE is requested and SAVE was successfull
if (isset($_REQUEST['subaction']) && ($_REQUEST['subaction'] == 'save') && ($_SERVER['REQUEST_METHOD'] == 'POST') && systemConfigSave()) {
    @include confroot . 'config.php';
    // Clear cache
    if (isset($_REQUEST['clear_cache']) && $_REQUEST['clear_cache'] == '1') {
        // Clear all cache for all multisites (Twig, plugins, auth, etc.)
        if (function_exists('clearAllCache')) {
            clearAllCache('all');
        } else {
            // Fallback: clear Twig cache only
            if (function_exists('clearTwigCache')) {
                clearTwigCache('all');
            }
            // Clear other cache files in root cache directory (old behavior)
            $cacheDir = root . 'cache/';
            if (is_dir($cacheDir)) {
                $files = glob($cacheDir . '*');
                foreach ($files as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                    }
                }
            }
        }
    }
    // Redirect to refresh page with new skin
    if (isset($_REQUEST['redirect']) && $_REQUEST['redirect']) {
        header('Location: ' . $_REQUEST['redirect']);
        exit;
    }
}
// Handle multisite actions
if (isset($_REQUEST['action'])) {
    switch ($_REQUEST['action']) {
        case 'multisite_manage':
            $main_admin = multisiteManage();
            break;
        case 'multisite_add':
            if ($_SERVER['REQUEST_METHOD'] == 'POST') {
                $addResult = multisiteAdd();
                if ($addResult !== false) {
                    header('Location: admin.php?mod=configuration&action=multisite_manage');
                    exit;
                }
                // On error: fall through to render the page with error messages
                $main_admin = multisiteManage();
            }
            break;
        case 'multisite_delete':
            multisiteDelete();
            header('Location: admin.php?mod=configuration&action=multisite_manage');
            exit;
        case 'multisite_toggle':
            multisiteToggle();
            header('Location: admin.php?mod=configuration&action=multisite_manage');
            exit;
    }
}
// Show configuration form
if (!isset($main_admin)) {
    $main_admin = systemConfigEditForm();
}
