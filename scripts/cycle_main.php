<?php

/**
 * 2026-11-11 — быстрый старт без тяжёлого обслуживания; готовность main подтверждается его PID.
 * 2026-12-23 — публикация этапов инициализации для страницы ожидания.
 */

chdir(dirname(__FILE__) . '/../');

include_once("./config.php");
$mainReadiness = new \MajorDoMo\Core\Cycles\CycleReadiness(ROOT);
$mainReadiness->markProgress('loader');
include_once("./lib/loader.php");
include_once("./lib/threads.php");

$mainReadiness->markProgress('settings');
include_once("./load_settings.php");
include_once(DIR_MODULES . "control_modules/control_modules.class.php");

$ctl = new control_modules();

setGlobal((str_replace('.php', '', basename(__FILE__))) . 'Run', time(), 1);
$cycleVarName = 'ThisComputer.' . str_replace('.php', '', basename(__FILE__)) . 'Run';

$mainReadiness->markProgress('startup');
setGlobal('ThisComputer.started_time', time());
// Пользовательский StartUp не должен задерживать запуск ядра или обрывать main.
if (!\MajorDoMo\Core\Core::queue()->enqueueRuntime('method', array(), 'ThisComputer.StartUp')) {
    throw new RuntimeException('Не удалось поставить ThisComputer.StartUp в очередь');
}
processSubscriptionsSafe('startup');

$mainReadiness->markProgress('timers');
$sqlQuery = "SELECT *
               FROM classes
              WHERE TITLE = 'timer'";

$timerClass = SQLSelectOne($sqlQuery);
$o_qry = 1;

if (!empty($timerClass['SUB_LIST'])) {
    $o_qry .= " AND (CLASS_ID IN (" . $timerClass['SUB_LIST'] . ")";
    $o_qry .= "  OR CLASS_ID = " . $timerClass['ID'] . ")";
} else {
    $o_qry .= " AND 0";
}

$old_minute = date('i');
$old_hour = date('h');
if (isset($_GET['onetime'])) {
    $old_minute = -1;
    if (date('i') == '00') {
        $old_hour = -1;
    }
}
$old_date = date('Y-m-d');

$checked_time = 0;
$started_time = time();
$objects = array();
$total = 0;

$mainReadiness->markReady();
echo date("H:i:s") . " running " . basename(__FILE__) . "\n";
set_time_limit(0);
while (1) {
    if (time() - $checked_time > 5) {
        $checked_time = time();
        setGlobal((str_replace('.php', '', basename(__FILE__))) . 'Run', time(), 1);

    }

    $m = date('i');
    $h = date('h');
    $dt = date('Y-m-d');

    #NewMinute
    if ($m != $old_minute) {

        $timestamp = time() - getGlobal('ThisComputer.started_time');
        setGlobal('ThisComputer.uptime', $timestamp);

        $years = floor($timestamp / 31536000);
        $days = floor(($timestamp - ($years * 31536000)) / 86400);
        $hours = floor(($timestamp - ($years * 31536000 + $days * 86400)) / 3600);
        $minutes = floor(($timestamp - ($years * 31536000 + $days * 86400 + $hours * 3600)) / 60);
        $timestring = '';
        if ($years > 0) {
            $timestring .= $years . 'y ';
        }
        if ($days > 0) {
            $timestring .= $days . 'd ';
        }
        if ($hours > 0) {
            $timestring .= $hours . 'h ';
        }
        if ($minutes > 0) {
            $timestring .= $minutes . 'm ';
        }
        setGlobal('ThisComputer.uptimeText', trim($timestring));

        processSubscriptionsSafe('MINUTELY');
        $sqlQuery = "SELECT ID, TITLE
                     FROM objects
                    WHERE $o_qry";

        $objects = SQLSelect($sqlQuery);
        $total = count($objects);

        for ($i = 0; $i < $total; $i++) {
            try {
            echo date('H:i:s') . ' ' . $objects[$i]['TITLE'] . "->onNewMinute\n";
            sg($objects[$i]['TITLE'] . '.time', date('Y-m-d H:i:s'));
            callMethodSafe($objects[$i]['TITLE'] . '.onNewMinute');
            } catch (Throwable $e) {
                DebMes('Error in onNewMinute for ' . $objects[$i]['TITLE'] . ': ' . $e->getMessage(), 'cycle_main', 'error');
            }
        }
        $old_minute = $m;
    }

    #NewHour
    if ($h != $old_hour) {
        processSubscriptionsSafe('HOURLY');
        for ($i = 0; $i < $total; $i++) {
            try {
            echo date('H:i:s') . ' ' . $objects[$i]['TITLE'] . "->onNewHour\n";
            callMethodSafe($objects[$i]['TITLE'] . '.onNewHour');
            } catch (Throwable $e) {
                DebMes('Error in onNewHour for ' . $objects[$i]['TITLE'] . ': ' . $e->getMessage(), 'cycle_main', 'error');
            }
        }
        $old_hour = $h;
    }

    #NewDay
    if ($dt != $old_date) {
        processSubscriptionsSafe('DAILY');
        for ($i = 0; $i < $total; $i++) {
            try {
            echo date('H:i:s') . ' ' . $objects[$i]['TITLE'] . "->onNewDay\n";
            callMethodSafe($objects[$i]['TITLE'] . '.onNewDay');
            } catch (Throwable $e) {
                DebMes('Error in onNewDay for ' . $objects[$i]['TITLE'] . ': ' . $e->getMessage(), 'cycle_main', 'error');
            }
        }
        $old_date = $dt;
    }

    if (file_exists('./reboot') || isset($_GET['onetime'])) {
        exit;
    }

    sleep(1);
}

DebMes("Unexpected close of cycle: " . basename(__FILE__), 'cycle_main', 'error');
