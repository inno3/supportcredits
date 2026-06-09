<?php
/**
 * SupportCredits — Gestion des liaisons tickets ↔ carnets
 *
 * Deux modes via le paramètre GET 'mode' :
 *  - unlinked : tickets sans carnet rattaché, sélection + affectation en lot
 *  - linked   : tickets rattachés, consultation + détachement en lot
 *
 * Accessible via Tickets → Carnets support → Tickets non rattachés.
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

// ── Paramètres ────────────────────────────────────────────────────────────────
$mode         = GETPOST('mode', 'alpha');
$mode         = in_array($mode, array('unlinked', 'linked')) ? $mode : 'unlinked'; // whitelist
$search_soc   = GETPOST('search_soc', 'alphanohtml');
$search_fk_soc = GETPOST('search_fk_soc', 'int'); // ID tiers (depuis autocomplete)
// Statut : utiliser une string vide comme sentinelle "pas de filtre"
$search_status_raw = GETPOST('search_status', 'alpha'); // intentionnellement 'alpha' pour détecter ''
$search_status = ($search_status_raw !== '' && $search_status_raw !== null) ? (int)$search_status_raw : -1;
$action       = GETPOST('action', 'alpha');

$backurl = dol_buildpath('/supportcredits/unlinked_tickets.php', 1).'?mode='.$mode
    .($search_fk_soc ? '&search_fk_soc='.$search_fk_soc.'&search_soc='.urlencode($search_soc) : '')
    .($search_status >= 0 ? '&search_status='.$search_status : '');

// ════════════════════════════════════════════════════════════════════════════
// ACTIONS
// ════════════════════════════════════════════════════════════════════════════

if ($action == 'link_batch' && $user->hasRight('supportcredits', 'write') && GETPOST('token', 'alpha') == currentToken()) {
    $ticket_ids = GETPOST('ticket_ids', 'array');
    $fk_carnet  = GETPOST('fk_carnet', 'int');
    $complexity = GETPOST('complexity', 'alpha');
    $no_debit   = GETPOST('no_debit', 'int');
    $cost       = SupportCarnet::$COMPLEXITY_COST[$complexity] ?? 1;

    if (empty($ticket_ids) || !$fk_carnet) {
        setEventMessages("Sélectionnez au moins un ticket et un carnet.", null, 'warnings');
        header('Location: '.$backurl); exit;
    }

    $carnet = new SupportCarnet($db);
    $carnet->fetch($fk_carnet);
    if (!$carnet->id) {
        setEventMessages("Carnet introuvable.", null, 'errors');
        header('Location: '.$backurl); exit;
    }

    $nb_tickets = count($ticket_ids);
    $total_cost = $nb_tickets * $cost;
    $remaining  = $carnet->getTicketsRemaining();

    if (!$no_debit && $total_cost > $remaining) {
        setEventMessages(
            $nb_tickets." ticket(s) × ".$cost." = <strong>".$total_cost."</strong> crédits nécessaires, "
            ."mais seulement <strong>".$remaining."</strong> disponibles dans ".$carnet->ref.".<br>"
            ."Réduisez la sélection, choisissez une complexité inférieure, ou cochez 'Sans débit'.",
            null, 'errors'
        );
        header('Location: '.$backurl); exit;
    }

    $db->begin();
    $now = dol_now();
    $note = $no_debit ? 'Rattachement manuel sans débit' : 'Rattachement manuel';
    $linked = 0; $skipped = 0;

    foreach ($ticket_ids as $tid) {
        $tid = (int)$tid;
        $r_chk = sc_query_soft($db, "SELECT fk_soc FROM ".MAIN_DB_PREFIX."ticket WHERE rowid = ".(int)$tid, 'unlinked/chk_soc');
        $t_obj = $r_chk ? $db->fetch_object($r_chk) : null;
        if (!$t_obj || $t_obj->fk_soc != $carnet->fk_soc) { $skipped++; continue; }

        $r_dup = sc_query_soft($db, "SELECT rowid FROM ".MAIN_DB_PREFIX."supportcredits_consumption
                              WHERE fk_ticket = ".$tid." AND fk_carnet = ".(int)$carnet->id);
        if ($db->num_rows($r_dup) > 0) { $skipped++; continue; }

        $sql_ins = "INSERT INTO ".MAIN_DB_PREFIX."supportcredits_consumption
                    (fk_carnet, fk_ticket, tickets_cost, complexity,
                     fk_user_qualify, date_qualify, client_validated,
                     fk_user_creat, date_creation, note)
                    VALUES (".(int)$carnet->id.", ".$tid.", ".(int)$cost.",
                    '".$db->escape($complexity)."', ".(int)$user->id.", '".$db->idate($now)."',
                    1, ".(int)$user->id.", '".$db->idate($now)."', '".$db->escape($note)."')";
        if ($db->query($sql_ins)) $linked++; else $skipped++;
    }

    if (!$no_debit && $linked > 0) {
        $db->query("UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                    SET tickets_used = tickets_used + ".($linked * $cost)."
                    WHERE rowid = ".(int)$carnet->id);
        $carnet->fetch($carnet->id);
        if ($carnet->getTicketsRemaining() <= 0) {
            $db->query("UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                        SET status = ".SupportCarnet::STATUS_EXHAUSTED."
                        WHERE rowid = ".(int)$carnet->id);
        }
    }
    $db->commit();

    $msg = $linked." ticket(s) rattaché(s) au carnet ".$carnet->ref;
    if (!$no_debit && $linked > 0) $msg .= " — ".($linked * $cost)." crédit(s) débité(s). Restant : ".$carnet->getTicketsRemaining();
    if ($skipped) $msg .= " (".$skipped." ignoré(s) : déjà liés ou client différent)";
    setEventMessages($msg, null, 'mesgs');
    header('Location: '.$backurl); exit;
}

if ($action == 'unlink_batch' && $user->hasRight('supportcredits', 'write') && GETPOST('token', 'alpha') == currentToken()) {
    $cons_ids = GETPOST('cons_ids', 'array');
    if (empty($cons_ids)) {
        setEventMessages("Sélectionnez au moins une liaison.", null, 'warnings');
        header('Location: '.$backurl); exit;
    }
    $db->begin();
    $done = 0;
    foreach ($cons_ids as $cid) {
        $cid = (int)$cid;
        $r = sc_query_soft($db, "SELECT fk_carnet, tickets_cost, client_validated, note
                          FROM ".MAIN_DB_PREFIX."supportcredits_consumption WHERE rowid = ".$cid);
        if (!$r || !($obj = $db->fetch_object($r))) continue;
        $no_debit_note = strpos($obj->note ?? '', 'sans débit') !== false;
        if ($obj->client_validated && !$no_debit_note) {
            $db->query("UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                        SET tickets_used = GREATEST(0, tickets_used - ".(int)$obj->tickets_cost."),
                            status = CASE WHEN status = ".SupportCarnet::STATUS_EXHAUSTED."
                                         THEN ".SupportCarnet::STATUS_ACTIVE." ELSE status END
                        WHERE rowid = ".(int)$obj->fk_carnet);
        }
        if ($db->query("DELETE FROM ".MAIN_DB_PREFIX."supportcredits_consumption WHERE rowid = ".$cid)) $done++;
    }
    $db->commit();
    setEventMessages($done." liaison(s) supprimée(s).", null, 'mesgs');
    header('Location: '.$backurl); exit;
}

// ════════════════════════════════════════════════════════════════════════════
// DONNÉES POUR L'AFFICHAGE
// ════════════════════════════════════════════════════════════════════════════

// Clients ayant au moins un carnet actif (pour l'autocomplete)
$sql_socs = "SELECT DISTINCT s.rowid, s.nom
             FROM ".MAIN_DB_PREFIX."societe s
             JOIN ".MAIN_DB_PREFIX."supportcredits_carnet c ON c.fk_soc = s.rowid
             WHERE c.status = ".SupportCarnet::STATUS_ACTIVE."
             AND c.date_end >= '".date('Y-m-d')."'
             ORDER BY s.nom ASC";
$r_socs = sc_query($db, $sql_socs, 'unlinked/socs');
$socs_with_carnet = array();
while ($r_socs && $obj = $db->fetch_object($r_socs)) {
    $socs_with_carnet[] = $obj;
}

// Carnets actifs pour le panneau d'affectation
$sql_carnets = "SELECT c.rowid, c.ref, c.fk_soc, c.tickets_total, c.tickets_used,
                       c.date_end, s.nom as soc_name,
                       (c.tickets_total - c.tickets_used) as remaining
                FROM ".MAIN_DB_PREFIX."supportcredits_carnet c
                LEFT JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c.fk_soc
                WHERE c.status = ".SupportCarnet::STATUS_ACTIVE."
                AND c.date_end >= '".date('Y-m-d')."'
                AND (c.tickets_total - c.tickets_used) > 0
                ORDER BY s.nom ASC, c.date_end ASC";
$r_carnets = sc_query($db, $sql_carnets, 'unlinked/carnets');
$carnets   = array();
while ($r_carnets && $obj = $db->fetch_object($r_carnets)) $carnets[] = $obj;

// Constantes d'affichage
$ticket_statuts   = array(0 => 'Nouveau', 1 => 'En cours', 3 => 'Suspendu', 5 => 'Résolu', 6 => 'Clos');
$statut_colors    = array(0 => '#3498db', 1 => '#e67e22', 3 => '#95a5a6', 5 => '#27ae60', 6 => '#7f8c8d');
$complexity_colors = array('simple' => '#27ae60', 'medium' => '#e67e22', 'complex' => '#e74c3c');

// ════════════════════════════════════════════════════════════════════════════
// AFFICHAGE
// ════════════════════════════════════════════════════════════════════════════

llxHeader('', 'Gestion des liaisons tickets - carnets', '', '', 0, 0, array('/supportcredits/js/supportcredits.js', '/supportcredits/js/unlinked_tickets.js'));
print load_fiche_titre('Gestion des liaisons tickets ↔ carnets', '', 'ticket');

// Onglets mode
$head_mode = array();
$head_mode[0][0] = dol_buildpath('/supportcredits/unlinked_tickets.php', 1).'?mode=unlinked';
$head_mode[0][1] = 'Tickets non rattachés';
$head_mode[0][2] = 'unlinked';
$head_mode[1][0] = dol_buildpath('/supportcredits/unlinked_tickets.php', 1).'?mode=linked';
$head_mode[1][1] = 'Tickets rattachés';
$head_mode[1][2] = 'linked';
print dol_get_fiche_head($head_mode, $mode, '', 0, '');

// ── Filtres avec autocomplete ─────────────────────────────────────────────────
print '<form method="GET" action="'.dol_buildpath('/supportcredits/unlinked_tickets.php', 1).'" id="filter_form">';
print '<input type="hidden" name="mode" value="'.$mode.'">';
print '<div style="display:flex;gap:15px;align-items:flex-end;flex-wrap:wrap;margin-bottom:15px">';

// Autocomplete client (uniquement ceux avec carnets actifs)
print '<div>';
print '<label style="display:block;font-size:0.9em;margin-bottom:3px">Client</label>';
print '<input type="hidden" name="search_fk_soc" id="search_fk_soc" value="'.((int)$search_fk_soc).'">';
print '<input type="text" id="search_soc_input" name="search_soc" value="'.dol_escape_htmltag($search_soc).'" ';
print ' class="minwidth250" placeholder="Tous les clients..." autocomplete="off">';
print '<div id="soc_suggestions" style="position:absolute;background:white;border:1px solid #ddd;border-radius:4px;max-height:200px;overflow-y:auto;z-index:1000;display:none;min-width:300px;box-shadow:0 4px 8px rgba(0,0,0,0.1)"></div>';
print '</div>';

// Filtre statut
print '<div>';
print '<label style="display:block;font-size:0.9em;margin-bottom:3px">Statut ticket</label>';
print '<select name="search_status" class="flat">';
print '<option value=""'.($search_status < 0 ? ' selected' : '').'>Tous les statuts</option>';
foreach ($ticket_statuts as $k => $v) {
    $sel = ($search_status === $k) ? ' selected' : '';
    print '<option value="'.$k.'"'.$sel.'>'.$v.'</option>';
}
print '</select>';
print '</div>';

print '<div style="display:flex;gap:8px;align-items:flex-end">';
print '<button type="submit" class="button">Filtrer</button>';
print '<a href="'.dol_buildpath('/supportcredits/unlinked_tickets.php', 1).'?mode='.$mode.'" class="button buttonDelete">Réinit.</a>';
print '</div>';
print '</div>';
print '</form>';

// ════════════════════════════════════════════════════════════════════════════
if ($mode == 'unlinked') {
// ════════════════════════════════════════════════════════════════════════════

    // Construire la requête tickets non rattachés
    $sql = "SELECT t.rowid, t.track_id, t.subject, t.fk_statut, t.datec, t.fk_soc,
                   t.severity_code,
                   s.nom as soc_name,
                   (SELECT COUNT(*) FROM ".MAIN_DB_PREFIX."supportcredits_carnet c2
                    WHERE c2.fk_soc = t.fk_soc AND c2.status = ".SupportCarnet::STATUS_ACTIVE."
                    AND c2.date_end >= '".date('Y-m-d')."') as nb_carnets_actifs
            FROM ".MAIN_DB_PREFIX."ticket t
            LEFT JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = t.fk_soc
            WHERE t.rowid NOT IN (
                SELECT DISTINCT fk_ticket FROM ".MAIN_DB_PREFIX."supportcredits_consumption
            )";

    // Filtres — noter : pas de filtre fk_soc obligatoire, on affiche tous les tickets
    if ($search_fk_soc > 0) {
        $sql .= " AND t.fk_soc = ".(int)$search_fk_soc;
    } elseif ($search_soc != '') {
        $sql .= " AND s.nom LIKE '%".$db->escape($search_soc)."%'";
    }
    if ($search_status >= 0) {
        $sql .= " AND t.fk_statut = ".(int)$search_status;
    }
    $sql .= " ORDER BY nb_carnets_actifs DESC, t.fk_soc ASC, t.datec DESC";

    $resql = sc_query($db, $sql, 'unlinked/tickets');
    $nb    = $resql ? $db->num_rows($resql) : 0;

    // ── Debug optionnel (activable via Configuration > SUPPORTCREDITS_DEBUG) ─
    if ($user->admin && getDolGlobalString('SUPPORTCREDITS_DEBUG')) {
        $r_t = $db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."ticket");
        $o_t = $db->fetch_object($r_t);
        $r_c = $db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."supportcredits_consumption");
        $o_c = $db->fetch_object($r_c);
        $r_s = $db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."ticket WHERE fk_soc IS NOT NULL AND fk_soc > 0");
        $o_s = $db->fetch_object($r_s);
        print '<div style="background:#fffff0;border:1px solid #cc9;padding:8px 12px;margin:8px 0;font-family:monospace;font-size:0.82em">';
        print '<span class="fas fa-wrench"></span> <strong>Debug SupportCredits :</strong> ';
        print 'Tickets en base : <strong>'.$o_t->nb.'</strong> | ';
        print 'Avec fk_soc : <strong>'.$o_s->nb.'</strong> | ';
        print 'Consommations : <strong>'.$o_c->nb.'</strong> | ';
        print 'Retournés par requête : <strong>'.$nb.'</strong>';
        if (!$resql) print ' | <span style="color:red">ERREUR SQL : '.$db->lasterror().'</span>';
        print ' — <a href="'.dol_buildpath('/supportcredits/setup.php', 1).'">Désactiver</a>';
        print '</div>';
    }

    if ($nb == 0) {
        print '<div style="padding:20px;background:#e8f5e9;border-radius:6px;text-align:center;margin:20px 0">';
        print '<span class="fas fa-check-circle" style="color:#27ae60"></span> Aucun ticket non rattaché';
        if ($search_soc || $search_status >= 0) print ' pour les filtres sélectionnés';
        print '.';
        print '</div>';
    } else {
        // Panneau d'affectation
        print '<div style="background:#f0f4ff;border:1px solid #c5d5ff;border-radius:8px;padding:15px;margin-bottom:20px">';
        print '<strong style="font-size:1.05em"><span class="fas fa-thumbtack"></span> Affecter les tickets cochés à un carnet</strong>';
        print '<form method="POST" action="'.dol_buildpath('/supportcredits/unlinked_tickets.php', 1).'" id="batch_form">';
        print '<input type="hidden" name="token" value="'.newToken().'">';
        print '<input type="hidden" name="action" value="link_batch">';
        print '<input type="hidden" name="mode" value="unlinked">';

        print '<div style="display:flex;gap:15px;align-items:flex-end;flex-wrap:wrap;margin-top:12px">';

        // Sélecteur carnet
        print '<div>';
        print '<label style="display:block;font-size:0.9em;margin-bottom:3px">Carnet *</label>';
        if (empty($carnets)) {
            print '<span style="color:#e74c3c;font-size:0.9em">Aucun carnet actif disponible</span>';
        } else {
            print '<select name="fk_carnet" id="fk_carnet" class="flat minwidth300" required>';
            print '<option value="">— Choisir un carnet —</option>';
            $prev_soc_name = null;
            foreach ($carnets as $c) {
                if ($c->soc_name !== $prev_soc_name) {
                    if ($prev_soc_name !== null) print '</optgroup>';
                    print '<optgroup label="'.dol_escape_htmltag($c->soc_name).'">';
                    $prev_soc_name = $c->soc_name;
                }
                $exp = dol_print_date(dol_stringtotime($c->date_end), 'day');
                print '<option value="'.$c->rowid.'" data-remaining="'.$c->remaining.'" data-soc="'.$c->fk_soc.'">';
                print $c->ref.' — '.$c->remaining.' tickets (expire '.$exp.')';
                print '</option>';
            }
            if ($prev_soc_name !== null) print '</optgroup>';
            print '</select>';
        }
        print '</div>';

        // Complexité
        print '<div>';
        print '<label style="display:block;font-size:0.9em;margin-bottom:3px">Complexité *</label>';
        print '<select name="complexity" id="complexity" class="flat">';
        foreach (SupportCarnet::$COMPLEXITY_COST as $key => $cost) {
            print '<option value="'.$key.'" data-cost="'.$cost.'">'.SupportCarnet::getComplexityLabel($key).'</option>';
        }
        print '</select>';
        print '</div>';

        // Indicateur capacité
        print '<div id="capacity_info" style="padding:8px 12px;background:#fff;border-radius:4px;border:1px solid #ddd;font-size:0.9em;min-width:220px">';
        print '<em style="color:#999">Cochez des tickets et choisissez un carnet</em>';
        print '</div>';

        // Sans débit
        print '<div><label style="font-size:0.9em"><input type="checkbox" name="no_debit" value="1" id="no_debit"> Sans débit</label></div>';

        print '<div><button type="submit" class="butAction" id="btn-affecter"><span class="fas fa-link"></span> Affecter</button></div>';
        print '</div>'; // flex
        print '</form>';
        print '</div>'; // panneau

        // Tableau
        print '<p style="color:#888;font-size:0.9em">'.$nb.' ticket(s). ';
        print '<a href="#" id="lnk-toggle-all">Tout cocher</a> | ';
        print '<a href="#" id="lnk-toggle-none">Tout décocher</a></p>';

        print '<div class="div-table-responsive">';
        print '<table class="tagtable nobottomiftotal liste" id="tickets_table">';
        print '<tr class="liste_titre">';
        print '<th style="width:30px"><input type="checkbox" id="check_all"></th>';
        print '<th>Ticket</th><th>Sujet</th><th>Client</th>';
        print '<th>Complexité support</th><th>Statut</th><th>Créé le</th><th>Carnet actif ?</th>';
        print '</tr>';

        $prev_soc = null;
        while ($obj = $db->fetch_object($resql)) {
            // Séparateur client
            if ($obj->fk_soc != $prev_soc) {
                $prev_soc = $obj->fk_soc;
                print '<tr style="background:#f0f0f0"><td colspan="8" style="padding:5px 10px;font-weight:bold;font-size:0.9em">';
                print '<a href="'.DOL_URL_ROOT.'/societe/card.php?socid='.$obj->fk_soc.'">';
                print dol_escape_htmltag($obj->soc_name ?: '(sans client)').'</a>';
                if ($obj->nb_carnets_actifs > 0) {
                    print ' <span style="background:#27ae60;color:white;padding:1px 7px;border-radius:10px;font-size:0.82em">'.$obj->nb_carnets_actifs.' carnet(s) actif(s)</span>';
                } else {
                    print ' <span style="background:#bbb;color:white;padding:1px 7px;border-radius:10px;font-size:0.82em">Pas de carnet</span>';
                }
                print '</td></tr>';
            }

            $statut_label  = $ticket_statuts[$obj->fk_statut] ?? '?';
            $statut_color  = $statut_colors[$obj->fk_statut]  ?? '#999';
            $sev_code      = $obj->severity_code ?? '';
            $prefilled_key = SupportCarnet::complexityFromSeverity($sev_code);
            $sev_col       = $complexity_colors[$prefilled_key] ?? '#bbb';

            print '<tr class="oddeven ticket_row" data-soc="'.((int)$obj->fk_soc).'" data-prefilled="'.dol_escape_htmltag($prefilled_key).'">';
            print '<td><input type="checkbox" class="ticket_cb" value="'.$obj->rowid.'"></td>';
            print '<td><a href="'.DOL_URL_ROOT.'/ticket/card.php?track_id='.dol_escape_htmltag($obj->track_id).'" target="_blank">#'.dol_escape_htmltag($obj->track_id).'</a></td>';
            print '<td>'.dol_escape_htmltag($obj->subject).'</td>';
            print '<td><a href="'.DOL_URL_ROOT.'/societe/card.php?socid='.$obj->fk_soc.'">'.dol_escape_htmltag($obj->soc_name).'</a></td>';
            // Sévérité avec couleur mappée
            print '<td>';
            if ($sev_code) {
                print '<span style="background:'.$sev_col.';color:white;padding:2px 7px;border-radius:3px;font-size:0.82em">'.dol_escape_htmltag($sev_code).'</span>';
                if (!$prefilled_key) print ' <small style="color:#e67e22" title="Non mappé">?</small>';
            } else {
                print '<span style="color:#ccc;font-size:0.82em">—</span>';
            }
            print '</td>';
            print '<td><span style="background:'.$statut_color.';color:white;padding:2px 7px;border-radius:3px;font-size:0.82em">'.$statut_label.'</span></td>';
            print '<td>'.dol_print_date($db->jdate($obj->datec), 'day').'</td>';
            print '<td>'.($obj->nb_carnets_actifs > 0 ? '<span style="color:#27ae60" title="Carnet actif"><span class="fas fa-check"></span></span>' : '<span style="color:#ccc" title="Pas de carnet">—</span>').'</td>';
            print '</tr>';
        }
        print '</table></div>';
    }

// ════════════════════════════════════════════════════════════════════════════
} else { // mode = linked
// ════════════════════════════════════════════════════════════════════════════

    $sql = "SELECT con.rowid as cons_id, con.tickets_cost, con.complexity,
                   con.date_qualify, con.client_validated, con.note,
                   t.rowid as ticket_id, t.track_id, t.subject, t.fk_statut, t.datec,
                   t.fk_soc, s.nom as soc_name,
                   c.ref as carnet_ref, c.rowid as carnet_id
            FROM ".MAIN_DB_PREFIX."supportcredits_consumption con
            JOIN ".MAIN_DB_PREFIX."ticket t ON t.rowid = con.fk_ticket
            LEFT JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = t.fk_soc
            LEFT JOIN ".MAIN_DB_PREFIX."supportcredits_carnet c ON c.rowid = con.fk_carnet
            WHERE 1=1";

    if ($search_fk_soc > 0) {
        $sql .= " AND t.fk_soc = ".(int)$search_fk_soc;
    } elseif ($search_soc != '') {
        $sql .= " AND s.nom LIKE '%".$db->escape($search_soc)."%'";
    }
    if ($search_status >= 0) {
        $sql .= " AND t.fk_statut = ".(int)$search_status;
    }
    $sql .= " ORDER BY t.fk_soc ASC, con.date_qualify DESC";

    $resql = sc_query($db, $sql, 'unlinked/tickets');
    $nb    = $resql ? $db->num_rows($resql) : 0;

    // Panneau détachement
    print '<div style="background:#fff5f5;border:1px solid #ffd5d5;border-radius:8px;padding:12px 15px;margin-bottom:15px">';
    print '<form method="POST" action="'.dol_buildpath('/supportcredits/unlinked_tickets.php', 1).'" id="unlink_form">';
    print '<input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="action" value="unlink_batch">';
    print '<input type="hidden" name="mode" value="linked">';
    print '<div style="display:flex;gap:15px;align-items:center">';
    print '<strong>Détacher les liaisons cochées</strong>';
    print '<small style="color:#999">(les crédits seront remis aux carnets)</small>';
    print '<button type="submit" class="butActionDelete" id="btn-detacher" data-confirm="Détacher ?" style="padding:5px 15px"><span class="fas fa-unlink pictofixedwidth"></span> Détacher</button>';
    print '</div>';
    print '</form>';
    print '</div>';

    if ($nb == 0) {
        print '<div style="padding:20px;background:#f5f5f5;border-radius:6px;text-align:center">';
        print 'Aucune liaison trouvée';
        if ($search_soc || $search_status >= 0) print ' pour les filtres sélectionnés';
        print '.';
        print '</div>';
    } else {
        print '<p style="color:#888;font-size:0.9em">'.$nb.' liaison(s). ';
        print '<a href="#" id="lnk-toggle-all-linked">Tout cocher</a> | ';
        print '<a href="#" id="lnk-toggle-none-linked">Tout décocher</a></p>';

        print '<div class="div-table-responsive">';
        print '<table class="tagtable nobottomiftotal liste">';
        print '<tr class="liste_titre">';
        print '<th style="width:30px"><input type="checkbox" id="check_all_linked"></th>';
        print '<th>Ticket</th><th>Sujet</th><th>Client</th>';
        print '<th>Carnet</th><th>Complexité</th><th class="center">Débités</th>';
        print '<th>Statut</th><th>Date liaison</th><th class="center">Validé</th>';
        print '</tr>';

        $prev_soc = null;
        while ($obj = $db->fetch_object($resql)) {
            if ($obj->fk_soc != $prev_soc) {
                $prev_soc = $obj->fk_soc;
                print '<tr style="background:#f0f0f0"><td colspan="10" style="padding:5px 10px;font-weight:bold;font-size:0.9em">';
                print '<a href="'.DOL_URL_ROOT.'/societe/card.php?socid='.$obj->fk_soc.'">'.dol_escape_htmltag($obj->soc_name).'</a>';
                print '</td></tr>';
            }
            $col = $complexity_colors[$obj->complexity] ?? '#666';
            $statut_label = $ticket_statuts[$obj->fk_statut] ?? '?';
            $statut_color = $statut_colors[$obj->fk_statut]  ?? '#999';

            print '<tr class="oddeven">';
            print '<td><input type="checkbox" class="linked_cb" name="cons_ids[]" value="'.$obj->cons_id.'" form="unlink_form"></td>';
            print '<td><a href="'.DOL_URL_ROOT.'/ticket/card.php?track_id='.dol_escape_htmltag($obj->track_id).'" target="_blank">#'.dol_escape_htmltag($obj->track_id).'</a></td>';
            print '<td>'.dol_escape_htmltag($obj->subject).'</td>';
            print '<td>'.dol_escape_htmltag($obj->soc_name).'</td>';
            print '<td><a href="'.dol_buildpath('/supportcredits/card.php', 1).'?id='.$obj->carnet_id.'">'.dol_escape_htmltag($obj->carnet_ref).'</a></td>';
            print '<td><span style="background:'.$col.';color:white;padding:2px 7px;border-radius:3px;font-size:0.82em">'.SupportCarnet::getComplexityLabel($obj->complexity).'</span></td>';
            print '<td class="center"><strong>'.$obj->tickets_cost.'</strong></td>';
            print '<td><span style="background:'.$statut_color.';color:white;padding:2px 7px;border-radius:3px;font-size:0.82em">'.$statut_label.'</span></td>';
            print '<td>'.dol_print_date($db->jdate($obj->date_qualify), 'day').'</td>';
            print '<td class="center">'.($obj->client_validated ? '<span style="color:#27ae60;font-size:1.1em" title="Validé par le client"><span class="fas fa-check"></span></span>' : '<span style="color:#e67e22" title="En attente de validation"><span class="fas fa-hourglass-half" style="color:#e67e22"></span></span>').'</td>';
            print '</tr>';
        }
        print '</table></div>';
    }
}

print dol_get_fiche_end();

// Data bridge: pass SOCS_WITH_CARNET to unlinked_tickets.js
$socs_js = array();
foreach ($socs_with_carnet as $s) {
    $socs_js[] = array('id' => (int)$s->rowid, 'nom' => $s->nom);
}
print '<div id="sc-unlinked-data" data-socs="'.dol_escape_htmltag(json_encode($socs_js)).'" style="display:none;"></div>';

llxFooter();
$db->close();
