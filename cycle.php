<?php
// 2026-11-11 — зависимые циклы запускаются после готовности main, без расходования повторов во время ожидания.
/**
 * Супервизор фоновых циклов.
 * 2026-10-25 — три попытки восстановления; критичная ошибка только при их исчерпании.
 * 2026-10-23 — пауза 30 секунд перед загрузкой приложения даёт службам время на старт.
 *
 * @package MajorDoMo
 * @author Serge Dzheigalo <sergejey@gmail.com> https://majordomohome.com/
 * @version 1.4
 */

chdir(dirname(__FILE__));

// БД и MQTT после перезагрузки сервера могут ещё запускаться.
// Ждём до загрузки приложения; рестарты дочерних циклов этой паузы не касаются.
echo date('Y-m-d H:i:s') . ' Waiting 30 seconds for system services before startup.' . PHP_EOL;
sleep(30);

// Wait before loading code/config that an updater may currently be replacing.
require_once __DIR__ . '/lib/core/Cycles/CycleMaintenance.php';
$cycleMaintenance = new \MajorDoMo\Core\Cycles\CycleMaintenance(__DIR__);
$cycleMaintenance->beginStartup();

include_once("./config.php");
include_once("./lib/loader.php");
include_once("./lib/threads.php");

DebMes('Main cycle starting, pid=' . getmypid() . ', root=' . ROOT, 'boot');

$mainCycleStarted = time();
$mainCycleShutdownExpected = false;
$threads = null;
$cycleSupervisor = null;

register_shutdown_function(function () use (&$threads, &$mainCycleStarted, &$mainCycleShutdownExpected, &$cycleSupervisor) {
    if ($cycleSupervisor instanceof \MajorDoMo\Core\Cycles\CycleSupervisor) {
        $cycleSupervisor->shutdown();
    }
    $error = error_get_last();
    $reason = $mainCycleShutdownExpected ? 'expected' : 'unexpected';
    $details = 'Main cycle shutdown, pid=' . getmypid()
        . ', reason=' . $reason
        . ', uptime=' . (time() - (int)$mainCycleStarted) . 's';
    if (isset($threads) && is_object($threads) && isset($threads->handles)) {
        $details .= ', active_threads=' . count($threads->handles);
    }
    if (is_array($error) && isset($error['type'])) {
        $details .= ', last_error=' . $error['message'] . ' in ' . $error['file'] . ':' . $error['line'];
    }
    echo date('Y-m-d H:i:s') . ' ' . ($mainCycleShutdownExpected ? '' : 'CRITICAL: ') . $details . PHP_EOL;
    DebMes($details, 'boot', $mainCycleShutdownExpected ? 'info' : 'error');
});

if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    foreach (array(SIGTERM, SIGINT, SIGHUP) as $mainCycleSignal) {
        pcntl_signal($mainCycleSignal, function ($signal) use (&$mainCycleShutdownExpected) {
            $mainCycleShutdownExpected = true;
            DebMes('Main cycle got signal ' . (int)$signal . ', pid=' . getmypid(), 'boot');
            exit;
        });
    }
}

function buildCycleStopReason($cycleTitle, $closedThread, $exitCode = null, $termSig = null, $stopRequested = false, $restartRequested = false, $lastError = '')
{
    $reasons = array();
    if ($stopRequested && $restartRequested) {
        $reasons[] = LANG_CYCLE_STOP_REASON_RESTART_COMMAND;
    } elseif ($stopRequested) {
        $reasons[] = LANG_CYCLE_STOP_REASON_STOP_COMMAND;
    } elseif ($restartRequested) {
        $reasons[] = LANG_CYCLE_STOP_REASON_PRE_RESTART;
    } elseif ($lastError != '') {
        $reasons[] = sprintf(LANG_CYCLE_STOP_REASON_CRASH_ERROR, $lastError);
    } elseif ((int)$termSig > 0) {
        $reasons[] = sprintf(LANG_CYCLE_STOP_REASON_SIGNAL, (int)$termSig);
    } elseif ($exitCode !== null && (int)$exitCode !== 0 && (int)$exitCode !== -1) {
        $reasons[] = sprintf(LANG_CYCLE_STOP_REASON_CRASH_EXIT_CODE, (int)$exitCode);
    } elseif ($exitCode !== null && (int)$exitCode === 0) {
        $reasons[] = LANG_CYCLE_STOP_REASON_UNEXPECTED_EXIT_ZERO;
    } else {
        $reasons[] = LANG_CYCLE_STOP_REASON_UNEXPECTED_UNKNOWN;
    }

    $details = sprintf(LANG_CYCLE_STOP_DETAILS_HEADER, $cycleTitle, implode(', ', $reasons));
    if ($exitCode !== null) {
        $details .= "\nExit code: " . (int)$exitCode . '.';
    }
    if ($termSig !== null && (int)$termSig > 0) {
        $details .= "\nTerm signal: " . (int)$termSig . '.';
    }
    if ($lastError != '') {
        $details .= "\n" . sprintf(LANG_CYCLE_STOP_DETAILS_LAST_ERROR, $lastError);
    }
    $details .= "\n" . sprintf(LANG_CYCLE_STOP_DETAILS_COMMAND, $closedThread);

    return $details;
}

function setCycleRuntimeStatus($cycleTitle, $status, $details = '')
{
    static $lastFailure = 0;
    try {
        saveCycleToCache($cycleTitle . 'Status', $status);
        saveCycleToCache($cycleTitle . 'StatusUpdated', time());
        saveCycleToCache($cycleTitle . 'StatusDetails', substr((string)$details, 0, 240));
    } catch (Throwable $error) {
        if (time() - $lastFailure >= 30) {
            $lastFailure = time();
            error_log('Cycle supervisor cannot save status: ' . $error->getMessage());
        }
    }
}

function addCycleRuntimeLog($cycleTitle, $message)
{
    $message = trim((string)$message);
    if ($message == '') {
        return;
    }
    static $lastFailure = 0;
    try {
        $db = \MajorDoMo\Core\Core::database();
        $cycle = $db->escape($cycleTitle);
        $lines = array_slice(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $message)), static fn($line) => $line !== ''), -80);
        $rows = array();
        foreach ($lines as $line) $rows[] = "('" . $cycle . "'," . time() . ",'" . $db->escape(substr($line, 0, 1000)) . "')";
        if (!$rows) return;
        $db->requireExec('INSERT INTO cached_cycle_logs (CYCLE,ADDED,MESSAGE) VALUES ' . implode(',', $rows), true);
        $cutoff = $db->one("SELECT ID FROM cached_cycle_logs WHERE CYCLE='" . $cycle . "' ORDER BY ID DESC LIMIT 80,1");
        if ($cutoff) $db->requireExec("DELETE FROM cached_cycle_logs WHERE CYCLE='" . $cycle . "' AND ID<=" . (int)$cutoff['ID'], true);
    } catch (Throwable $error) {
        if (time() - $lastFailure >= 30) {
            $lastFailure = time();
            error_log('Cycle supervisor cannot save cycle log: ' . $error->getMessage());
        }
    }
}

function reportCycleRuntimeFailure($title, $reason, $code = 'cycle_stop')
{
    global $cycleWatchdog, $cycleStateStore;
    $retry = $cycleWatchdog->failure($title, time(), $cycleStateStore->generation($title));
    $message = $retry['critical']
        ? 'Цикл ' . $title . ' не восстановлен после трёх повторных запусков. Автозапуск остановлен; требуется ручной запуск после устранения причины. Причина: ' . $reason
        : 'Восстановление ' . $title . ': попытка ' . $retry['count'] . '/3 через ' . $retry['delay'] . ' с. Причина: ' . $reason;
    echo date('Y-m-d H:i:s') . ' ' . $message . PHP_EOL;
    DebMes($message, 'boot', $retry['critical'] ? 'error' : 'warning');
    addCycleRuntimeLog($title, $message);
    setCycleRuntimeStatus($title, $retry['critical'] ? 'error' : 'starting', $message);
    if ($retry['notify']) {
        $cycleStateStore->fail($title, $message);
        try {
            $context = array('cycle' => $title, 'source' => $title, 'file' => 'scripts/' . $title . '.php',
                'action' => 'Устраните причину и запустите цикл вручную в X-Ray или командой php majordomo cycles:start ' . $title . '.');
            try { $last = \MajorDoMo\Core\ErrorDetails::decode((string)checkCycleFromCache($title . 'LastFailure')); }
            catch (Throwable $error) { $last = null; error_log('Причина падения недоступна в кэше: ' . get_class($error)); }
            if ($last !== null) $context = array_merge($context, array_intersect_key($last, array_flip(array('file', 'line', 'entity'))));
            registerError($code . ':' . $title, \MajorDoMo\Core\ErrorDetails::encode($message, $context));
        } catch (Throwable $error) { error_log('Cycle supervisor cannot register system error: ' . $error->getMessage()); }
    }
    return $retry['delay'];
}

function startCycleThread($threads, $title, $cmd)
{
    if (!file_exists($cmd)) {
        $message = 'Cycle file not found: ' . $cmd;
        DebMes($message, 'boot', 'error');
        setCycleRuntimeStatus($title, 'stopped', $message);
        addCycleRuntimeLog($title, $message);
        try { setGlobal($title . 'Run', ''); } catch (Throwable $error) { error_log('Cannot clear cycle heartbeat: ' . $error->getMessage()); }
        return false;
    }

    // Чистим след предыдущего процесса до запуска: новый может упасть сразу.
    try {
        saveCycleToCache($title . 'LastError', '');
        saveCycleToCache($title . 'LastFailure', '');
    } catch (Throwable $error) { error_log('Cannot clear previous cycle failure: ' . get_class($error)); }
    if ($title === 'cycle_main') (new \MajorDoMo\Core\Cycles\CycleReadiness(ROOT))->reset();
    $pipeId = $threads->newThread($cmd);
    if (!$pipeId) {
        $message = 'Failed to start cycle process: ' . $cmd;
        DebMes($message, 'boot', 'error');
        setCycleRuntimeStatus($title, 'stopped', $message);
        addCycleRuntimeLog($title, $message);
        try { setGlobal($title . 'Run', ''); } catch (Throwable $error) { error_log('Cannot clear cycle heartbeat: ' . $error->getMessage()); }
        return false;
    }

    return $pipeId;
}

resetRebootRequired();

set_time_limit(0);

$db_filename = ROOT . 'database_backup/db.sql';
if ((!file_exists($db_filename) || filesize($db_filename) == 0) && file_exists($db_filename . '.prev') && filesize($db_filename . '.prev') > 0) {
    DebMes("Main backup file is empty, restoring from previous: " . $db_filename . '.prev', 'boot', 'warning');
    $db_filename = $db_filename . '.prev';
}

$db_history_filename = ROOT . 'database_backup/db_history.sql';
if ((!file_exists($db_history_filename) || filesize($db_history_filename) == 0) && file_exists($db_history_filename . '.prev') && filesize($db_history_filename . '.prev') > 0) {
    DebMes("Main history backup file is empty, restoring from previous: " . $db_history_filename . '.prev', 'boot', 'warning');
    $db_history_filename = $db_history_filename . '.prev';
}

$connected = false;
$total_restarts = 0;
while (!$connected) {
    echo "Connecting to database..." . PHP_EOL;
    $connected = $db->Connect();
    if (!$connected) {
        if (file_exists($db_filename) && !IsWindowsOS() && $total_restarts < 3) {
            echo "Restarting mysql service..." . PHP_EOL;
            DebMes('Restarting mysql service...', 'boot');
            exec("sudo service mysql restart"); // trying to restart mysql
            $total_restarts++;
            sleep(10);
        } else {
            sleep(5);
        }
    }
}


echo "CONNECTED TO DB" . PHP_EOL;

//restoring database backup (if exists)
if (file_exists($db_filename) && filesize($db_filename) > 0) {
    echo "Running: mysql main db restore from file: " . $db_filename . PHP_EOL;
    DebMes("Running: mysql main db restore from file: " . $db_filename, 'boot');
    $mysql_path = (substr(php_uname(), 0, 7) == "Windows") ? SERVER_ROOT . "/server/mysql/bin/mysql" : 'mysql';
    $mysqlParam = " -h " . DB_HOST;
    $mysqlParam .= " -u " . DB_USER;
    if (DB_PASSWORD != '') $mysqlParam .= " --password=\"" . DB_PASSWORD . "\"";
    $mysqlParam .= " " . DB_NAME . " <" . $db_filename;
    exec($mysql_path . $mysqlParam, $output);
    echo "Output: " . implode("\n", $output) . PHP_EOL;
    DebMes("Main DB restore output: " . implode("\n", $output), 'boot');

    if (file_exists($db_history_filename) && filesize($db_history_filename) > 0) {
        echo "Running: mysql history db restore from file: " . $db_history_filename . PHP_EOL;
        DebMes("Running: mysql history db restore from file: " . $db_history_filename, 'boot');
        $mysql_path = (substr(php_uname(), 0, 7) == "Windows") ? SERVER_ROOT . "/server/mysql/bin/mysql" : 'mysql';
        $mysqlParam = " -h " . DB_HOST;
        $mysqlParam .= " -u " . DB_USER;
        if (DB_PASSWORD != '') $mysqlParam .= " --password=\"" . DB_PASSWORD . "\"";
        $mysqlParam .= " " . DB_NAME . " <" . $db_history_filename;
        exec($mysql_path . $mysqlParam);
    } else {
        echo "History backup file not found or invalid: " . $db_history_filename . PHP_EOL;
        DebMes("History backup file not found or invalid: " . $db_history_filename, 'boot', 'error');
    }
} else {
    echo "Backup file not found or invalid: " . $db_filename . PHP_EOL;
    DebMes("Backup file not found or invalid: " . $db_filename, 'boot', 'error');
}

//если есть "поломанные" таблицы, попытаться их "вылечить"
echo "CHECK/REPAIR TABLES\n";
$tables = SQLSelect("select TABLE_NAME Tbl from information_schema.tables where TABLE_SCHEMA='" . DB_NAME . "' AND ENGINE !='MEMORY';");
$total = count($tables);
$checked = 0;
$broken = 0;
$repaired = 0;
$fatal = 0;
for ($i = 0; $i < $total; $i++) {
    $table = $tables[$i]['Tbl'];

    //echo 'Checking table [' . $table . '] ...';
    $result = SQLSelectOne("CHECK TABLE " . $table . ";");
    if ($result['Msg_text'] == 'OK') {
        //echo "OK\n";
        $checked = $checked + 1;
    } else {
        echo "Checking table [" . $table . "]... broken ... try to repair ...";
        DebMes("Checking table [" . $table . "]... broken (" . $result['Msg_text'] . ")... try to repair ...", 'boot', 'warning');
        $broken = $broken + 1;
        SQLExec("REPAIR TABLE " . $table . ";");
        sleep(10);
        $result = SQLSelectOne("CHECK TABLE " . $table . ";");
        if ($result['Msg_text'] == 'OK') {
            echo "OK\n";
            DebMes("$table repaired OK", 'boot');
            $repaired = $repaired + 1;
        } else {
            DebMes("Repair failed (" . $result['Msg_text'] . "), trying extended repair...", 'boot', 'warning');
            echo "try to repair extended...";
            SQLExec("REPAIR TABLE " . $table . " EXTENDED;");
            sleep(10);
            $result = SQLSelectOne("CHECK TABLE " . $table . ";");
            if ($result['Msg_text'] == 'OK') {
                DebMes("$table repaired OK", 'boot');
                echo "OK\n";
                $repaired = $repaired + 1;
            } else {
                DebMes("Repair failed (" . $result['Msg_text'] . "), trying repair using frm...", 'boot', 'warning');
                echo "try to repair use_frm...";
                SQLExec("REPAIR TABLE " . $table . " USE_FRM;");
                sleep(5);
                $result = SQLSelectOne("CHECK TABLE " . $table . ";");
                if ($result['Msg_text'] == 'OK') {
                    DebMes("$table repaired OK", 'boot');
                    echo "OK\n";
                    $repaired = $repaired + 1;
                } else {
                    DebMes("Repair of $table failed!", 'boot', 'error');
                    echo "NO RESULT(...try restore from backup\n";
                    $fatal = $fatal + 1;
                }
            }
        }
    }
}
echo "CHECK/REPAIR TABLES RESULT -> Total: " . $total . ", checked Ok: " . $checked . ", broken: " . $broken . ", repaired: " . $repaired . ", FATAL Errors : " . $fatal;
echo "\n";

Debmes("CHECK/REPAIR TABLES RESULT -> Total: " . $total . ", checked Ok: " . $checked . ", broken: " . $broken . ", repaired: " . $repaired . ", FATAL Errors : " . $fatal, 'boot', $fatal ? 'error' : ($broken ? 'warning' : 'info'));

DebMes("Loading settings...", 'boot');
include_once("./load_settings.php");
DebMes("Settings loaded.", 'boot');

// создаем табличку cyclesRun, если её нет
SQLExec('CREATE TABLE IF NOT EXISTS `cached_cycles` (`TITLE` char(100) NOT NULL,`VALUE` char(255) NOT NULL,PRIMARY KEY (`TITLE`)) ENGINE=MEMORY DEFAULT CHARSET=utf8;');
SQLExec('CREATE TABLE IF NOT EXISTS `cached_cycle_logs` (`ID` int(10) unsigned NOT NULL AUTO_INCREMENT,`CYCLE` char(100) NOT NULL,`ADDED` int(10) unsigned NOT NULL,`MESSAGE` varchar(1024) NOT NULL,PRIMARY KEY (`ID`),KEY `CYCLE_ADDED` (`CYCLE`,`ADDED`)) ENGINE=MEMORY DEFAULT CHARSET=utf8;');
SQLExec('DELETE FROM cached_cycle_logs');
SQLExec('DROP TABLE IF EXISTS cyclesRun;');


$old_mask = umask(0);
if (is_dir(ROOT . 'cached')) {
    DebMes("Removing cache from " . ROOT . 'cached', 'boot');
    removeTree(ROOT . 'cached');
}
if (is_dir(ROOT . 'cms/cached')) {
    DebMes("Removing cache from " . ROOT . 'cms/cached', 'boot');
    removeTree(ROOT . 'cms/cached');
}

// moving some folders to ./cms/
$move_folders = array(
    'debmes',
    'saverestore',
    'sounds',
    'texts');
foreach ($move_folders as $folder) {
    if (is_dir(ROOT . $folder)) {
        echo "Moving " . ROOT . $folder . ' to ' . ROOT . 'cms/' . $folder . "\n";
        DebMes('Moving ' . ROOT . $folder . ' to ' . ROOT . 'cms/' . $folder, 'boot');
        copyTree(ROOT . $folder, ROOT . 'cms/' . $folder);
        removeTree(ROOT . $folder);
    }
}

// removing some 3rd-party directories
$check_folders = array(
    'blockly' => '3rdparty/blockly',
    'bootstrap' => '3rdparty/bootstrap',
    'js/codemirror' => '3rdparty/codemirror',
    'jquerymobile' => '3rdparty/jquerymobile',
    'js/threejs' => '3rdparty/threejs',
    'pdw' => '3rdparty',
    '3rdparty/pdw' => '3rdparty',
);
foreach ($check_folders as $k => $v) {
    if (is_dir(ROOT . $v) && is_dir(ROOT . $k)) {
        echo "Removing " . ROOT . $k . "\n";
        DebMes('Removing ' . ROOT . $k, 'boot');
        removeTree(ROOT . $k);
    }
}


// check/recreate folders
$dirs_to_check = array(
    ROOT . 'backup',
    ROOT . 'cms/debmes',
    ROOT . 'cms/cached',
    ROOT . 'cms/cached/voice',
    ROOT . 'cms/cached/urls',
    ROOT . 'cms/cached/http',
    ROOT . 'cms/cached/templates_c',
);

if (defined('SETTINGS_SYSTEM_DEBMES_PATH') && SETTINGS_SYSTEM_DEBMES_PATH != '') {
    $path = SETTINGS_SYSTEM_DEBMES_PATH;
} elseif (defined('LOG_DIRECTORY') && LOG_DIRECTORY != '') {
    $path = LOG_DIRECTORY;
} else {
    $path = ROOT . 'cms/debmes';
}
$dirs_to_check[] = $path;

if (defined('SETTINGS_BACKUP_PATH') && SETTINGS_BACKUP_PATH != '') {
    $dirs_to_check[] = SETTINGS_BACKUP_PATH;
}


foreach ($dirs_to_check as $d) {
    if (!is_dir($d)) {
        DebMes("Creating dir " . $d, 'boot');
        mkdir($d, 0777);
    } else {
        chmod($d, 0777);
    }
}


echo "Checking modules.\n";

//force check installed data
$source = ROOT . 'modules';
if ($dir = @opendir($source)) {
    while (($file = readdir($dir)) !== false) {
        $installed_file = ROOT . "cms/modules_installed/" . $file . ".installed";
        if (Is_Dir($source . "/" . $file) && ($file != '.') && ($file != '..') && is_file($installed_file)) {
            DebMes("Re-installing module: " . $file, 'boot');
            unlink($installed_file);
        }
    }
}

if (is_file(ROOT . "cms/modules_installed/control_modules.installed")) {
    DebMes("Re-installing control_modules: " . $file, 'boot');
    unlink(ROOT . "cms/modules_installed/control_modules.installed");
}

// continue startup
include_once(DIR_MODULES . "control_modules/control_modules.class.php");
$ctl = new control_modules();
// Upgrade the schema before any cycle can consume queues using the new contract.
\MajorDoMo\Core\Core::migrations()->run();


//removing cached data
echo "Clearing the cache.\n";
DebMes("Clearing the cache.", 'boot');
clearCacheData();

if (defined('SEPARATE_HISTORY_STORAGE') && SEPARATE_HISTORY_STORAGE == 1) {
    // split data into multiple tables
    $phistory_values = SQLSelect("SELECT VALUE_ID, COUNT(*) AS TOTAL FROM phistory GROUP BY VALUE_ID");
    $total = count($phistory_values);
    for ($i = 0; $i < $total; $i++) {
        $value_id = $phistory_values[$i]['VALUE_ID'];
        $total_data = $phistory_values[$i]['TOTAL'];
        DebMes("Processing data for value $value_id ($total_data) ... ", 'boot');
        echo "Processing data for value $value_id ($total_data) ... ";
        $table_name = createHistoryTable($value_id);
        moveDataFromMainHistoryToTable($value_id);
        DebMes("Processing of $value_id finished.", 'boot');
        echo "OK\n";
    }
} else {
    //combine data into single table
    $data = SQLSelect("SHOW TABLES;");
    $tables = array();
    foreach ($data as $v) {
        foreach ($v as $k => $v2) {
            $tables[] = $v2;
        }
    }
    foreach ($tables as $table) {
        if (preg_match('/phistory_value_(\d+)/', $table, $m)) {
            $value_id = $m[1];
            echo "Processing table: $table ($value_id) ...\n";
            DebMes("Processing data for value $value_id ($table) ... ", 'boot');
            moveDataFromTableToMainHistory($value_id);
            DebMes("Processing of $value_id finished.", 'boot');
            echo "OK\n";
        }
    }
}

// Removing cycles properties
$qry = "1 AND (TITLE LIKE 'cycle%Run' OR TITLE LIKE 'cycle%Control' OR TITLE LIKE 'cycle%Disabled' OR TITLE LIKE 'cycle%AutoRestart' OR TITLE LIKE 'cycle%Status' OR TITLE LIKE 'cycle%StatusUpdated' OR TITLE LIKE 'cycle%StatusDetails')";
$thisCompObject = getObject('ThisComputer');
$cycles_records = SQLSelect("SELECT properties.* FROM properties WHERE $qry ORDER BY TITLE");
\MajorDoMo\Core\Core::cache()->clearCycles();

$total = count($cycles_records);
for ($i = 0; $i < $total; $i++) {
    $property = $cycles_records[$i]['TITLE'];
    echo "Removing ThisComputer.$property (object " . $thisCompObject->id . ")";
    DebMes("Removing property ThisComputer.$property (object " . $thisCompObject->id . ")", 'boot');
    $property_id = $thisCompObject->getPropertyByName($property, $thisCompObject->class_id, $thisCompObject->id);
    if ($property_id) {
        $sqlQuery = "SELECT ID FROM pvalues WHERE PROPERTY_ID = " . (int)$property_id;
        $pvalue = SQLSelectOne($sqlQuery);
        if (!empty($pvalue['ID'])) {
            DebMes("Deleting Pvalue: " . $pvalue['ID'], 'boot');
            cleanUpValueHistory($pvalue['ID'], 0);
            SQLExec("DELETE FROM pvalues WHERE ID=" . $pvalue['ID']);
        } else {
            DebMes("NO Pvalue for " . $property_id, 'boot');
        }
        SQLExec("DELETE FROM properties WHERE ID=" . $property_id);
        DebMes("REMOVED $property_id", 'boot');
        echo " REMOVED $property_id\n";
    } else {
        DebMes("No property record found for $property", 'boot');
        echo " FAILED\n";
    }
}
clearCacheData();

// getting list of /scripts/cycle_*.php files to run each in separate thread
$cycles = array();
$reboot_timer = 0;

if (is_dir("./scripts")) {

    if (file_exists('./scripts/cycle_periodical_db_save.php') && file_exists('./scripts/periodical_db_save.php')) {
        copyFile('./scripts/periodical_db_save.php', './scripts/cycle_periodical_db_save.php');
    }
    if (file_exists('./scripts/cycle_db_save.php') && file_exists('./scripts/periodical_db_save.php')) {
        copyFile('./scripts/periodical_db_save.php', './scripts/cycle_db_save.php');
    }

    if ($lib_dir = opendir("./scripts")) {
        while (($lib_file = readdir($lib_dir)) !== false) {
            if ((preg_match("/^cycle_.+?\.php$/", $lib_file)))
                $cycles[] = './scripts/' . $lib_file;
        }
        closedir($lib_dir);
    }
}

$cycleTitles = array();
foreach ($cycles as $cyclePath) {
    if (preg_match('/(cycle_.+?)\.php/is', $cyclePath, $cycleMatch)) {
        $cycleTitles[] = $cycleMatch[1];
    }
}

$cycleStateStore = new \MajorDoMo\Core\Cycles\CycleStateStore(ROOT);
$cycleSupervisor = new \MajorDoMo\Core\Cycles\CycleSupervisor($cycleStateStore);
$cycleSupervisor->bootstrap($cycleTitles);

$threads = new Threads;

if (defined('PATH_TO_PHP'))
    $threads->phpPath = PATH_TO_PHP;
else
    $threads->phpPath = IsWindowsOS() ? '..\server\php\php.exe' : 'php';

$cycleWatchdog = new \MajorDoMo\Core\Cycles\CycleWatchdog(
    \MajorDoMo\Core\Config::int('CYCLE_HEARTBEAT_TIMEOUT', 120),
    \MajorDoMo\Core\Config::int('CYCLE_STARTUP_TIMEOUT', 180),
    \MajorDoMo\Core\Config::arrayValue('CYCLE_TIMEOUTS'),
    defined('JOBS_EXECUTION_TIMEOUT') ? (int)JOBS_EXECUTION_TIMEOUT : 300
);
$to_start = $to_stop = $started_when = $is_running = $expected_exits = array();
$startupPending = true;
$mainReadiness = new \MajorDoMo\Core\Cycles\CycleReadiness(ROOT);
$mayStartCycle = static function (string $title) use (&$is_running, $threads, $mainReadiness): bool {
    if ($title === 'cycle_main' || !\MajorDoMo\Core\Config::bool('WAIT_FOR_MAIN_CYCLE', true)) return true;
    if (!isset($is_running['cycle_main'])) return false;
    $info = $threads->getThreadInfo($is_running['cycle_main']);
    return !empty($info['running']) && $mainReadiness->ready((int)($info['pid'] ?? 0));
};

foreach ($cycles as $path) {

    if (file_exists($path)) {

        if (preg_match('/(cycle_.+?)\.php/is', $path, $m)) {
            $title = $m[1];
            if (getGlobal($title . 'Disabled') || !$cycleSupervisor->shouldStartAtBoot($title)) {
                $reason = $cycleSupervisor->isDisabled($title) ? 'disabled' : 'stopped';
                DebMes("Cycle " . $title . " " . $reason . ". Skipping.", 'boot');
                setCycleRuntimeStatus($title, $cycleSupervisor->isDisabled($title) ? 'disabled' : 'stopped', 'Not started by supervisor: ' . $reason);
                if ($cycleSupervisor->isDisabled($title)) {
                    setGlobal($title . 'Disabled', 1);
                }
                continue;
            }
            if (getGlobal($title . 'Control') != '') {
                setGlobal($title . 'Control', '');
            }
        }


        if (!$mayStartCycle($title)) {
            $to_start[$title] = time() + 1;
            setCycleRuntimeStatus($title, 'starting', 'Waiting for cycle_main readiness');
            continue;
        }
        DebMes("Starting " . $path . " ... ", 'boot');
        setCycleRuntimeStatus($title, 'starting');
        addCycleRuntimeLog($title, 'Starting ' . $path);
        echo "Starting " . $path . " ... \n";

        $pipe_id = false;
        if ((preg_match("/_X/", $path))) {
            if (!IsWindowsOS()) {
                $display = '101';
                if ((preg_match("/_X(.+)_/", $path, $displays))) {
                    if (count($displays) > 1) {
                        $display = $displays[1];
                    }
                }
                $pipe_id = $threads->newXThread($path, $display);
            } else {
                setCycleRuntimeStatus($title, 'stopped', 'X display cycles are not supported on Windows');
                addCycleRuntimeLog($title, 'X display cycles are not supported on Windows');
            }
        } else {
            $pipe_id = startCycleThread($threads, $title, $path);
        }
        if ($pipe_id && isset($title)) {
            setCycleRuntimeStatus($title, 'starting');
            $pipes[$pipe_id] = $path;
            $is_running[$title] = $pipe_id;
            $started_when[$title] = time();
            echo "OK" . PHP_EOL;
        } else {
            $to_start[$title] = time() + reportCycleRuntimeFailure($title, 'Initial process start failed: ' . $path);
            echo "FAILED" . PHP_EOL;
        }
    }
}

DebMes("ALL CYCLES STARTED", 'boot');
echo "ALL CYCLES STARTED" . PHP_EOL;

$last_restart = array();

$last_cycles_control_check = time();
$cycleReloadStarted = 0;

$last_no_threads_log = 0;
$last_cache_failure = 0;

$pauseStartedAt = 0;
$pauseReportedAt = 0;
$missingSince = array();
$topologyEventId = -1;
$topologyScannedAt = 0;

$thisComputerObject = getObject('Computer.ThisComputer');
$supervisorFailures = 0;
$cycleMaintenance->endStartup();

while (true) {
    try {
    $cycleUpdate = $cycleMaintenance->active();
    if ($cycleUpdate !== null) {
        $to_start = array();
        if (!$pauseStartedAt) {
            $pauseStartedAt = time();
            $pauseReportedAt = 0;
            DebMes('System update pause started', 'boot');
            addCycleRuntimeLog('cycle_controller', 'System update pause started');
        }
        // Quiesce before any DB/cache operation: schema changes or an unavailable
        // store must not block termination and the update acknowledgement.
        $ownerCycle = (string)($cycleUpdate['owner_cycle'] ?? '');
        $unpaused = $threads->commandLines;
        $blocked = array();
        foreach ($threads->commandLines as $pauseId => $pauseCommand) {
            if (!preg_match('/(cycle_.+?)\.php/is', $pauseCommand, $pauseMatch)) {
                // Not a supervised cycle: nothing this pause can wait for.
                unset($unpaused[$pauseId]);
                continue;
            }
            $pauseTitle = $pauseMatch[1];
            if ($ownerCycle !== '' && $pauseTitle === $ownerCycle) {
                // The updater itself keeps running until the file replacement ends.
                unset($unpaused[$pauseId]);
                continue;
            }
            if (($to_stop[$pauseTitle] ?? 0) > time()) {
                $blocked[$pauseTitle] = $pauseTitle;
                continue;
            }
            if (!$threads->closeThread($pauseId)) {
                $to_stop[$pauseTitle] = time() + 5;
                $blocked[$pauseTitle] = $pauseTitle;
                echo date('Y-m-d H:i:s') . ' CRITICAL: update pause cannot terminate ' . $pauseTitle . PHP_EOL;
                continue;
            }
            unset($unpaused[$pauseId], $is_running[$pauseTitle], $started_when[$pauseTitle], $to_stop[$pauseTitle]);
            setCycleRuntimeStatus($pauseTitle, 'stopping', 'Stopped for a system update');
            addCycleRuntimeLog($pauseTitle, 'Stopped for a system update');
            echo date('Y-m-d H:i:s') . ' Update pause: stopped ' . $pauseTitle . PHP_EOL;
        }
        // Drain close notifications without treating this intentional pause as a crash.
        $threads->iteration();
        if ($blocked !== array()) {
            $cycleMaintenance->publishBlocked($cycleUpdate, array_values($blocked));
            if ((time() - $pauseReportedAt) >= 30) {
                $pauseReportedAt = time();
                $message = 'System update pause is waiting for: ' . implode(', ', $blocked);
                echo date('Y-m-d H:i:s') . ' ' . $message . PHP_EOL;
                DebMes($message, 'boot', 'warning');
            }
        }
        if ($unpaused === array()) $cycleMaintenance->acknowledge($cycleUpdate);
        $startupPending = true;
        $cycleSupervisor->touch(array('updating' => true, 'startup_pending' => true, 'cycles' => array()));
        $supervisorFailures = 0;
        sleep(1);
        continue;
    }
    if ($pauseStartedAt) {
        $pauseStartedAt = 0;
        // The pause stopped the children on purpose. A reboot flag drives the
        // normal restart after a successful update; without one (aborted update)
        // bring the enabled cycles back here, so they are not reported as crashes.
        if (!isRebootRequired()) {
            $to_start = $to_stop = array();
            foreach ($cycleTitles as $resumeTitle) {
                if (!$cycleSupervisor->isDesiredRunning($resumeTitle) || isset($is_running[$resumeTitle])) {
                    continue;
                }
                $to_start[$resumeTitle] = time() + 2;
                setCycleRuntimeStatus($resumeTitle, 'starting', 'Restarting after a system update pause');
            }
        }
        DebMes('System update pause finished', 'boot');
        addCycleRuntimeLog('cycle_controller', 'System update pause finished');
    }
    $result = $threads->iteration();
    if ($result === false) {
        if ($cycleUpdate === null && !isRebootRequired() && (time() - $last_no_threads_log) >= 30) {
            DebMes('No active cycle threads left. Scheduling all enabled cycles for restart.', 'boot', 'warning');
            addCycleRuntimeLog('cycle_controller', 'No active cycle threads left. Scheduling all enabled cycles for restart.');
            $last_no_threads_log = time();
        }
        $is_running = array();
        foreach ($cycles as $path) {
            if (!preg_match('/(cycle_.+?)\.php/is', $path, $m)) {
                continue;
            }
            $title = $m[1];
            if ($cycleReloadStarted || $cycleUpdate !== null || isRebootRequired() || !$cycleSupervisor->isDesiredRunning($title)) {
                continue;
            }
            if (!isset($to_start[$title])) {
                $to_start[$title] = time() + 2;
                setCycleRuntimeStatus($title, 'starting', 'Scheduled after controller detected no active threads');
                addCycleRuntimeLog($title, 'Scheduled after controller detected no active threads');
            }
        }
        $result = '';
        sleep(1);
    }

    if ((time() - $last_cycles_control_check) >= 5) {

        $last_cycles_control_check = time();
        // Keep the supervised set in sync with the scripts directory. Events point
        // at a topology change immediately; a periodic scan remains as a safety net
        // for files removed by hand or by git.
        $topologyChanged = false;
        try {
            $currentTopologyEvent = \MajorDoMo\Core\Events\EventBus::lastId(array(
                \MajorDoMo\Core\Events\SystemEvents::MODULE_INSTALLED,
                \MajorDoMo\Core\Events\SystemEvents::MODULE_REMOVED,
                \MajorDoMo\Core\Events\SystemEvents::MODULE_UPDATED,
                \MajorDoMo\Core\Events\SystemEvents::CYCLE_SCRIPT_ADDED,
                \MajorDoMo\Core\Events\SystemEvents::CYCLE_SCRIPT_REMOVED,
            ));
            if ($currentTopologyEvent !== $topologyEventId) {
                $topologyEventId = $currentTopologyEvent;
                $topologyChanged = true;
            }
        } catch (Throwable $error) {
            $topologyChanged = true;
        }
        if (!$topologyChanged && (time() - $topologyScannedAt) < 60) {
            $discovered_titles = $cycleTitles;
            $discovered_cycles = $cycles;
        } else {
            $topologyScannedAt = time();
            $discovered_cycles = $discovered_titles = array();
            if ($cycles_dir = @opendir(ROOT . 'scripts')) {
                while (($cycle_file = readdir($cycles_dir)) !== false) {
                    if (!preg_match('/^cycle_.+?\.php$/D', $cycle_file)) {
                        continue;
                    }
                    $discovered_cycles[] = './scripts/' . $cycle_file;
                    $discovered_titles[] = substr($cycle_file, 0, -4);
                }
                closedir($cycles_dir);
            }
        }
        if ($discovered_titles !== array()) {
            foreach (array_diff($discovered_titles, $cycleTitles) as $discovered_title) {
                $to_start[$discovered_title] = time() + 2;
                setCycleRuntimeStatus($discovered_title, 'starting', 'Cycle script discovered');
                addCycleRuntimeLog($discovered_title, 'Cycle script discovered; starting');
                DebMes('Cycle ' . $discovered_title . ' script discovered; starting', 'boot');
                try {
                    \MajorDoMo\Core\Events\SystemEvents::cycleScriptAdded($discovered_title);
                } catch (Throwable $error) {
                    error_log('Cannot emit cycle added event: ' . $error->getMessage());
                }
            }
            foreach (array_diff($cycleTitles, $discovered_titles) as $removed_title) {
                unset($to_start[$removed_title], $to_stop[$removed_title], $missingSince[$removed_title], $started_when[$removed_title]);
                $message = 'Cycle ' . $removed_title . ' script was removed; supervision stopped';
                DebMes($message, 'boot', 'warning');
                addCycleRuntimeLog('cycle_controller', $message);
                echo date('Y-m-d H:i:s') . ' ' . $message . PHP_EOL;
                try {
                    \MajorDoMo\Core\Events\SystemEvents::cycleScriptRemoved($removed_title);
                } catch (Throwable $error) {
                    error_log('Cannot emit cycle removed event: ' . $error->getMessage());
                }
            }
            $cycleTitles = $discovered_titles;
            $cycles = $discovered_cycles;
        }
        $cyclesControls = $cyclesTimestamps = array();
        $cycle_cache_available = true;
        try {
            $tmpcyclesTimestamps = \MajorDoMo\Core\Core::cache()->cycles();
        } catch (Throwable $error) {
            $tmpcyclesTimestamps = array();
            $cycle_cache_available = false;
            if (time() - $last_cache_failure >= 30) {
                $last_cache_failure = time();
                $message = 'CRITICAL: cycle heartbeat storage is unavailable; process monitoring continues: ' . $error->getMessage();
                echo date('Y-m-d H:i:s') . ' ' . $message . PHP_EOL;
                DebMes($message, 'boot');
            }
        }

        $total = count($tmpcyclesTimestamps);
        foreach ($tmpcyclesTimestamps as $k => $v) {
            if (strpos($v['TITLE'], 'Run') !== FALSE) {
                $cyclesTimestamps[$v['TITLE']] = $v['VALUE'];
            } else if (strpos($v['TITLE'], 'Control') !== FALSE) {
                $cyclesControls[$v['TITLE']] = $v['VALUE'];
            }
        }

        $seen = array();
        for ($i = 0; $i < $total; $i++) {
            $title = $tmpcyclesTimestamps[$i]['TITLE'];
            $title = preg_replace('/Run$/', '', $title);
            $title = preg_replace('/Control$/', '', $title);
            if (isset($seen[$title])) {
                continue;
            }
            $seen[$title] = 1;
            $control = '';

            if (isset($cyclesControls[$title . 'Control'])) $control = $cyclesControls[$title . 'Control'];
            if ($control != '') {
                DebMes("Got control command '$control' for " . $title, 'boot');
                addCycleRuntimeLog($title, "Got control command: " . $control);
                if ($control == 'stop') {
                    // `disable` writes both the desired state and a legacy stop
                    // command; do not downgrade "disabled" to "stopped".
                    if ($cycleStateStore->desired($title) !== \MajorDoMo\Core\Cycles\CycleStateStore::DISABLED) {
                        $cycleStateStore->set($title, \MajorDoMo\Core\Cycles\CycleStateStore::STOPPED);
                    }
                    $to_stop[$title] = time();
                    setCycleRuntimeStatus($title, 'stopping');
                    // Explicit stop must cancel any delayed start/restart requests.
                    unset($to_start[$title]);
                } elseif ($control == 'start') {
                    $cycleWatchdog->reset($title);
                    $cycleStateStore->set($title, \MajorDoMo\Core\Cycles\CycleStateStore::RUNNING);
                    unset($to_stop[$title]);
                    if (!isset($is_running[$title])) {
                        $to_start[$title] = time() + 2;
                        setCycleRuntimeStatus($title, 'starting');
                    } else {
                        setCycleRuntimeStatus($title, 'running');
                    }
                } elseif ($control == 'restart') {
                    $cycleWatchdog->reset($title);
                    $cycleStateStore->set($title, \MajorDoMo\Core\Cycles\CycleStateStore::RUNNING);
                    $to_stop[$title] = time();
                    $to_start[$title] = time() + 2;
                    setCycleRuntimeStatus($title, isset($is_running[$title]) ? 'stopping' : 'starting');
                }
                setGlobal($title . 'Control', '');
            }

        }

        $is_running = array();

        foreach ($threads->commandLines as $id => $cmd) {
            if (preg_match('/(cycle_.+?)\.php/is', $cmd, $m)) {
                $title = $m[1];
                $is_running[$title] = $id;
                if (!isset($started_when[$title])) $started_when[$title] = time();
                $cycle_updated_timestamp = $cyclesTimestamps[$title . 'Run'] ?? null;
                if (isset($to_stop[$title])) {
                    setCycleRuntimeStatus($title, 'stopping');
                } elseif ($cycle_updated_timestamp >= $started_when[$title] && $cycle_updated_timestamp <= time() + 5
                    && ((time() - (int)$cycle_updated_timestamp) < $cycleWatchdog->timeout($title))) {
                    setCycleRuntimeStatus($title, 'running');
                } elseif ((time() - $started_when[$title]) >= $cycleWatchdog->timeout($title, true)) {
                    setCycleRuntimeStatus($title, 'hang');
                } else {
                    setCycleRuntimeStatus($title, 'starting');
                }
                if ($cycle_cache_available && !$cycleReloadStarted && $cycleUpdate === null && !isRebootRequired() && $cycleSupervisor->isDesiredRunning($title)
                    && !isset($to_start[$title]) && !isset($to_stop[$title])) {
                    $reason = $cycleWatchdog->stalled($title, $started_when[$title], (int)$cycle_updated_timestamp, time());
                    if ($reason !== null) {
                        $info = $threads->getThreadInfo($id);
                        $reason .= '; pid=' . ($info['pid'] ?? 'unknown') . '; last output: ' . substr(trim($info['output'] ?? ''), -1000);
                        $to_start[$title] = time() + reportCycleRuntimeFailure($title, $reason, 'cycle_hang');
                        $to_stop[$title] = time();
                    }
                }
            }
        }

        $cycleSupervisor->reconcile($cycleTitles, $is_running, $to_start, $to_stop);
        // Используем только уже полученные результаты проверки процессов и heartbeat.
        // Снимок нужен странице ожидания даже тогда, когда хранилище кэша недоступно.
        $startupRuntime = array();
        $startupEntries = $cycleStateStore->entries();
        $startupComplete = true;
        foreach ($cycleTitles as $startupTitle) {
            $pid = isset($is_running[$startupTitle]) ? $threads->runningPid($is_running[$startupTitle]) : 0;
            $heartbeat = (int)($cyclesTimestamps[$startupTitle . 'Run'] ?? 0);
            $started = (int)($started_when[$startupTitle] ?? 0);
            $online = $pid > 0 && $started > 0 && $heartbeat >= $started && $heartbeat <= time() + 5
                && time() - $heartbeat < $cycleWatchdog->timeout($startupTitle);
            $startupRuntime[$startupTitle] = array('pid' => $pid, 'online' => $online, 'stopping' => isset($to_stop[$startupTitle]),
                'started_at' => $started, 'heartbeat_at' => $heartbeat);
            $entry = $startupEntries[$startupTitle] ?? array();
            if (($entry['desired'] ?? 'running') === 'running' && (!$online || isset($to_stop[$startupTitle]) || !empty($entry['failure']))) $startupComplete = false;
        }
        $mainRuntime = $startupRuntime['cycle_main'] ?? array();
        $mainReadyNow = !empty($mainRuntime['online']) && empty($mainRuntime['stopping']) && $mainReadiness->ready((int)($mainRuntime['pid'] ?? 0));
        $startupRestarting = isRebootRequired() || $cycleReloadStarted > 0;
        if (!$mainReadyNow || $startupRestarting) $startupPending = true;
        elseif ($startupComplete && !$cycleStateStore->isHeld()) $startupPending = false;
        $cycleSupervisor->touch(array('updating' => $startupRestarting, 'startup_pending' => $startupPending, 'cycles' => $startupRuntime));
        // Recover even if a controller exception interrupted handling a close notification.
        // Only report after a second tick: a process that just exited still has its
        // close notification in flight, and an update pause may have stopped it on purpose.
        if (!$cycleReloadStarted && $cycleUpdate === null && !isRebootRequired() && strpos((string)$result, 'THREAD CLOSED:') === false) {
            foreach ($cycleTitles as $missingTitle) {
                $missing = $cycleSupervisor->isDesiredRunning($missingTitle) && !isset($is_running[$missingTitle])
                    && !isset($to_start[$missingTitle]) && !isset($to_stop[$missingTitle]);
                if (!$missing) {
                    unset($missingSince[$missingTitle]);
                    continue;
                }
                if (!isset($missingSince[$missingTitle])) {
                    $missingSince[$missingTitle] = time();
                    continue;
                }
                if ((time() - $missingSince[$missingTitle]) < 6) {
                    continue;
                }
                unset($missingSince[$missingTitle]);
                $to_start[$missingTitle] = time() + reportCycleRuntimeFailure($missingTitle, 'Process is missing from the supervisor registry');
            }
        }

        if ($cycleSupervisor->reloadRequested() && !$cycleReloadStarted && $cycleUpdate === null) {
            $cycleReloadStarted = time();
            $to_start = array();
            foreach ($is_running as $reloadTitle => $reloadId) {
                $to_stop[$reloadTitle] = time();
            }
            DebMes('Supervisor reload requested: stopping cycles before exit', 'boot');
            addCycleRuntimeLog('cycle_controller', 'Supervisor reload requested: stopping cycles before exit');
        }
        if ($cycleReloadStarted && empty($is_running)) {
            DebMes('Supervisor reload complete: exiting for restart with new settings', 'boot');
            $mainCycleShutdownExpected = true;
            $cycleSupervisor->shutdown();
            exit;
        }
    }


    if ($cycleUpdate !== null) {
        $reboot_timer = 0;
    } elseif (isRebootRequired()) {
        if (!$reboot_timer) {
            $reboot_timer = time();
        } elseif ((time() - $reboot_timer) > 10) {
            $reboot_reason = trim((string)@file_get_contents(ROOT . 'reboot'));
            $reboot_timer = 0;
            // force close all running threads
            DebMes("Force closing all running services. Reboot reason: " . $reboot_reason, 'boot');
            $to_start = array();
            foreach ($is_running as $k => $v) {
                $to_stop[$k] = time();
            }
            resetRebootRequired();
            foreach ($cycles as $path) {
                if (!preg_match('/(cycle_.+?)\.php/is', $path, $m)) {
                    continue;
                }
                $title = $m[1];
                if (!$cycleSupervisor->isDesiredRunning($title) || getGlobal($title . 'Disabled')) {
                    continue;
                }
                $to_start[$title] = time() + 5;
                setCycleRuntimeStatus($title, 'starting', 'Scheduled after reboot flag reset');
                addCycleRuntimeLog($title, 'Scheduled after reboot flag reset');
            }
        }
    } else {
        $reboot_timer = 0;
    }

    foreach ($to_stop as $title => $tm) {

        if ($tm <= time()) {
            if (isset($is_running[$title])) {
                $id = $is_running[$title];
                DebMes("Force closing service " . $title . " (id: " . $id . ")", 'boot');
                setCycleRuntimeStatus($title, 'stopping');
                addCycleRuntimeLog($title, 'Force closing service');
                $expected_exits[$id] = true;
                if (!$threads->closeThread($id)) {
                    $to_stop[$title] = time() + 5;
                    reportCycleRuntimeFailure($title, 'Unable to terminate process; replacement is blocked to avoid duplicate cycles');
                    continue;
                }
                unset($is_running[$title]);
                unset($started_when[$title]);
            }
            unset($to_stop[$title]);
        }
    }

    foreach ($to_start as $title => $tm) {
        if ($cycleReloadStarted) {
            unset($to_start[$title]);
            continue;
        }
        if (!$cycleSupervisor->isDesiredRunning($title) || $cycleUpdate !== null || isRebootRequired()) {
            unset($to_start[$title]);
            continue;
        }
        if (isset($is_running[$title], $to_stop[$title])) continue;
        if (!isset($is_running[$title]) && !$mayStartCycle($title)) {
            $to_start[$title] = time() + 1;
            setCycleRuntimeStatus($title, 'starting', 'Waiting for cycle_main readiness');
            continue;
        }
        if ($tm <= time()) {
            if (!isset($is_running[$title])) {
                $cmd = './scripts/' . $title . '.php';
                DebMes("Starting service " . $title . ' (' . $cmd . ')', 'boot');
                setCycleRuntimeStatus($title, 'starting');
                addCycleRuntimeLog($title, 'Starting service ' . $cmd);
                $pipe_id = startCycleThread($threads, $title, $cmd);
                if ($pipe_id) {
                    $is_running[$title] = $pipe_id;
                    $started_when[$title] = time();
                } else {
                    $to_start[$title] = time() + reportCycleRuntimeFailure($title, 'Process start failed: ' . $cmd);
                    continue;
                }
            } else {
                DebMes("Got to_start command for " . $title . ' but looks like it is already running', 'boot');
            }
            unset($to_stop[$title]);
            unset($to_start[$title]);
        }
    }

    if (!empty($result)) {
        if (preg_match_all('/THREAD OUTPUT:\s*\[(.*?)\]\s*\n(.*?)\nTHREAD OUTPUT END/is', $result, $outputMatches, PREG_SET_ORDER)) {
            $total_output = count($outputMatches);
            for ($io = 0; $io < $total_output; $io++) {
                if (preg_match('/(cycle_.+?)\.php/is', $outputMatches[$io][1], $m)) {
                    addCycleRuntimeLog($m[1], $outputMatches[$io][2]);
                }
            }
        }
        $closePattern = '/THREAD CLOSED:\s*\[(.*?)\](?:\s+EXIT_CODE=([-\d]+)\s+TERM_SIG=([-\d]+)\s+STOP_SIG=([-\d]+))?(?:\s+THREAD_ID=(\d+))?/is';
        if (preg_match_all($closePattern, $result, $matches, PREG_SET_ORDER) && !isRebootRequired()) {
            $total_m = count($matches);
            for ($im = 0; $im < $total_m; $im++) {
                $closed_thread = $matches[$im][1];
                $exit_code = isset($matches[$im][2]) && $matches[$im][2] !== '' ? (int)$matches[$im][2] : null;
                $term_sig = isset($matches[$im][3]) && $matches[$im][3] !== '' ? (int)$matches[$im][3] : null;
                $closed_id = (int)($matches[$im][5] ?? 0);
                $thread_details = $threads->takeClosedDetails($closed_id);
                $cycle_title = '';
                $need_restart = 0;
                $last_error = '';
                $stop_requested = false;
                if (preg_match('/(cycle_.+?)\.php/is', $closed_thread, $m)) {
                    $cycle_title = $m[1];
                    if (!in_array($cycle_title, $cycleTitles, true)) {
                        // The script was removed (e.g. with its module): do not
                        // treat the leftover process as a crash and restart it.
                        unset($is_running[$cycle_title], $to_start[$cycle_title], $to_stop[$cycle_title], $started_when[$cycle_title]);
                        continue;
                    }
                    try { $last_error = checkCycleFromCache($cycle_title . 'LastError'); }
                    catch (Throwable $error) {
                        $last_error = '';
                        error_log('Cannot read cycle error: ' . $error->getMessage());
                    }
                    if ($last_error === false) {
                        $last_error = '';
                    }
                    DebMes("Thread closed: " . $cycle_title, 'boot');
                    $stop_requested = isset($expected_exits[$closed_id]) || isset($to_stop[$cycle_title]);
                    unset($expected_exits[$closed_id]);
                    $new_process_running = isset($is_running[$cycle_title]) && $is_running[$cycle_title] !== $closed_id;
                    if (!$new_process_running) {
                        unset($is_running[$cycle_title], $to_stop[$cycle_title], $started_when[$cycle_title]);
                        try { setGlobal($cycle_title . 'Run', ''); } catch (Throwable $error) { error_log('Cannot clear stopped cycle heartbeat: ' . $error->getMessage()); }
                        setCycleRuntimeStatus($cycle_title, 'stopped', 'Thread closed');
                    }
                    addCycleRuntimeLog($cycle_title, 'Thread closed. Exit code: ' . (string)$exit_code . ', term signal: ' . (string)$term_sig);
                    if (!$cycleSupervisor->isDesiredRunning($cycle_title)) {
                        // Intentional stop/disable: this is not a crash and must
                        // not create system errors or trigger auto-recovery.
                        unset($to_start[$cycle_title], $to_stop[$cycle_title], $started_when[$cycle_title]);
                        $disabled = $cycleSupervisor->isDisabled($cycle_title);
                        $details = $disabled ? 'Disabled by administrator' : 'Stopped by administrator';
                        setCycleRuntimeStatus(
                            $cycle_title,
                            $disabled ? 'disabled' : 'stopped',
                            $details
                        );
                        addCycleRuntimeLog($cycle_title, $details);
                        continue;
                    }
                    $need_restart = !$stop_requested && !$new_process_running;
                }
                if ($need_restart && $cycle_title && !$cycleReloadStarted) {
                    if (!isset($to_start[$cycle_title])) {
                        $details = buildCycleStopReason(
                                $cycle_title,
                                $closed_thread,
                                $exit_code,
                                $term_sig,
                                $stop_requested,
                                isset($to_start[$cycle_title]),
                                $last_error
                            );
                        $details .= "\nPID: " . ($thread_details['pid'] ?? 'unknown') . "\nLast process output: " . substr(trim($thread_details['output'] ?? ''), -2000);
                        $to_start[$cycle_title] = time() + reportCycleRuntimeFailure($cycle_title, $details);
                    }
                    $started_when[$cycle_title] = $to_start[$cycle_title];
                }
            }
        }
    }
    $supervisorFailures = 0;
    } catch (Throwable $error) {
        $message = 'CRITICAL: supervisor iteration failed: ' . get_class($error) . ': ' . $error->getMessage()
            . ' in ' . $error->getFile() . ':' . $error->getLine();
        echo date('Y-m-d H:i:s') . ' ' . $message . PHP_EOL;
        error_log($message);
        if (++$supervisorFailures >= 3) {
            error_log('CRITICAL: supervisor failed three times consecutively; exiting for service-manager recovery');
            exit(1);
        }
        sleep(1);
    }
}

$mainCycleShutdownExpected = true;
resetRebootRequired();
