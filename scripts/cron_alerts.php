#!/usr/bin/env php
<?php
/**
 * Script CRON - Alertes SupportCredits
 *
 * À lancer quotidiennement (ex: 8h du matin)
 * Crontab: 0 8 * * * php /path/to/dolibarr/custom/supportcredits/scripts/cron_alerts.php
 *
 * Ce script :
 * 1. Marque les carnets périmés
 * 2. Envoie des alertes "peu de tickets restants"
 * 3. Envoie des alertes "carnet bientôt périmé"
 * @package SupportCredits
 * @author  inno³
 * @version 1.6.2
 */

// ── Bootstrap Dolibarr ──────────────────────────────────────────────────────
// Ce bloc est ignoré si le script est inclus depuis le scheduler Dolibarr
// (DOL_DOCUMENT_ROOT déjà défini, $db et $conf disponibles en global)
if (!defined('DOL_DOCUMENT_ROOT')) {
    define('NOREQUIREUSER',  '1');
    define('NOREQUIREDB',    '0');
    define('NOREQUIRESOC',   '1');
    define('NOREQUIRETRAN',  '1');
    define('NOCSRFCHECK',    '1');
    define('NOOUTPUT',       '1');

    // Load Dolibarr environment (bootstrap officiel modulebuilder + fallback Cloudron)
    $res = 0;
    if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
        $res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
    }
    if (!$res) {
        $tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
        $tmp2 = realpath(__FILE__);
        $i = strlen($tmp) - 1; $j = strlen($tmp2) - 1;
        while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) { $i--; $j--; }
        if ($i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
            $res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
        } elseif ($i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
            $res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
        }
    }
    if (!$res && file_exists("../main.inc.php"))       $res = @include "../main.inc.php";
    if (!$res && file_exists("../../main.inc.php"))    $res = @include "../../main.inc.php";
    if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
    if (!$res && file_exists('/app/code/htdocs/main.inc.php')) {
        $res = @include '/app/code/htdocs/main.inc.php';
    }
    if (!$res) die("Impossible de trouver main.inc.php.\n");
}

dol_include_once('/supportcredits/class/supportcarnet.class.php');
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';

$langs->load('supportcredits@supportcredits');

$now   = date('Y-m-d');
$today = new DateTime($now);
$alert_expiry_days    = (int) getDolGlobalString('SUPPORTCREDITS_ALERT_EXPIRY_DAYS', 60);
$alert_threshold_pct  = (int) getDolGlobalString('SUPPORTCREDITS_ALERT_THRESHOLD_PCT', 25);

$stats = array('expired' => 0, 'alert_low' => 0, 'alert_expiry' => 0);

// ── 1. Marquer les carnets périmés ──────────────────────────────────────────
$sql = "UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
        SET status = ".SupportCarnet::STATUS_EXPIRED."
        WHERE status = ".SupportCarnet::STATUS_ACTIVE."
        AND date_end < '".$db->escape($now)."'";
$resql = $db->query($sql);
if ($resql) {
    $stats['expired'] = $db->affected_rows($resql);
    if ($stats['expired'] > 0) {
        dol_syslog("SupportCredits CRON: ".$stats['expired']." carnet(s) marqué(s) périmés", LOG_INFO);
    }
}

// ── 2. Alertes "peu de tickets restants" ───────────────────────────────────
// Chercher les carnets actifs qui n'ont pas encore reçu l'alerte low
// et dont le niveau de tickets est en dessous du seuil
$sql = "SELECT c.rowid, c.ref, c.fk_soc, c.tickets_total, c.tickets_used,
               c.date_end, c.alert_low_sent,
               s.nom as soc_name, s.email as soc_email
        FROM ".MAIN_DB_PREFIX."supportcredits_carnet c
        LEFT JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c.fk_soc
        WHERE c.status = ".SupportCarnet::STATUS_ACTIVE."
        AND c.date_end >= '".$db->escape($now)."'
        AND c.alert_low_sent = 0
        AND c.tickets_total > 0
        AND ((c.tickets_total - c.tickets_used) * 100 / c.tickets_total) <= ".(int)$alert_threshold_pct;

$resql = $db->query($sql);
if ($resql) {
    while ($obj = $db->fetch_object($resql)) {
        $remaining = $obj->tickets_total - $obj->tickets_used;
        $pct = round($remaining * 100 / $obj->tickets_total);

        // Vérifier si c'est le dernier carnet actif pour ce client
        $sql2 = "SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."supportcredits_carnet
                 WHERE fk_soc = ".(int)$obj->fk_soc."
                 AND status = ".SupportCarnet::STATUS_ACTIVE."
                 AND date_end >= '".$db->escape($now)."'
                 AND rowid != ".(int)$obj->rowid;
        $r2 = $db->query($sql2);
        $o2 = $db->fetch_object($r2);
        $is_last_carnet = ($o2->nb == 0);

        if ($is_last_carnet) {
            // Envoyer l'alerte
            $sent = sendAlertLowTickets($obj, $remaining, $pct);
            if ($sent) {
                $db->query("UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                            SET alert_low_sent = 1, date_alert_sent = '".dol_print_date(dol_now(), 'dayhour')."'
                            WHERE rowid = ".(int)$obj->rowid);
                $stats['alert_low']++;
            }
        }
    }
}

// ── 3. Alertes "carnet bientôt périmé" ─────────────────────────────────────
$alert_date = date('Y-m-d', strtotime("+{$alert_expiry_days} days"));

$sql = "SELECT c.rowid, c.ref, c.fk_soc, c.tickets_total, c.tickets_used,
               c.date_end, c.alert_expiry_sent,
               s.nom as soc_name, s.email as soc_email
        FROM ".MAIN_DB_PREFIX."supportcredits_carnet c
        LEFT JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c.fk_soc
        WHERE c.status = ".SupportCarnet::STATUS_ACTIVE."
        AND c.date_end >= '".$db->escape($now)."'
        AND c.date_end <= '".$db->escape($alert_date)."'
        AND c.alert_expiry_sent = 0
        AND (c.tickets_total - c.tickets_used) > 0";

$resql = $db->query($sql);
if ($resql) {
    while ($obj = $db->fetch_object($resql)) {
        $remaining    = $obj->tickets_total - $obj->tickets_used;
        $end_dt       = new DateTime($obj->date_end);
        $days_left    = (int) $today->diff($end_dt)->days;

        $sent = sendAlertExpiryUpcoming($obj, $remaining, $days_left);
        if ($sent) {
            $db->query("UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                        SET alert_expiry_sent = 1, date_alert_sent = '".dol_print_date(dol_now(), 'dayhour')."'
                        WHERE rowid = ".(int)$obj->rowid);
            $stats['alert_expiry']++;
        }
    }
}

// ── Résumé ──────────────────────────────────────────────────────────────────
$msg = sprintf(
    "SupportCredits CRON terminé : %d périmé(s), %d alerte(s) tickets bas, %d alerte(s) expiration proche",
    $stats['expired'], $stats['alert_low'], $stats['alert_expiry']
);
dol_syslog($msg, LOG_INFO);
print $msg."\n";


// ══════════════════════════════════════════════════════════════════════════════
// Fonctions d'envoi d'alertes
// ══════════════════════════════════════════════════════════════════════════════

/**
 * Alerte "il ne reste plus que X tickets dans votre dernier carnet actif"
 */
function sendAlertLowTickets($carnet_obj, $remaining, $pct)
{
    global $db, $langs, $conf;

    require_once DOL_DOCUMENT_ROOT.'/core/class/CMailFile.class.php';
    require_once DOL_DOCUMENT_ROOT.'/core/class/contacts.class.php';

    $subject = "[inno³ Support] /!\\ Plus que {$remaining} ticket(s) restant(s) — carnet {$carnet_obj->ref}";
    $body = buildEmailBody_LowTickets($carnet_obj, $remaining, $pct);

    return dispatchSupportAlert($carnet_obj->fk_soc, $subject, $body, $carnet_obj->ref);
}

/**
 * Alerte "votre carnet expire dans X jours avec Y tickets non utilisés"
 */
function sendAlertExpiryUpcoming($carnet_obj, $remaining, $days_left)
{
    global $db, $langs, $conf;

    require_once DOL_DOCUMENT_ROOT.'/core/class/CMailFile.class.php';

    $subject = "[inno³ Support] Carnet {$carnet_obj->ref} expire dans {$days_left} jour(s)";
    $body = buildEmailBody_Expiry($carnet_obj, $remaining, $days_left);

    return dispatchSupportAlert($carnet_obj->fk_soc, $subject, $body, $carnet_obj->ref);
}

/**
 * Envoie l'alerte au client ET à l'équipe inno³
 */
function dispatchSupportAlert($fk_soc, $subject, $body, $carnet_ref)
{
    global $db, $conf;

    require_once DOL_DOCUMENT_ROOT.'/core/class/CMailFile.class.php';

    $recipients = array();

    // Contact(s) client principal du tiers
    $sql = "SELECT c.email FROM ".MAIN_DB_PREFIX."socpeople c
            JOIN ".MAIN_DB_PREFIX."societe_contacts sc ON sc.fk_socpeople = c.rowid
            WHERE sc.fk_soc = ".(int)$fk_soc."
            AND c.email != ''
            AND c.statut = 1
            LIMIT 3";
    $resql = $db->query($sql);
    while ($obj = $db->fetch_object($resql)) {
        $recipients[] = $obj->email;
    }
    // Email principal du tiers en fallback
    if (empty($recipients)) {
        $sql2 = "SELECT email FROM ".MAIN_DB_PREFIX."societe WHERE rowid = ".(int)$fk_soc;
        $r2 = $db->query($sql2);
        $o2 = $db->fetch_object($r2);
        if (!empty($o2->email)) $recipients[] = $o2->email;
    }

    // Email interne inno³ (MAIN_MAIL_EMAIL_FROM)
    $internal_email = getDolGlobalString('MAIN_MAIL_EMAIL_FROM', '');
    if ($internal_email) $recipients[] = $internal_email;

    if (empty($recipients)) {
        dol_syslog("SupportCredits CRON: aucun destinataire trouvé pour carnet {$carnet_ref}", LOG_WARNING);
        return false;
    }

    $to = implode(',', array_unique($recipients));
    $mail = new CMailFile(
        $subject,
        $to,
        getDolGlobalString('MAIN_MAIL_EMAIL_FROM', ''),
        $body,
        array(), array(), array(),
        '', '',
        0, 1  // ishtml=1
    );

    $result = $mail->sendfile();
    dol_syslog("SupportCredits CRON: alerte envoyée à {$to} pour carnet {$carnet_ref} — ".($result ? 'OK' : 'ERREUR'), LOG_INFO);
    return (bool) $result;
}

// buildAllCarnetsTable() → déléguée à sc_build_carnets_recap_html() dans lib/supportcredits.lib.php


function buildEmailBody_LowTickets($obj, $remaining, $pct)
{
    global $db;
    dol_include_once('/supportcredits/lib/supportcredits.lib.php');
    $expiry    = dol_print_date(dol_stringtotime($obj->date_end), 'day');
    $recap     = sc_build_carnets_recap_html($db, (int)$obj->fk_soc);
    return '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>'."
    <div style='font-family:Arial,sans-serif;max-width:620px;margin:auto;padding:20px'>
        <h2 style='color:#e67e22;margin:0 0 16px'><span class=\"fas fa-exclamation-triangle\" style=\"color:#e67e22\"></span> Votre cr&eacute;dit de support est presque &eacute;puis&eacute;</h2>
        <p>Bonjour,</p>
        <p>Votre carnet de support <strong>" . htmlspecialchars((string)$obj->ref, ENT_QUOTES) . "</strong>
           ne contient plus que <strong>{$remaining} ticket(s)</strong> ({$pct}% restant).</p>
        <p>Ce carnet est valide jusqu'au <strong>{$expiry}</strong>.</p>
        <p>Si vous souhaitez renouveler votre contrat de support ou acheter des tickets suppl&eacute;mentaires,
           n'h&eacute;sitez pas &agrave; nous contacter.</p>
        {$recap}
        <hr style='margin-top:28px'>
        <p style='font-size:12px;color:#888'>inno&sup3; &mdash; Solutions open source &amp; communs num&eacute;riques</p>
    </div>".'</body></html>';
}

function buildEmailBody_Expiry($obj, $remaining, $days_left)
{
    global $db;
    dol_include_once('/supportcredits/lib/supportcredits.lib.php');
    $expiry = dol_print_date(dol_stringtotime($obj->date_end), 'day');
    $recap  = sc_build_carnets_recap_html($db, (int)$obj->fk_soc);
    return '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>'."
    <div style='font-family:Arial,sans-serif;max-width:620px;margin:auto;padding:20px'>
        <h2 style='color:#c0392b;margin:0 0 16px'><span class=\"fas fa-hourglass-half\" style=\"color:#e67e22\"></span> Votre carnet de support expire bient&ocirc;t</h2>
        <p>Bonjour,</p>
        <p>Votre carnet de support <strong>" . htmlspecialchars((string)$obj->ref, ENT_QUOTES) . "</strong>
           expirera dans <strong>{$days_left} jour(s)</strong> (le {$expiry}).</p>
        <p>Il vous reste encore <strong>{$remaining} ticket(s)</strong> non utilis&eacute;s.</p>
        <p>Les tickets non utilis&eacute;s &agrave; la date d'expiration seront perdus.
           Profitez-en avant l'&eacute;ch&eacute;ance ou contactez-nous pour anticiper le renouvellement.</p>
        {$recap}
        <hr style='margin-top:28px'>
        <p style='font-size:12px;color:#888'>inno&sup3; &mdash; Solutions open source &amp; communs num&eacute;riques</p>
    </div>".'</body></html>';
}
