<?php
//
// Copyright (C) 2006-2017 Next Generation CMS (http://ngcms.org/)
// Name: dbo.php
// Description: Database managment
// Author: Vitaly Ponomarev, Alexey Zinchenko
//
// Protect against hack attempts
if (!defined('NGCMS')) {
    exit('HAL');
}
// Load language
LoadLang('dbo', 'admin', 'dbo');
function ParseQueries($sql)
{
    $matches = [];
    $output = [];
    $queries = explode(';', $sql);
    $query_count = count($queries);
    unset($sql);
    for ($i = 0; $i < $query_count; $i++) {
        if (($i != ($query_count - 1)) || (strlen($queries[$i]) > 0)) {
            $total_quotes = preg_match_all("/'/", $queries[$i], $matches);
            $escaped_quotes = preg_match_all("/(?<!\\\\)(\\\\\\\\)*\\\\'/", $queries[$i], $matches);
            $unescaped_quotes = $total_quotes - $escaped_quotes;
            if (($unescaped_quotes % 2) == 0) {
                $output[] = $queries[$i];
                $queries[$i] = '';
            } else {
                $temp = $queries[$i] . ';';
                $queries[$i] = '';
                $complete_stmt = false;
                for ($j = $i + 1; (!$complete_stmt && ($j < $query_count)); $j++) {
                    $total_quotes = preg_match_all("/'/", $queries[$j], $matches);
                    $escaped_quotes = preg_match_all("/(?<!\\\\)(\\\\\\\\)*\\\\'/", $queries[$j], $matches);
                    $unescaped_quotes = $total_quotes - $escaped_quotes;
                    if (($unescaped_quotes % 2) == 1) {
                        $output[] = $temp . $queries[$j];
                        $queries[$j] = '';
                        $temp = '';
                        $complete_stmt = true;
                        $i = $j;
                    } else {
                        $temp .= $queries[$j] . ';';
                        $queries[$j] = '';
                    }
                }
            }
        }
    }
    return $output;
}
//
// Modify data request
function systemDboModify()
{
    global $config, $lang, $catz, $notify;
    $db = NGEngine::getInstance()->getDB();
    // Check for permissions
    if (!checkPermission(['plugin' => '#admin', 'item' => 'dbo'], null, 'modify')) {
        msg(['type' => 'error', 'text' => $lang['perm.denied']], 1, 1);
        ngSYSLOG(['plugin' => '#admin', 'item' => 'dbo', 'ds_id' => 0], ['action' => 'modify'], null, [0, 'SECURITY.PERM']);
        return false;
    }
    // Check for security token
    if ((!isset($_REQUEST['token'])) || ($_REQUEST['token'] != genUToken('admin.dbo'))) {
        msg(['type' => 'error', 'text' => $lang['error.security.token'], 'info' => $lang['error.security.token#desc']]);
        ngSYSLOG(['plugin' => '#admin', 'item' => 'dbo', 'ds_id' => 0], ['action' => 'modify'], null, [0, 'SECURITY.TOKEN']);
        return false;
    }
    if ($db->getDbType() === 'sqlite') {
        if (!empty($_POST['sqlite_vacuum'])) {
            $otherActions = [
                'sqlite_check', 'sqlite_backup', 'sqlite_restore', 'cat_recount', 'masscheck',
                'massrepair', 'massoptimize', 'massdelete', 'massbackup', 'delbackup',
                'massdelbackup', 'restore',
            ];
            if (array_filter(array_intersect_key($_REQUEST, array_flip($otherActions)))) {
                msg(['type' => 'error', 'text' => $lang['dbo']['sqlite_action_unavailable']]);
                return false;
            }
            if (empty($_POST['sqlite_vacuum_confirm'])) {
                msg(['type' => 'error', 'text' => $lang['dbo']['sqlite_vacuum_confirm_required']]);
                return false;
            }
            try {
                $result = $db->exec('VACUUM');
                if ($result === null || $result === false) {
                    msg(['type' => 'error', 'text' => $lang['dbo']['sqlite_vacuum_failed']]);
                    return false;
                }
                if ($result instanceof PDOStatement) {
                    $result->closeCursor();
                }
            } catch (PDOException $e) {
                error_log('SQLite VACUUM failed: ' . $e->getMessage());
                msg(['type' => 'error', 'text' => $lang['dbo']['sqlite_vacuum_failed']]);
                return false;
            }
            msg(['text' => $lang['dbo']['sqlite_vacuum_ok']]);
            return true;
        }
        if (!empty($_POST['sqlite_backup']) || !empty($_POST['sqlite_restore'])) {
            require_once root . 'classes/NGSQLiteBackup.class.php';
            try {
                $backups = new NGSQLiteBackup($db, $config['dbpath'] ?? $config['dbname'], root . 'backups');
                if (!empty($_POST['sqlite_restore'])) {
                    if (empty($_POST['sqlite_restore_confirm']) || !is_string($_POST['sqlite_backup_name'] ?? null)) {
                        msg(['type' => 'error', 'text' => $lang['dbo']['sqlite_restore_confirm_required']]);
                        return false;
                    }
                    $beforeRestore = $backups->create();
                    $backups->restore($_POST['sqlite_backup_name']);
                    msg(['text' => sprintf($lang['dbo']['sqlite_restore_ok'], $beforeRestore)]);
                } else {
                    $name = $backups->create();
                    msg(['text' => sprintf($lang['dbo']['sqlite_backup_ok'], $name)]);
                }
                return true;
            } catch (Exception $e) {
                error_log('SQLite backup operation failed: ' . $e->getMessage());
                msg(['type' => 'error', 'text' => $lang['dbo']['sqlite_backup_failed'],
                    'info' => htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')]);
                return false;
            }
        }
        if (!empty($_REQUEST['sqlite_check']) &&
            !array_filter(array_intersect_key($_REQUEST, array_flip([
                'cat_recount', 'masscheck', 'massrepair', 'massoptimize', 'massdelete',
                'massbackup', 'delbackup', 'massdelbackup', 'restore',
            ])))) {
            $results = $db->query('PRAGMA integrity_check');
            if (!is_array($results) || !$results) {
                msg(['type' => 'error', 'text' => $lang['dbo']['sqlite_check_failed']]);
                return false;
            }
            $messages = array_column($results, 'integrity_check');
            if (count($messages) !== count($results)) {
                msg(['type' => 'error', 'text' => $lang['dbo']['sqlite_check_failed']]);
                return false;
            }
            if (count($messages) === 1 && $messages[0] === 'ok') {
                msg(['text' => $lang['dbo']['sqlite_check_ok']]);
                return true;
            }
            msg([
                'type' => 'error',
                'text' => $lang['dbo']['sqlite_check_failed'],
                'info' => implode('<br/>', array_map(static function ($message) {
                    return htmlspecialchars((string) $message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                }, $messages)),
            ]);
            return false;
        }
        msg(['type' => 'error', 'text' => $lang['dbo']['sqlite_action_unavailable']]);
        return false;
    }
    // Update message counters
    if ($_REQUEST['cat_recount']) {
        // Обновляем счётчики в категориях
        $ccount = [];
        $nmap = '';
        $start = 0;
        do {
            $cursor = $db->createCursor('select id, catid, postdate, editdate from ' . prefix . '_news where approve=1 limit ' . $start . ', 10000');
            $qRowCount = 0;
            $start += 10000;
            while ($row = $db->fetchCursor($cursor)) {
                $qRowCount++;
                $ncats = 0;
                foreach (explode(',', $row['catid']) as $key) {
                    if (!$key) {
                        continue;
                    }
                    $ncats++;
                    $nmap .= '(' . $row['id'] . ',' . $key . ',from_unixtime(' . (($row['editdate'] > $row['postdate']) ? $row['editdate'] : $row['postdate']) . ')),';
                    if (!$ccount[$key]) {
                        $ccount[$key] = 1;
                    } else {
                        $ccount[$key] += 1;
                    }
                }
                if (!$ncats) {
                    $nmap .= '(' . $row['id'] . ',0,from_unixtime(' . (($row['editdate'] > $row['postdate']) ? $row['editdate'] : $row['postdate']) . ')),';
                }
            }
        } while ($qRowCount > 0);
        // Update table `news_map`
        $db->createCursor('truncate table ' . prefix . '_news_map');
        if (strlen($nmap)) {
            $db->exec('insert into ' . prefix . '_news_map (newsID, categoryID, dt) values ' . substr($nmap, 0, -1));
        }
        // Update category news counters
        foreach ($catz as $key) {
            $db->exec('update ' . prefix . '_category set posts = :posts where id = :id', ['posts' => intval(getIsSet($ccount[$key['id']])), 'id' => $key['id']]);
        }
        // Check if we can update comments counters
        $haveComments = $db->tableExists(prefix . '_comments');
        if ($haveComments) {
            $start = 0;
            do {
                $cursor = $db->createCursor('select n.id, count(c.id) as cid from ' . prefix . '_news n left join ' . prefix . '_comments c on c.post=n.id group by n.id limit :lStart, 10000', ['lStart' => $start]);
                $start += 10000;
                $qRowCount = 0;
                while ($row = $db->fetchCursor($cursor)) {
                    $qRowCount++;
                    $db->exec('update ' . prefix . '_news set com= :cnt where id= :id', ['cnt' => $row['cid'], 'id' => $row['id']]);
                }
            } while ($qRowCount > 0);
        }
        // Обновляем счетчик постов у юзеров
        $db->exec('update ' . prefix . '_users set news = 0' . ($haveComments ? ', com = 0' : ''));
        $start = 0;
        do {
            $cursor = $db->createCursor('select author_id, count(*) as cnt from ' . prefix . '_news group by author_id limit :lStart, 10000', ['lStart' => $start]);
            $start += 10000;
            $qRowCount = 0;
            while ($row = $db->fetchCursor($cursor)) {
                $qRowCount++;
                $db->exec('update ' . uprefix . '_users set news= :nCount where id = :id', ['nCount' => $row['cnt'], 'id' => $row['author_id']]);
            }
        } while ($qRowCount > 0);
        if ($haveComments) {
            // Обновляем счетчик комментариев у юзеров
            foreach ($db->query('select author_id, count(*) as cnt from ' . prefix . '_comments group by author_id') as $row) {
                $db->exec('update ' . uprefix . '_users set com= :cnt where id = :id', ['cnt' => $row['cnt'], 'id' => $row['author_id']]);
            }
        }
        // Обновляем кол-во приложенных файлов/изображений к новостям
        $db->exec('update ' . prefix . '_news set num_files = 0, num_images = 0');
        foreach ($db->query('select linked_id, count(id) as cnt from ' . prefix . '_files where (storage in (1,2)) and (linked_ds=1) group by linked_id') as $row) {
            $db->exec('update ' . prefix . '_news set num_files = :cnt where id = :id', ['cnt' => $row['cnt'], 'id' => $row['linked_id']]);
        }
        foreach ($db->query('select linked_id, count(id) as cnt from ' . prefix . '_images where (storage=1) and (linked_ds=1) group by linked_id') as $row) {
            $db->exec('update ' . prefix . '_news set num_images = :cnt where id = :id', ['cnt' => $row['cnt'], 'id' => $row['linked_id']]);
        }
        msg(['text' => $lang['dbo']['msgo_cat_recount']]);
    }
    // Delete specific backup file
    if (getIsSet($_REQUEST['delbackup'])) {
        $filename = str_replace('/', '', $_REQUEST['filename']);
        if (!$filename) {
            msg(['type' => 'error', 'text' => $lang['dbo']['msge_delbackup']]);
        } else {
            @unlink(root . 'backups/' . $filename . '.gz');
            sg(['text' => sprintf($lang['dbo']['msgo_delbackup'], $filename)]);
        }
    }
    // MASS: Check/Repair/Optimize tables
    if ($_REQUEST['masscheck'] || $_REQUEST['massrepair'] || $_REQUEST['massoptimize']) {
        $mode = 'check';
        if ($_REQUEST['massrepair']) {
            $mode = 'repair';
        }
        if ($_REQUEST['massoptimize']) {
            $mode = 'optimize';
        }
        $tables = getIsSet($_REQUEST['tables']);
        if (!is_array($tables)) {
            msg(['type' => 'error', 'text' => $lang['dbo']['msge_tables'], 'info' => $lang['dbo']['msgi_tables']]);
        } else {
            $slist = [];
            for ($i = 0, $sizeof = count($tables); $i < $sizeof; $i++) {
                if ($db->tableExists($tables[$i])) {
                    $result = $db->record($mode . ' table `' . $tables[$i] . '`');
                    if ($result['Msg_text'] == "2 clients are using or haven't closed the table properly") {
                        $result['Msg_text'] = $lang['dbo']['chk_no'];
                    }
                    $slist[] = $tables[$i] . ' → ' . $result['Msg_text'];
                } else {
                    $slist[] = $tables[$i] . ' → Table does not exist';
                }
            }
            msg([
                'text' => $lang['dbo']['msgo_' . $mode],
                'info' => '<ul style="margin:0 0 0 1.5em;padding:0">' . implode('', array_map(fn($x) => '<li>' . $x . '</li>', $slist)) . '</ul>'
            ]);
        }
    }
    // MASS: Delete tables
    if (getIsSet($_REQUEST['massdelete'])) {
        $tables = getIsSet($_REQUEST['tables']);
        if (!$tables) {
            msg(['type' => 'error', 'text' => $lang['dbo']['msge_tables'], 'info' => $lang['dbo']['msgi_tables']]);
        } else {
            for ($i = 0, $sizeof = count($tables); $i < $sizeof; $i++) {
                if ($db->tableExists($tables[$i])) {
                    $db->query('drop table `' . $tables[$i] . '`');
                    msg(['text' => sprintf($lang['dbo']['msgo_delete'], $tables[$i])]);
                } else {
                    msg(['text' => sprintf($lang['dbo']['msgi_noexist'], $tables[$i], 'Table does not exists')]);
                }
            }
        }
    }
    // MASS: Backup tables
    if (getIsSet($_REQUEST['massbackup'])) {
        $tables = getIsSet($_REQUEST['tables']);
        if (!$tables) {
            msg(['type' => 'error', 'text' => $lang['dbo']['msge_tables'], 'info' => $lang['dbo']['msgi_tables']]);
        } else {
            $date = date('Y_m_d_H_i', time());
            $date2 = LangDate('d Q Y - H:i', time());
            $filename = root . 'backups/backup_' . $date . (($_REQUEST['gzencode']) ? '.gz' : '.sql');
            dbBackup($filename, $_REQUEST['gzencode']);
            if ($_REQUEST['email_send']) {
                sendEmailMessage($config['admin_mail'], $lang['dbo']['title'], sprintf($lang['dbo']['message'], $date2), $filename);
                @unlink($filename);
                msg(['text' => $lang['dbo']['msgo_backup_m']]);
            } else {
                msg(['text' => $lang['dbo']['msgo_backup']]);
            }
        }
    }
    //MASS: Delete backup files
    if (getIsSet($_REQUEST['massdelbackup'])) {
        $backup_dir = opendir(root . 'backups');
        while ($bf = readdir($backup_dir)) {
            if (($bf == '.') || ($bf == '..')) {
                continue;
            }
            @unlink(root . 'backups/' . $bf);
        }
        msg(['text' => $lang['dbo']['msgo_massdelb']]);
    }
    // RESTORE DB backup
    if (getIsSet($_REQUEST['restore'])) {
        $filename = str_replace('/', '', $_REQUEST['filename']);
        if (!$filename) {
            msg(['type' => 'error', 'text' => $lang['dbo']['msge_restore'], 'info' => $lang['dbo']['msgi_restore']]);
        } else {
            $fp = gzopen(root . 'backups/' . $filename . '.gz', 'r');
            $query = '';
            while (!gzeof($fp)) {
                $query .= gzread($fp, 10000);
            }
            gzclose($fp);
            $queries = ParseQueries($query);
            for ($i = 0; $i < count($queries); $i++) {
                $sql = trim($queries[$i]);
                if (!empty($sql)) {
                    $db->exec($sql);
                }
            }
            msg(['text' => $lang['dbo']['msgo_restore']]);
        }
    }
    return true;
}
//
// List tables
function systemDboForm()
{
    global $lang, $twig, $config, $PHP_SELF, $notify;
    $db = NGEngine::getInstance()->getDB();
    // Check for permissions
    if (!checkPermission(['plugin' => '#admin', 'item' => 'dbo'], null, 'details')) {
        msg(['type' => 'error', 'text' => $lang['perm.denied']], 1, 1);
        ngSYSLOG(['plugin' => '#admin', 'item' => 'dbo', 'ds_id' => 0], ['action' => 'details'], null, [0, 'SECURITY.PERM']);
        return false;
    }
    if ($db->getDbType() === 'sqlite') {
        require_once root . 'classes/NGSQLiteBackup.class.php';
        try {
            $backups = (new NGSQLiteBackup($db, $config['dbpath'] ?? $config['dbname'], root . 'backups'))->list();
        } catch (Exception $e) {
            error_log('Cannot list SQLite backups: ' . $e->getMessage());
            msg(['type' => 'error', 'text' => $lang['dbo']['sqlite_backup_failed'],
                'info' => htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')]);
            $backups = [];
        }
        $xt = $twig->loadTemplate('skins/default/tpl/dbo_sqlite.tpl');
        return $xt->render([
            'php_self' => $PHP_SELF,
            'token' => genUToken('admin.dbo'),
            'sqlite_backups' => $backups,
            'admin_skin' => $config['admin_skin'],
        ]);
    }
    $tableList = [];
    foreach ($db->query('SHOW TABLES FROM `' . $config['dbname'] . "` LIKE '" . prefix . "_%'") as $table) {
        $tName = array_pop(array_values($table));
        $info = $db->record("SHOW TABLE STATUS LIKE '" . $tName . "'");
        $tableInfo = [
            'table'    => $info['Name'],
            'rows'     => $info['Rows'],
            'data'     => Formatsize($info['Data_length'] + $info['Index_length'] + $info['Data_free']),
            'overhead' => ($info['Data_free'] > 0) ? "<span style='color:red;'>" . Formatsize($info['Data_free']) . '</span>' : 0,
        ];
        $tableList[] = $tableInfo;
    }
    $tVars = [
        'php_self' => $PHP_SELF,
        'tables'   => $tableList,
        'restore'  => MakeDropDown(ListFiles(root . 'backups', 'gz'), 'filename', ''),
        'token'    => genUToken('admin.dbo'),
    ];
    $xt = $twig->loadTemplate('skins/' . $config['admin_skin'] . '/tpl/dbo.tpl');
    return $xt->render($tVars);
}
if (isset($_REQUEST['subaction']) && ($_REQUEST['subaction'] == 'modify')) {
    $main_admin = systemDboModify();
}
$main_admin = systemDboForm();
