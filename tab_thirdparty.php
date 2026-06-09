<?php
/**
 * Onglet SupportCredits sur la fiche tiers — page autonome
 * @package SupportCredits
 * @author  inno³
 * @version 1.7.0
 */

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
if (!$res) { http_response_code(500); die('SupportCredits: main.inc.php introuvable.'); }

dol_include_once('/supportcredits/lib/supportcredits.lib.php');

dol_include_once('/supportcredits/class/supportcarnet.class.php');
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

$langs->load('supportcredits@supportcredits');

if (!$user->hasRight('supportcredits', 'read')) accessforbidden();

$socid = GETPOST('socid', 'int');
if (!$socid) {
    header('Location: '.DOL_URL_ROOT.'/societe/list.php');
    exit;
}

$soc = new Societe($db);
$soc->fetch($socid);
if (!$soc->id) accessforbidden();

// ── Construction des onglets de la fiche tiers ───────────────────────────────
$head = societe_prepare_head($soc);

llxHeader('', $soc->nom.' — SupportCredits', '');

print dol_get_fiche_head($head, 'supportcredits_tab', $langs->trans("ThirdParty"), -1, 'company');

// Bannière fiche tiers (nom + statut)
$linkback = '<a href="'.DOL_URL_ROOT.'/societe/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
$morehtmlref = '';
dol_banner_tab($soc, 'socid', $linkback, 1, 'rowid', 'nom', $morehtmlref);

print dol_get_fiche_end();

// ── Navigation secondaire SupportCredits ──────────────────────────────────────
sc_subnav_html((int)$socid, 'overview');

// ── Contenu SupportCredits ────────────────────────────────────────────────────
print '<div style="padding:10px 0">';

$summary = SupportCarnet::getSummaryForSoc($db, $socid);

if ($summary && $summary->nb_carnets > 0) {
    $remaining = (int) $summary->remaining_all;
    $color     = $remaining > 5 ? '#27ae60' : ($remaining > 0 ? '#e67e22' : '#e74c3c');
    print '<div style="background:#f8f9fa;border-left:4px solid '.$color.';padding:15px;margin-bottom:20px;border-radius:4px">';
    print '<strong>Crédit de support :</strong> ';
    print '<span style="font-size:1.6em;font-weight:bold;color:'.$color.'">'.$remaining.'</span>';
    print ' ticket(s) restant(s) sur '.(int)$summary->total_all.' total';
    print ' &mdash; '.$summary->nb_carnets.' carnet(s) actif(s)';
    if ($summary->next_expiry) {
        print ' | Prochain à expirer : <strong>'.dol_print_date(dol_stringtotime($summary->next_expiry), 'day').'</strong>';
    }
    print '</div>';
} else {
    print '<div class="info" style="padding:12px;background:#fff3cd;border-left:4px solid #e67e22;border-radius:4px;margin-bottom:15px">';
    print 'Aucun carnet de support actif pour ce client.';
    print '</div>';
}

// Liste des carnets
$sql = "SELECT c.rowid, c.ref, c.tickets_total, c.tickets_used,
               c.date_start, c.date_end, c.status,
               DATEDIFF(c.date_end, CURDATE()) as days_left
        FROM ".MAIN_DB_PREFIX."supportcredits_carnet c
        WHERE c.fk_soc = ".(int)$socid."
        ORDER BY c.status ASC, c.date_end ASC";
$resql = $db->query($sql);

if ($resql && $db->num_rows($resql) > 0) {
    print '<table class="tagtable nobottomiftotal liste" style="margin-bottom:15px">';
    print '<tr class="liste_titre">';
    print '<th>Référence</th><th>Tickets</th><th>Consommés</th><th>Restants</th>';
    print '<th>Progression</th><th>Expiration</th><th>Statut</th><th></th>';
    print '</tr>';
    while ($obj = $db->fetch_object($resql)) {
        $rem = $obj->tickets_total - $obj->tickets_used;
        $pct = $obj->tickets_total > 0 ? round($obj->tickets_used * 100 / $obj->tickets_total) : 0;
        $col = $pct < 75 ? '#27ae60' : ($pct < 90 ? '#e67e22' : '#e74c3c');
        $c   = new SupportCarnet($db);
        $c->status = $obj->status;

        print '<tr class="oddeven">';
        print '<td><a href="'.dol_buildpath('/supportcredits/card.php', 1).'?id='.$obj->rowid.'">'.$obj->ref.'</a></td>';
        print '<td class="center">'.$obj->tickets_total.'</td>';
        print '<td class="center">'.$obj->tickets_used.'</td>';
        print '<td class="center"><strong>'.max(0, $rem).'</strong></td>';
        print '<td style="min-width:120px">';
        print '<div style="background:#eee;border-radius:4px;height:10px">';
        print '<div style="background:'.$col.';width:'.$pct.'%;height:10px;border-radius:4px"></div></div>';
        print '<small>'.$pct.'% utilisé</small>';
        print '</td>';
        $exp_style = '';
        if ($obj->days_left <= 60 && $obj->days_left > 0) $exp_style = 'color:#e67e22;font-weight:bold';
        if ($obj->days_left <= 0) $exp_style = 'color:#e74c3c;font-weight:bold';
        print '<td style="'.$exp_style.'">'.dol_print_date(dol_stringtotime($obj->date_end), 'day');
        if ($obj->days_left > 0 && $obj->days_left <= 60) print ' <small>('.$obj->days_left.'j)</small>';
        print '</td>';
        print '<td>'.$c->getLibStatut(1).'</td>';
        print '<td><a href="'.dol_buildpath('/supportcredits/card.php', 1).'?id='.$obj->rowid.'"><span class="fa fa-eye"></span></a></td>';
        print '</tr>';
    }
    print '</table>';
}

if ($user->hasRight('supportcredits', 'write')) {
    // Bouton "Créer un ticket" — pré-remplit le client, sera auto-débité du carnet actif
    if ($summary && $summary->nb_carnets > 0 && (int)$summary->remaining_all > 0) {
        $ticket_url = DOL_URL_ROOT.'/ticket/card.php?action=create&socid='.$socid;
        print '<a href="'.dol_escape_htmltag($ticket_url).'" class="butAction"><span class="fas fa-ticket-alt pictofixedwidth"></span> Cr&eacute;er un ticket</a> ';
    }
    print '<a href="'.dol_buildpath('/supportcredits/card.php', 1).'?action=create&socid='.$socid.'" class="butAction">+ Nouveau carnet pour ce client</a>';
}

print '</div>';

llxFooter();
$db->close();
