<?php
/**
 * Onglet "Lier un ticket" sur la fiche carnet
 *
 * Liste tous les tickets du client liés au carnet + les tickets non encore
 * rattachés à un carnet, avec possibilité de les lier directement.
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
require_once DOL_DOCUMENT_ROOT.'/ticket/class/ticket.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

$langs->load('supportcredits@supportcredits');

if (!$user->hasRight('supportcredits', 'read')) accessforbidden();

$id     = GETPOST('id', 'int');
$action = GETPOST('action', 'alpha');

$carnet = new SupportCarnet($db);
$ret    = $carnet->fetch($id);
if ($ret <= 0) {
    setEventMessages('Carnet introuvable', null, 'errors');
    header('Location: list.php'); exit;
}

$backurl = dol_buildpath('/supportcredits/link_ticket.php', 1).'?id='.$id;

// ════════════════════════════════════════════════════════════════════════════
// ACTIONS
// ════════════════════════════════════════════════════════════════════════════

// ── Lier un ticket à ce carnet ───────────────────────────────────────────────
if ($action == 'link_ticket' && $user->hasRight('supportcredits', 'write') && GETPOST('token', 'alpha') == currentToken()) {
    $fk_ticket  = GETPOST('fk_ticket', 'int');
    $complexity = GETPOST('complexity', 'alpha');
    $no_debit   = GETPOST('no_debit', 'int');
    $cost       = SupportCarnet::$COMPLEXITY_COST[$complexity] ?? 1;

    // Vérifier que le ticket appartient bien au client du carnet
    $t = new Ticket($db);
    $t->fetch($fk_ticket);
    if (!$t->id || $t->fk_soc != $carnet->fk_soc) {
        setEventMessages("Ce ticket n'appartient pas au client de ce carnet.", null, 'errors');
        header('Location: '.$backurl); exit;
    }

    // Vérifier que ce ticket n'est pas déjà lié à ce carnet
    $sql_check = "SELECT rowid FROM ".MAIN_DB_PREFIX."supportcredits_consumption
                  WHERE fk_ticket = ".(int)$fk_ticket." AND fk_carnet = ".(int)$carnet->id;
    $r_check = $db->query($sql_check);
    if ($db->num_rows($r_check) > 0) {
        setEventMessages("Ce ticket est déjà rattaché à ce carnet.", null, 'warnings');
        header('Location: '.$backurl); exit;
    }

    $db->begin();
    $now  = dol_now();
    $note = $no_debit ? 'Rattachement manuel sans débit' : 'Rattachement manuel';
    $sql  = "INSERT INTO ".MAIN_DB_PREFIX."supportcredits_consumption
             (fk_carnet, fk_ticket, tickets_cost, complexity,
              fk_user_qualify, date_qualify, client_validated,
              fk_user_creat, date_creation, note)
             VALUES (".(int)$carnet->id.", ".(int)$fk_ticket.", ".(int)$cost.",
             '".$db->escape($complexity)."', ".(int)$user->id.", '".$db->idate($now)."',
             1, ".(int)$user->id.", '".$db->idate($now)."', '".$db->escape($note)."')";

    if ($db->query($sql)) {
        if (!$no_debit) {
            $db->query("UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                        SET tickets_used = tickets_used + ".(int)$cost."
                        WHERE rowid = ".(int)$carnet->id);
            // Recharger le carnet pour avoir les compteurs à jour
            $carnet->fetch($carnet->id);
            if ($carnet->getTicketsRemaining() <= 0) {
                $db->query("UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                            SET status = ".SupportCarnet::STATUS_EXHAUSTED."
                            WHERE rowid = ".(int)$carnet->id);
            }
        }
        $db->commit();
        setEventMessages(
            "Ticket #".dol_escape_htmltag($t->track_id)." rattaché au carnet ".$carnet->ref
            .($no_debit ? " (traçabilité, sans débit)" : " — ".$cost." ticket(s) débité(s)"),
            null, 'mesgs'
        );
    } else {
        $db->rollback();
        setEventMessages("Erreur : ".$db->lasterror(), null, 'errors');
    }
    header('Location: '.$backurl); exit;
}

// ── Délier un ticket de ce carnet ────────────────────────────────────────────
if ($action == 'unlink_ticket' && $user->hasRight('supportcredits', 'write') && GETPOST('token', 'alpha') == currentToken()) {
    $cons_id = GETPOST('cons_id', 'int');
    $sql = "SELECT fk_ticket, tickets_cost, client_validated, note
            FROM ".MAIN_DB_PREFIX."supportcredits_consumption
            WHERE rowid = ".(int)$cons_id." AND fk_carnet = ".(int)$carnet->id;
    $r = $db->query($sql);
    if ($r && $obj = $db->fetch_object($r)) {
        $db->begin();
        $no_debit_note = (strpos($obj->note ?? '', 'sans débit') !== false);
        if ($obj->client_validated && !$no_debit_note) {
            $db->query("UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                        SET tickets_used = GREATEST(0, tickets_used - ".(int)$obj->tickets_cost."),
                            status = CASE WHEN status = ".SupportCarnet::STATUS_EXHAUSTED."
                                         THEN ".SupportCarnet::STATUS_ACTIVE." ELSE status END
                        WHERE rowid = ".(int)$carnet->id);
        }
        $db->query("DELETE FROM ".MAIN_DB_PREFIX."supportcredits_consumption WHERE rowid = ".(int)$cons_id);
        $db->commit();
        setEventMessages("Ticket délié du carnet".(!$no_debit_note ? " — crédits remis" : "").".", null, 'mesgs');
    }
    header('Location: '.$backurl); exit;
}

// ════════════════════════════════════════════════════════════════════════════
// AFFICHAGE
// ════════════════════════════════════════════════════════════════════════════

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

$soc = new Societe($db);
$soc->fetch($carnet->fk_soc);

llxHeader('', 'Lier un ticket - '.$carnet->ref, '', '', 0, 0, array('/supportcredits/js/supportcredits.js'));

print dol_get_fiche_head($head, 'link_ticket', 'Carnet de support', -1, 'ticket');

// Résumé compact du carnet
$carnet->fetch($carnet->id); // recharger compteurs
$remaining = $carnet->getTicketsRemaining();
$pct_used  = $carnet->tickets_total > 0 ? round($carnet->tickets_used * 100 / $carnet->tickets_total) : 0;
$bar_color = $pct_used < 75 ? '#27ae60' : ($pct_used < 90 ? '#e67e22' : '#e74c3c');

print '<div style="display:flex;gap:25px;align-items:center;background:#f8f9fa;padding:12px 15px;border-radius:4px;margin-bottom:5px">';
print '<span><strong>'.$carnet->ref.'</strong></span>';
print '<span>Client : <strong>'.dol_escape_htmltag($soc->nom).'</strong></span>';
print '<span>Expire : <strong>'.dol_print_date(dol_stringtotime($carnet->date_end), 'day').'</strong></span>';
print '<span>Restants : <strong style="color:'.($remaining > 5 ? '#27ae60' : '#e74c3c').'">'.$remaining.'</strong> / '.$carnet->tickets_total.'</span>';
print '<span style="flex:1"><div style="background:#eee;border-radius:4px;height:8px">';
print '<div style="background:'.$bar_color.';width:'.$pct_used.'%;height:8px;border-radius:4px"></div></div></span>';
print '<span>'.$carnet->getLibStatut(1).'</span>';
print '</div>';

print dol_get_fiche_end();

$complexity_colors = array('simple' => '#27ae60', 'medium' => '#e67e22', 'complex' => '#e74c3c');

// ════════════════════════════════════════════════════════════════════════════
// SECTION 1 : Tickets déjà liés à CE carnet
// ════════════════════════════════════════════════════════════════════════════

print '<h3 style="margin-top:20px">Tickets déjà liés à ce carnet</h3>';

$sql_linked = "SELECT con.rowid as cons_id, con.tickets_cost, con.complexity,
                      con.date_qualify, con.client_validated, con.note,
                      t.rowid as ticket_id, t.track_id, t.subject, t.fk_statut,
                      u.firstname, u.lastname
               FROM ".MAIN_DB_PREFIX."supportcredits_consumption con
               JOIN ".MAIN_DB_PREFIX."ticket t ON t.rowid = con.fk_ticket
               LEFT JOIN ".MAIN_DB_PREFIX."user u ON u.rowid = con.fk_user_qualify
               WHERE con.fk_carnet = ".(int)$carnet->id."
               ORDER BY con.date_qualify DESC";
$r_linked = $db->query($sql_linked);
$nb_linked = $r_linked ? $db->num_rows($r_linked) : 0;

if ($nb_linked == 0) {
    print '<p class="opacitymedium">Aucun ticket lié à ce carnet pour l\'instant.</p>';
} else {
    print '<div class="div-table-responsive">';
    print '<table class="tagtable nobottomiftotal liste">';
    print '<tr class="liste_titre">';
    print '<th>Ticket</th><th>Sujet</th><th>Complexité</th>';
    print '<th class="center">Débités</th><th>Qualifié par</th><th>Date</th>';
    print '<th class="center">Validé</th><th>Note</th><th class="center">Action</th>';
    print '</tr>';
    $total = 0;
    while ($obj = $db->fetch_object($r_linked)) {
        $total += $obj->tickets_cost;
        $col = $complexity_colors[$obj->complexity] ?? '#666';
        print '<tr class="oddeven">';
        print '<td><a href="'.DOL_URL_ROOT.'/ticket/card.php?track_id='.dol_escape_htmltag($obj->track_id).'">#'.dol_escape_htmltag($obj->track_id).'</a></td>';
        print '<td>'.dol_escape_htmltag($obj->subject).'</td>';
        print '<td><span style="background:'.$col.';color:white;padding:2px 7px;border-radius:3px;font-size:0.82em">'.SupportCarnet::getComplexityLabel($obj->complexity).'</span></td>';
        print '<td class="center"><strong>'.$obj->tickets_cost.'</strong></td>';
        print '<td>'.dol_escape_htmltag(trim($obj->firstname.' '.$obj->lastname)).'</td>';
        print '<td>'.dol_print_date($db->jdate($obj->date_qualify), 'dayhour').'</td>';
        print '<td class="center">'.($obj->client_validated ? '<span style="color:#27ae60"><span class="fas fa-check"></span></span>' : '<span style="color:#e67e22" title="En attente de validation client"><span class="fas fa-hourglass-half" style="color:#e67e22"></span></span>').'</td>';
        print '<td><em style="font-size:0.82em;color:#999">'.dol_escape_htmltag($obj->note ?? '').'</em></td>';
        print '<td class="center">';
        if ($user->hasRight('supportcredits', 'write')) {
            $del_url = $backurl.'&action=unlink_ticket&cons_id='.$obj->cons_id.'&token='.newToken();
            print '<a href="'.dol_escape_htmltag($del_url).'" class="confirm-action" data-confirm="'.dol_escape_htmltag('Délier ce ticket du carnet ?').'" title="Délier">';
            print '<span class="fa fa-unlink" style="color:#e74c3c"></span></a>';
        }
        print '</td>';
        print '</tr>';
    }
    print '<tr class="liste_total"><td colspan="3"><strong>Total</strong></td>';
    print '<td class="center"><strong>'.$total.'</strong></td><td colspan="5"></td></tr>';
    print '</table></div>';
}

// ════════════════════════════════════════════════════════════════════════════
// SECTION 2 : Tickets du client non encore rattachés à un carnet
// ════════════════════════════════════════════════════════════════════════════

print '<h3 style="margin-top:30px">Tickets de ce client non rattachés à un carnet</h3>';

// Tous les tickets du client qui n'ont AUCUNE consommation enregistrée
$sql_unlinked = "SELECT t.rowid, t.track_id, t.subject, t.fk_statut,
                        t.datec, t.date_close,
                        cat.label as type_label
                 FROM ".MAIN_DB_PREFIX."ticket t
                 LEFT JOIN ".MAIN_DB_PREFIX."c_ticket_type cat ON cat.code = t.type_code
                 WHERE t.fk_soc = ".(int)$carnet->fk_soc."
                 AND t.rowid NOT IN (
                     SELECT DISTINCT fk_ticket FROM ".MAIN_DB_PREFIX."supportcredits_consumption
                 )
                 ORDER BY t.datec DESC";
$r_unlinked = $db->query($sql_unlinked);
$nb_unlinked = $r_unlinked ? $db->num_rows($r_unlinked) : 0;

// Statuts ticket Dolibarr
$ticket_statuts = array(0 => 'Nouveau', 1 => 'En cours', 3 => 'Suspendu', 5 => 'Résolu', 6 => 'Clos');
$statut_colors  = array(0 => '#3498db', 1 => '#e67e22', 3 => '#95a5a6', 5 => '#27ae60', 6 => '#7f8c8d');

if ($nb_unlinked == 0) {
    print '<p class="opacitymedium" style="padding:10px;background:#e8f5e9;border-radius:4px"><span class="fas fa-check"></span> Tous les tickets de ce client sont rattachés à un carnet.</p>';
} else {
    print '<p style="color:#e67e22">'.$nb_unlinked.' ticket(s) non rattaché(s) — sélectionnez ceux à lier à ce carnet :</p>';

    print '<div class="div-table-responsive">';
    print '<table class="tagtable nobottomiftotal liste">';
    print '<tr class="liste_titre">';
    print '<th>Ticket</th><th>Sujet</th><th>Type</th><th>Statut</th>';
    print '<th>Date création</th>';
    if ($user->hasRight('supportcredits', 'write')) {
        print '<th>Complexité</th><th>Option</th><th class="center">Action</th>';
    }
    print '</tr>';

    while ($obj = $db->fetch_object($r_unlinked)) {
        $statut_label = $ticket_statuts[$obj->fk_statut] ?? '?';
        $statut_color = $statut_colors[$obj->fk_statut]  ?? '#999';
        print '<tr class="oddeven">';
        print '<td><a href="'.DOL_URL_ROOT.'/ticket/card.php?track_id='.dol_escape_htmltag($obj->track_id).'" target="_blank">#'.dol_escape_htmltag($obj->track_id).'</a></td>';
        print '<td>'.dol_escape_htmltag($obj->subject).'</td>';
        print '<td><small>'.dol_escape_htmltag($obj->type_label ?? '—').'</small></td>';
        print '<td><span style="background:'.$statut_color.';color:white;padding:2px 7px;border-radius:3px;font-size:0.82em">'.$statut_label.'</span></td>';
        print '<td>'.dol_print_date($db->jdate($obj->datec), 'day').'</td>';

        if ($user->hasRight('supportcredits', 'write')) {
            // Chaque ligne a son propre mini-formulaire
            print '<td>';
            print '<form method="POST" action="'.dol_escape_htmltag($backurl).'" style="margin:0">';
            print '<input type="hidden" name="token" value="'.newToken().'">';
            print '<input type="hidden" name="action" value="link_ticket">';
            print '<input type="hidden" name="fk_ticket" value="'.$obj->rowid.'">';
            print '<select name="complexity" class="flat" style="font-size:0.85em">';
            foreach (SupportCarnet::$COMPLEXITY_COST as $key => $cost) {
                $col = $complexity_colors[$key] ?? '#666';
                print '<option value="'.$key.'" style="color:'.$col.'">'.SupportCarnet::getComplexityLabel($key).'</option>';
            }
            print '</select>';
            print '</td>';

            print '<td>';
            print '<label style="font-size:0.85em;white-space:nowrap">';
            print '<input type="checkbox" name="no_debit" value="1"> Sans débit</label>';
            print '</td>';

            print '<td class="center">';
            print '<button type="submit" class="butAction" style="padding:3px 10px;font-size:0.85em" title="Lier ce ticket au carnet '.$carnet->ref.'"><span class="fas fa-link"></span> Lier</button>';
            print '</form>';
            print '</td>';
        }
        print '</tr>';
    }
    print '</table></div>';

    // Info sur les crédits disponibles
    if ($carnet->isUsable()) {
        print '<p style="margin-top:10px;font-size:0.9em;color:#666">';
        print '<span class="fas fa-info-circle" style="color:#888"></span> Ce carnet dispose de <strong>'.$remaining.'</strong> ticket(s) disponibles. ';
        print 'Vérifiez la case "Sans débit" si le ticket a déjà été traité et comptabilisé par ailleurs.';
        print '</p>';
    } else {
        print '<div style="padding:10px;background:#fff3cd;border-left:3px solid #e67e22;border-radius:4px;margin-top:10px;font-size:0.9em">';
        print '<span class="fas fa-exclamation-triangle" style="color:#e67e22"></span> Ce carnet n\'est plus utilisable ('.($carnet->status == SupportCarnet::STATUS_EXHAUSTED ? 'épuisé' : ($carnet->status == SupportCarnet::STATUS_EXPIRED ? 'périmé' : 'inactif')).').';
        print ' Vous pouvez uniquement rattacher sans débit pour la traçabilité.';
        print '</div>';
    }
}

// ── Lien vers la page globale ─────────────────────────────────────────────────
print '<p style="margin-top:20px">';
print '<a href="'.dol_buildpath('/supportcredits/unlinked_tickets.php', 1).'" class="butAction" style="background:#7f8c8d">→ Voir tous les tickets non rattachés (tous clients)</a>';
print '</p>';

llxFooter();
$db->close();
