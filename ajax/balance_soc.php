<?php
/**
 * SupportCredits — Endpoint AJAX : solde de tickets d'un tiers
 *
 * Retourne un objet JSON {total, carnets[]} pour un socid donné.
 * Utilisé par le sélecteur de tiers dans la création de ticket pour
 * afficher le solde en temps réel sans rechargement de page.
 *
 * @package SupportCredits
 * @author  inno³
 * @version 1.6.2
 */

define('NOCSRFCHECK', 0); // on vérifie le token

// Bootstrap Dolibarr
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
if (!$res) { header('Content-Type: application/json'); echo json_encode(['error' => 'bootstrap']); exit; }

dol_include_once('/supportcredits/lib/inno3_common.lib.php');

// Vérifications
if (empty($conf->supportcredits->enabled)) {
    inno3_ajax_response(['error' => 'module disabled'], 403);
}
if (!$user->id) {
    inno3_ajax_response(['error' => 'not authenticated'], 403);
}

dol_include_once('/supportcredits/class/supportcarnet.class.php');

$socid = (int)GETPOST('socid', 'int');
if ($socid <= 0) {
    inno3_ajax_response(['total' => -1, 'carnets' => []]);
}

// Total tickets restants
$sql = "SELECT c.rowid, c.ref,
               c.tickets_total, c.tickets_used,
               (c.tickets_total - c.tickets_used) AS remaining,
               c.date_end,
               DATEDIFF(c.date_end, CURDATE()) AS days_left
        FROM " . MAIN_DB_PREFIX . "supportcredits_carnet c
        WHERE c.fk_soc = " . (int)$socid . "
          AND c.status = " . SupportCarnet::STATUS_ACTIVE . "
          AND c.date_end >= CURDATE()
        ORDER BY c.date_end ASC";

$resql = $db->query($sql);
if (!$resql) {
    inno3_ajax_response(['error' => $db->lasterror()], 500);
}

$carnets = [];
$total = 0;
while ($obj = $db->fetch_object($resql)) {
    $rem = max(0, (int)$obj->remaining);
    $total += $rem;
    $carnets[] = [
        'ref'      => $obj->ref,
        'remaining'=> $rem,
        'total'    => (int)$obj->tickets_total,
        'used'     => (int)$obj->tickets_used,
        'date_end' => substr($obj->date_end, 0, 10),
        'days_left'=> (int)$obj->days_left,
    ];
}

inno3_ajax_response([
    'total'   => $total,
    'carnets' => $carnets,
]);
