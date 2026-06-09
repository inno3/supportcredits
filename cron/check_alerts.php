#!/usr/bin/env php
<?php
/**
 * Script CRON — Alertes automatiques SupportCredits (v1.12.0)
 *
 * Vérifie quotidiennement les carnets de support et envoie un email récapitulatif
 * quand des carnets sont en alerte (crédits bas ou expiration proche).
 *
 * Peut être lancé :
 *  - Via le scheduler Dolibarr (Configuration → Tâches planifiées)
 *  - Via crontab : 0 8 * * * php /path/to/custom/supportcredits/cron/check_alerts.php
 *
 * @package SupportCredits
 * @author  inno³
 * @version 1.12.0
 */

// ── Bootstrap Dolibarr ──────────────────────────────────────────────────────
if (!defined('DOL_DOCUMENT_ROOT')) {
    define('NOREQUIREUSER',  '1');
    define('NOREQUIREDB',    '0');
    define('NOREQUIRESOC',   '1');
    define('NOREQUIRETRAN',  '1');
    define('NOCSRFCHECK',    '1');
    define('NOOUTPUT',       '1');

    $res = 0;
    if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
        $res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"] . "/main.inc.php";
    }
    if (!$res) {
        $tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
        $tmp2 = realpath(__FILE__);
        $i = strlen($tmp) - 1;
        $j = strlen($tmp2) - 1;
        while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
            $i--;
            $j--;
        }
        if ($i > 0 && file_exists(substr($tmp, 0, ($i + 1)) . "/main.inc.php")) {
            $res = @include substr($tmp, 0, ($i + 1)) . "/main.inc.php";
        } elseif ($i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1))) . "/main.inc.php")) {
            $res = @include dirname(substr($tmp, 0, ($i + 1))) . "/main.inc.php";
        }
    }
    if (!$res && file_exists("../../main.inc.php"))       $res = @include "../../main.inc.php";
    if (!$res && file_exists("../../../main.inc.php"))    $res = @include "../../../main.inc.php";
    if (!$res && file_exists("../../../../main.inc.php")) $res = @include "../../../../main.inc.php";
    if (!$res && file_exists('/app/code/htdocs/main.inc.php')) {
        $res = @include '/app/code/htdocs/main.inc.php';
    }
    if (!$res) {
        die("Impossible de trouver main.inc.php.\n");
    }
}

// ── Exécution ───────────────────────────────────────────────────────────────
dol_include_once('/supportcredits/class/supportcredits_cron.class.php');

$langs->load('supportcredits@supportcredits');

$cron = new SupportCreditsCron($db);
$result = $cron->cronCheckAlerts();

$msg = 'SupportCredits cron/check_alerts: ';
if ($result === 0) {
    $msg .= $cron->output;
    dol_syslog($msg, LOG_INFO);
} else {
    $msg .= 'ERROR — ' . $cron->error;
    dol_syslog($msg, LOG_ERR);
}

print $msg . "\n";
