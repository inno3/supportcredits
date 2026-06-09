<?php
/**
 * SupportCredits — Détail des consommations d'un carnet
 *
 * Affiche l'historique de toutes les consommations d'un carnet : ticket,
 * complexité, coût, agent qualificateur, date, statut validation client.
 * Onglet 'Consommations' sur la fiche carnet (card.php).
 * Permet aussi la correction de qualification (annulation/requalification).
 *
 * @package SupportCredits
 * @author  inno³
 * @version 1.6.2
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

$langs->load('supportcredits@supportcredits');

if (!$user->hasRight('supportcredits', 'read')) accessforbidden();

$id       = GETPOST('id', 'int');
$action   = GETPOST('action', 'alpha');
$con_id   = GETPOST('con_id', 'int');

if (!$id) {
    header('Location: list.php');
    exit;
}

// ── Actions ──────────────────────────────────────────────────────────────────
if ($action === 'cancel_consumption' && $user->hasRight('supportcredits', 'write') && $con_id > 0) {
    $result = SupportCarnet::cancelConsumption($db, $con_id, $user->id);
    if ($result === 1) {
        setEventMessages('Consommation annulée. Le carnet a été recrédité.', null, 'mesgs');
    } elseif ($result === -2) {
        setEventMessages('Consommation introuvable.', null, 'errors');
    } elseif ($result === -3) {
        setEventMessages('Carnet inaccessible (annulé ?). Annulation impossible.', null, 'errors');
    } else {
        setEventMessages('Erreur lors de l\'annulation. Consultez les logs Dolibarr.', null, 'errors');
    }
    header('Location: consumptions.php?id='.$id);
    exit;
}

$carnet = new SupportCarnet($db);
$ret = $carnet->fetch($id);
if ($ret <= 0) {
    setEventMessages('Carnet introuvable', null, 'errors');
    header('Location: list.php');
    exit;
}

$soc = new Societe($db);
$soc->fetch($carnet->fk_soc);

// ── Onglets ───────────────────────────────────────────────────────────────────
$head = array();
$head[0][0] = dol_buildpath('/supportcredits/card.php', 1).'?id='.$id;
$head[0][1] = 'Carnet';
$head[0][2] = 'card';
$head[1][0] = dol_buildpath('/supportcredits/consumptions.php', 1).'?id='.$id;
$head[1][1] = 'Consommation';
$head[1][2] = 'consumptions';
$head[2][0] = dol_buildpath('/supportcredits/link_ticket.php', 1).'?id='.$id;
$head[2][1] = 'Lier un ticket';
$head[2][2] = 'link_ticket';

llxHeader('', 'Consommation - '.$carnet->ref, '', '', 0, 0, array('/supportcredits/js/supportcredits.js'));

print dol_get_fiche_head($head, 'consumptions', 'Carnet de support', -1, 'ticket');

// Résumé compact du carnet
$remaining = $carnet->getTicketsRemaining();
$pct_used  = $carnet->tickets_total > 0 ? round($carnet->tickets_used * 100 / $carnet->tickets_total) : 0;
$bar_color = $pct_used < 75 ? '#27ae60' : ($pct_used < 90 ? '#e67e22' : '#e74c3c');

print '<div style="background:#f8f9fa;padding:12px 15px;border-radius:4px;margin-bottom:15px;display:flex;gap:30px;align-items:center">';
print '<span><strong>'.$carnet->ref.'</strong> — '.dol_escape_htmltag($soc->nom).'</span>';
print '<span>Consommés : <strong>'.$carnet->tickets_used.'</strong> / '.$carnet->tickets_total.'</span>';
print '<span>Restants : <strong style="color:'.($remaining > 5 ? '#27ae60' : '#e74c3c').'">'.$remaining.'</strong></span>';
print '<span style="flex:1"><div style="background:#eee;border-radius:4px;height:10px"><div style="background:'.$bar_color.';width:'.$pct_used.'%;height:10px;border-radius:4px"></div></div><small>'.$pct_used.'% utilisé</small></span>';
print '<span>Expire : <strong>'.dol_print_date(dol_stringtotime($carnet->date_end), 'day').'</strong></span>';
print '</div>';

// ── Liste des consommations ───────────────────────────────────────────────────
$sql = "SELECT
            con.rowid,
            con.tickets_cost,
            con.complexity,
            con.date_qualify,
            con.client_validated,
            con.date_client_valid,
            con.note,
            t.rowid as ticket_id,
            t.track_id,
            t.subject,
            t.fk_statut as ticket_status,
            u.firstname,
            u.lastname
        FROM ".MAIN_DB_PREFIX."supportcredits_consumption con
        JOIN ".MAIN_DB_PREFIX."ticket t ON t.rowid = con.fk_ticket
        LEFT JOIN ".MAIN_DB_PREFIX."user u ON u.rowid = con.fk_user_qualify
        WHERE con.fk_carnet = ".(int)$id."
        ORDER BY con.date_qualify DESC";

$resql = sc_query($db, $sql, 'consumptions/list');
$nb    = $resql ? $db->num_rows($resql) : 0;

print '<div class="div-table-responsive">';
print '<table class="tagtable nobottomiftotal liste">';
print '<tr class="liste_titre">';
print '<th>Ticket</th>';
print '<th>Sujet</th>';
print '<th>Complexité</th>';
print '<th class="center">Tickets consommés</th>';
print '<th>Qualifié par</th>';
print '<th>Date qualification</th>';
print '<th class="center">Validation client</th>';
print '<th></th>';
print '</tr>';

$total_consumed = 0;
if ($resql) {
    while ($obj = $db->fetch_object($resql)) {
        $total_consumed += $obj->tickets_cost;

        // Couleur selon complexité
        $complexity_colors = array(
            'simple'  => '#27ae60',
            'medium'  => '#e67e22',
            'complex' => '#e74c3c',
        );
        $col = isset($complexity_colors[$obj->complexity]) ? $complexity_colors[$obj->complexity] : '#666';

        print '<tr class="oddeven">';

        // Ticket
        print '<td>';
        print '<a href="'.DOL_URL_ROOT.'/ticket/card.php?track_id='.dol_escape_htmltag($obj->track_id).'">';
        print '#'.dol_escape_htmltag($obj->track_id);
        print '</a>';
        print '</td>';

        // Sujet
        print '<td>'.dol_escape_htmltag($obj->subject).'</td>';

        // Complexité avec badge coloré
        print '<td>';
        print '<span style="background:'.$col.';color:white;padding:2px 8px;border-radius:3px;font-size:0.85em">';
        print dol_escape_htmltag(SupportCarnet::getComplexityLabel($obj->complexity));
        print '</span>';
        print '</td>';

        // Coût
        print '<td class="center">';
        print '<strong style="font-size:1.1em">'.(int)$obj->tickets_cost.'</strong>';
        print '</td>';

        // Qui a qualifié
        print '<td>'.dol_escape_htmltag(trim($obj->firstname.' '.$obj->lastname)).'</td>';

        // Date
        print '<td>'.dol_print_date($db->jdate($obj->date_qualify), 'dayhour').'</td>';

        // Validation client
        print '<td class="center">';
        if ($obj->client_validated) {
            print '<span class="badge badge-status4 badge-status" title="'.($obj->date_client_valid ? dol_print_date($db->jdate($obj->date_client_valid), 'dayhour') : '').'"><span class="fas fa-check"></span> Validé</span>';
        } else {
            print '<span class="badge badge-status1 badge-status"><span class="fas fa-hourglass-half" style="color:#e67e22"></span> En attente</span>';
        }
        print '</td>';

        // Action : annuler (droits write uniquement)
        print '<td class="center nowraponall">';
        if ($user->hasRight('supportcredits', 'write')) {
            $cancel_url = 'consumptions.php?id='.$id.'&action=cancel_consumption&con_id='.(int)$obj->rowid.'&token='.newToken();
            print '<a href="'.dol_escape_htmltag($cancel_url).'"'
                . ' class="butActionSmall butActionDelete confirm-action"'
                . ' style="font-size:0.8em;padding:2px 8px"'
                . ' data-confirm="'.dol_escape_htmltag('Annuler cette consommation et recréditer '.(int)$obj->tickets_cost.' ticket(s) au carnet ?').'"'
                . ' title="Annuler cette consommation et recréditer le carnet">'
                . 'Annuler'
                . '</a>';
        }
        print '</td>';

        print '</tr>';
    }
}

// Ligne de total
if ($nb > 0) {
    print '<tr class="liste_total">';
    print '<td colspan="4"><strong>Total ('.$nb.' ticket'.($nb > 1 ? 's' : '').')</strong></td>';
    print '<td class="center"><strong>'.$total_consumed.'</strong></td>';
    print '<td colspan="3"></td>';
    print '</tr>';
}

if ($nb == 0) {
    print '<tr><td colspan="7" class="opacitymedium center" style="padding:20px">';
    print 'Aucune consommation enregistrée sur ce carnet.';
    print '</td></tr>';
}

print '</table>';
print '</div>';

print dol_get_fiche_end();

// Lien retour
print '<div class="tabsAction">';
print '<a href="card.php?id='.$id.'" class="butAction">← Retour à la fiche</a>';
print '</div>';

llxFooter();
$db->close();
