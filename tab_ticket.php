<?php
/**
 * Onglet SupportCredits sur la fiche ticket — page autonome
 *
 * Permet de qualifier, débiter, rattacher et consulter les carnets liés
 * @package SupportCredits
 * @author  inno³
 * @version 1.7.0
 */

// Bootstrap Cloudron-compatible via la lib partagée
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

$langs->loadLangs(array('supportcredits@supportcredits', 'companies'));

if (!$user->hasRight('supportcredits', 'read')) accessforbidden();

$id     = GETPOST('id', 'int');
$action = GETPOST('action', 'alpha');

$ticket = new Ticket($db);
$ret    = $ticket->fetch($id);
if ($ret <= 0) {
    setEventMessages('Ticket introuvable', null, 'errors');
    header('Location: '.DOL_URL_ROOT.'/ticket/list.php');
    exit;
}

$fk_soc = $ticket->fk_soc;
$backurl = dol_buildpath('/supportcredits/tab_ticket.php', 1).'?id='.$id;

// ════════════════════════════════════════════════════════════════════════════
// ACTIONS
// ════════════════════════════════════════════════════════════════════════════

// ── Qualifier + débiter ──────────────────────────────────────────────────────
if ($action == 'qualify_ticket' && $user->hasRight('supportcredits', 'write') && GETPOST('token', 'alpha') == currentToken()) {
    // Chemin d'écriture unique partagé avec le hook doActions (fiche ticket native)
    $outcome = sc_qualify_from_post($db, $ticket, $user);
    setEventMessages($outcome['msg'], null, $outcome['level']);
    header('Location: '.$backurl); exit;
}

// ── Rattacher (ticket existant, avec ou sans débit) ──────────────────────────
if ($action == 'attach_ticket' && $user->hasRight('supportcredits', 'write') && GETPOST('token', 'alpha') == currentToken()) {
    $fk_carnet  = GETPOST('fk_carnet_attach', 'int');
    $complexity = GETPOST('complexity_attach', 'alpha');
    $no_debit   = GETPOST('no_debit', 'int');

    // Whitelist : seules les valeurs connues sont acceptées
    if (!$no_debit && !in_array($complexity, array('simple', 'medium', 'complex'), true)) {
        setEventMessages("Complexité invalide.", null, 'errors');
        header('Location: '.$backurl); exit;
    }
    $cost       = SupportCarnet::$COMPLEXITY_COST[$complexity] ?? 1;

    $carnet = new SupportCarnet($db);
    $carnet->fetch($fk_carnet);

    if (!$carnet->id || $carnet->fk_soc != $fk_soc) {
        setEventMessages("Carnet invalide pour ce client.", null, 'errors');
        header('Location: '.$backurl); exit;
    }

    $db->begin();
    $now  = dol_now();
    $note = $no_debit ? 'Rattachement manuel sans débit' : 'Rattachement manuel';
    $sql  = "INSERT INTO ".MAIN_DB_PREFIX."supportcredits_consumption
             (fk_carnet, fk_ticket, tickets_cost, complexity,
              fk_user_qualify, date_qualify, client_validated,
              fk_user_creat, date_creation, note)
             VALUES (".(int)$carnet->id.", ".(int)$ticket->id.", ".(int)$cost.",
             '".$db->escape($complexity)."', ".(int)$user->id.", '".$db->idate($now)."',
             1, ".(int)$user->id.", '".$db->idate($now)."', '".$db->escape($note)."')";

    if ($db->query($sql)) {
        if (!$no_debit) {
            $r_upd = $db->query("UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                        SET tickets_used = tickets_used + ".(int)$cost."
                        WHERE rowid = ".(int)$carnet->id);
            if (!$r_upd) dol_syslog('SupportCredits attach: UPDATE failed: '.$db->lasterror(), LOG_ERR);
        }
        $db->commit();
        setEventMessages("Ticket rattaché au carnet ".$carnet->ref.($no_debit ? " (traçabilité, sans débit)" : " (".$cost." ticket(s) débité(s))"), null, 'mesgs');
    } else {
        $db->rollback();
        setEventMessages("Erreur : ".$db->lasterror(), null, 'errors');
    }
    header('Location: '.$backurl); exit;
}

// ── Supprimer une consommation ───────────────────────────────────────────────
if ($action == 'delete_consumption' && $user->hasRight('supportcredits', 'write') && GETPOST('token', 'alpha') == currentToken()) {
    $cons_id = GETPOST('cons_id', 'int');
    $sql = "SELECT fk_carnet, tickets_cost, client_validated, note
            FROM ".MAIN_DB_PREFIX."supportcredits_consumption
            WHERE rowid = ".(int)$cons_id." AND fk_ticket = ".(int)$ticket->id;
    $r = sc_query($db, $sql, 'tab_ticket/delete_cons_fetch');
    if ($obj = $db->fetch_object($r)) {
        $db->begin();
        $no_debit_note = (strpos($obj->note ?? '', 'sans débit') !== false);
        if ($obj->client_validated && !$no_debit_note) {
            $r_upd = $db->query("UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                        SET tickets_used = GREATEST(0, tickets_used - ".(int)$obj->tickets_cost."),
                            status = CASE WHEN status = ".SupportCarnet::STATUS_EXHAUSTED."
                                         THEN ".SupportCarnet::STATUS_ACTIVE." ELSE status END
                        WHERE rowid = ".(int)$obj->fk_carnet);
            if (!$r_upd) dol_syslog('SupportCredits delete_cons: UPDATE failed: '.$db->lasterror(), LOG_ERR);
        }
        $r_del = $db->query("DELETE FROM ".MAIN_DB_PREFIX."supportcredits_consumption WHERE rowid = ".(int)$cons_id);
        if (!$r_del) dol_syslog('SupportCredits delete_cons: DELETE failed: '.$db->lasterror(), LOG_ERR);
        $db->commit();
        setEventMessages("Rattachement supprimé".(!$no_debit_note ? " et crédits remis au carnet" : "").".", null, 'mesgs');
    }
    header('Location: '.$backurl); exit;
}

// ════════════════════════════════════════════════════════════════════════════
// AFFICHAGE
// ════════════════════════════════════════════════════════════════════════════

// Onglets de la fiche ticket
$head = ticket_prepare_head($ticket);

llxHeader('', 'Ticket #'.$ticket->track_id.' - SupportCredits', '', '', 0, 0, array('/supportcredits/js/supportcredits.js'));

print dol_get_fiche_head($head, 'supportcredits_cost', $langs->trans("Ticket"), -1, 'ticket');

// Bannière fiche ticket
$linkback = '<a href="'.DOL_URL_ROOT.'/ticket/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
$morehtmlref = '';
dol_banner_tab($ticket, 'id', $linkback, 1, 'rowid', 'ref', $morehtmlref);

print dol_get_fiche_end();

// ── Consommations existantes pour ce ticket ──────────────────────────────────
$sql_cons = "SELECT con.rowid, con.tickets_cost, con.complexity, con.date_qualify,
                    con.client_validated, con.note,
                    c.ref as carnet_ref, c.rowid as carnet_id
             FROM ".MAIN_DB_PREFIX."supportcredits_consumption con
             JOIN ".MAIN_DB_PREFIX."supportcredits_carnet c ON c.rowid = con.fk_carnet
             WHERE con.fk_ticket = ".(int)$ticket->id."
             ORDER BY con.date_qualify DESC";
$r_cons  = sc_query($db, $sql_cons, 'tab_ticket/cons');
$existing = array();
while ($r_cons && $obj = $db->fetch_object($r_cons)) $existing[] = $obj;

$complexity_colors = array('simple' => '#27ae60', 'medium' => '#e67e22', 'complex' => '#e74c3c', 'custom' => '#8e44ad');

print '<div style="padding:5px 0 15px 0">';

// Badge de qualification
if (!empty($existing)) {
    print '<div style="background:#e8f5e9;border-left:4px solid #27ae60;padding:10px 15px;border-radius:4px;margin-bottom:15px;display:flex;align-items:center;gap:10px">';
    print '<span style="background:#27ae60;color:white;padding:3px 10px;border-radius:4px;font-weight:bold;font-size:0.85em"><span class="fas fa-check"></span> Qualifi&eacute;</span>';
    print '<span>Ce ticket est rattach&eacute; &agrave; un carnet de support</span>';
    print '</div>';
} else {
    print '<div style="background:#fff3cd;border-left:4px solid #e67e22;padding:10px 15px;border-radius:4px;margin-bottom:15px;display:flex;align-items:center;gap:10px">';
    print '<span style="background:#e67e22;color:white;padding:3px 10px;border-radius:4px;font-weight:bold;font-size:0.85em"><span class="fas fa-hourglass-half" style="color:#fff"></span> Non qualifi&eacute;</span>';
    print '<span>Ce ticket n\'a pas encore &eacute;t&eacute; qualifi&eacute; ni d&eacute;bit&eacute; d\'un carnet</span>';
    print '</div>';
}

// Bloc rattachements existants
if (!empty($existing)) {
    print '<table class="tagtable nobottomiftotal liste" style="margin-bottom:20px">';
    print '<tr class="liste_titre">';
    print '<th>Carnet</th><th>Complexit&eacute;</th><th class="center">Tickets d&eacute;bit&eacute;s</th>';
    print '<th>Date</th><th class="center">Valid&eacute; client</th><th>Note</th><th></th>';
    print '</tr>';

    foreach ($existing as $cons) {
        $col = $complexity_colors[$cons->complexity] ?? '#666';
        print '<tr class="oddeven">';
        print '<td><a href="'.dol_buildpath('/supportcredits/card.php', 1).'?id='.$cons->carnet_id.'">'.$cons->carnet_ref.'</a></td>';
        print '<td><span style="background:'.$col.';color:white;padding:2px 8px;border-radius:3px;font-size:0.85em">';
        print SupportCarnet::getComplexityLabel($cons->complexity).'</span></td>';
        print '<td class="center"><strong>'.$cons->tickets_cost.'</strong></td>';
        print '<td>'.dol_print_date($db->jdate($cons->date_qualify), 'dayhour').'</td>';
        print '<td class="center">'.($cons->client_validated
            ? '<span style="color:#27ae60;font-size:1.2em" title="Valid&eacute;"><span class="fas fa-check"></span></span>'
            : '<span style="color:#e67e22"><span class="fas fa-hourglass-half" style="color:#e67e22"></span> En attente</span>').'</td>';
        print '<td><em style="font-size:0.85em;color:#999">'.dol_escape_htmltag($cons->note ?? '').'</em></td>';
        print '<td>';
        if ($user->hasRight('supportcredits', 'write')) {
            $del_url = $backurl.'&action=delete_consumption&cons_id='.$cons->rowid.'&token='.newToken();
            print '<a href="'.dol_escape_htmltag($del_url).'" class="confirm-action" data-confirm="'.dol_escape_htmltag('Supprimer ce rattachement ?').'" title="Supprimer">';
            print '<span class="fa fa-trash" style="color:#e74c3c"></span></a>';
        }
        print '</td>';
        print '</tr>';
    }
    print '</table>';

    // Solde restant
    if ($fk_soc) {
        $summary = SupportCarnet::getSummaryForSoc($db, $fk_soc);
        if ($summary && $summary->nb_carnets > 0) {
            print '<p>Cr&eacute;dit restant pour ce client : <strong>'.(int)$summary->remaining_all.'</strong> ticket(s) ';
            print '&mdash; <a href="'.dol_buildpath('/supportcredits/tab_thirdparty.php', 1).'?socid='.$fk_soc.'">Voir les carnets</a></p>';
        }
    }

    // Formulaires dans un accordéon discret (ticket déjà qualifié)
    print '<br><details><summary style="cursor:pointer;color:#3498db;font-size:0.9em"><span class="fas fa-plus-circle"></span> Ajouter / corriger un rattachement</summary>';
    print '<div style="margin-top:15px">';
    $show_forms = true;
    $forms_in_details = true;
} else {
    // Ticket non qualifié : formulaire directement visible (pas d'accordéon)
    $show_forms = true;
    $forms_in_details = false;
}

// ── Formulaires de rattachement ───────────────────────────────────────────────
if ($show_forms) {
    if (!$fk_soc) {
        print '<div style="padding:12px;background:#fff3cd;border-left:4px solid #e67e22;border-radius:4px">';
        print '<span class="fas fa-exclamation-triangle" style="color:#e67e22"></span> Ce ticket n\'est pas associé à un tiers. Associez-le d\'abord à un client.';
        print '</div>';
    } else {
        // Carnets actifs du client
        $sql_c = "SELECT rowid, ref, tickets_total, tickets_used, date_end
                  FROM ".MAIN_DB_PREFIX."supportcredits_carnet
                  WHERE fk_soc = ".(int)$fk_soc."
                  AND status = ".SupportCarnet::STATUS_ACTIVE."
                  AND date_end >= '".date('Y-m-d')."'
                  ORDER BY date_end ASC";
        $r_c   = sc_query($db, $sql_c, 'tab_ticket/carnets');
        $carnets = array();
        while ($obj = $db->fetch_object($r_c)) $carnets[] = $obj;

        if (empty($carnets)) {
            print '<div style="padding:12px;background:#fff3cd;border-left:4px solid #e67e22;border-radius:4px">';
            print '<span class="fas fa-exclamation-triangle" style="color:#e67e22"></span> Aucun carnet de support actif pour ce client. ';
            print '<a href="'.dol_buildpath('/supportcredits/card.php', 1).'?action=create&socid='.$fk_soc.'">Créer un carnet</a>';
            print '</div>';
        } else {
            // Résumé solde (seulement si pas encore affiché)
            if (empty($existing)) {
                $summary = SupportCarnet::getSummaryForSoc($db, $fk_soc);
                print '<div style="background:#f0f4ff;border-left:4px solid #3498db;padding:10px 15px;border-radius:4px;margin-bottom:15px">';
                print '<span class="fas fa-ticket-alt pictofixedwidth"></span> Crédit disponible : <strong>'.(int)$summary->remaining_all.'</strong> ticket(s) ';
                print 'sur '.$summary->nb_carnets.' carnet(s) actif(s) ';
                if ($summary->next_expiry) print '— expire le <strong>'.dol_print_date(dol_stringtotime($summary->next_expiry), 'day').'</strong>';
                print '</div>';
            }

            // Build options
            $opts_auto = '<option value="0"><span class="fas fa-sync-alt"></span> Automatique (carnet le plus ancien valide)</option>';
            $opts      = '';
            foreach ($carnets as $c) {
                $rem   = $c->tickets_total - $c->tickets_used;
                $exp   = dol_print_date(dol_stringtotime($c->date_end), 'day');
                $opts .= '<option value="'.$c->rowid.'">'.$c->ref.' — '.$rem.' tickets restants (expire '.$exp.')</option>';
            }

            // ── Formulaire 1 : Qualifier + débiter ───────────────────────────
            print '<div style="border:1px solid #c8e6c9;border-radius:6px;padding:15px;margin-bottom:15px;background:#f9fffe">';
            print '<h4 style="margin:0 0 12px 0;color:#27ae60"><span class="fas fa-file-csv pictofixedwidth"></span> Qualifier et débiter un carnet</h4>';
            // Pré-remplissage depuis la sévérité du ticket (mapping centralisé dans SupportCarnet)
            $sev_code  = $ticket->severity_code ?? '';
            $prefilled = SupportCarnet::complexityFromSeverity($sev_code);

            print '<form method="POST" action="'.dol_escape_htmltag($backurl).'">';
            print '<input type="hidden" name="token" value="'.newToken().'">';
            print '<input type="hidden" name="action" value="qualify_ticket">';

            print '<table style="width:100%;border-collapse:collapse">';

            // Complexité — pré-remplie depuis la sévérité du ticket si possible
            print '<tr><td style="width:200px;padding:7px 0;vertical-align:top"><strong>Complexit&eacute; *</strong>'.sc_severity_tooltip_html().'</td>';
            print '<td style="padding:7px 0">';
            foreach (SupportCarnet::$COMPLEXITY_COST as $key => $cost) {
                $col     = $complexity_colors[$key] ?? '#666';
                $checked = ($prefilled === $key) ? ' checked' : '';
                print '<label style="margin-right:20px;cursor:pointer;display:inline-block;margin-bottom:5px">';
                print '<input type="radio" name="complexity" value="'.$key.'"'.$checked.' class="sc-complexity-radio" required> ';
                print '<span style="color:'.$col.'"><strong>'.SupportCarnet::getComplexityLabel($key).'</strong></span>';
                print '</label>';
            }
            // Évaluation libre : radio dédié + champ nombre de tickets
            $col_custom = $complexity_colors['custom'];
            print '<label style="margin-right:10px;cursor:pointer;display:inline-block;margin-bottom:5px">';
            print '<input type="radio" name="complexity" value="custom" class="sc-complexity-radio" id="sc-complexity-custom" required> ';
            print '<span style="color:'.$col_custom.'"><strong>Évaluation libre</strong></span>';
            print '</label>';
            print '<input type="number" name="custom_cost" id="sc-custom-cost" min="1" step="1" placeholder="nb tickets" '
                .'style="width:90px;padding:3px 6px" disabled> <span style="color:#888;font-size:0.85em">ticket(s)</span>';
            print '<script>(function(){'
                .'var radios=document.querySelectorAll(".sc-complexity-radio");'
                .'var inp=document.getElementById("sc-custom-cost");'
                .'function sync(){var c=document.getElementById("sc-complexity-custom");'
                .'inp.disabled=!c.checked;inp.required=c.checked;if(c.checked){inp.focus();}}'
                .'radios.forEach(function(r){r.addEventListener("change",sync);});sync();'
                .'})();</script>';
            if ($prefilled) {
                $cost_prefilled = SupportCarnet::$COMPLEXITY_COST[$prefilled] ?? '?';
                print '<br><small style="color:#27ae60"><span class="fas fa-check"></span> Pr&eacute;-rempli depuis la s&eacute;v&eacute;rit&eacute; ticket : <strong>'
                    .dol_escape_htmltag($sev_code).'</strong> &rarr; '
                    .SupportCarnet::getComplexityLabel($prefilled).'</small>';
            } elseif ($sev_code) {
                print '<br><small style="color:#e67e22"><span class="fas fa-exclamation-triangle" style="color:#e67e22"></span> S&eacute;v&eacute;rit&eacute; &laquo;<strong>'
                    .dol_escape_htmltag($sev_code).'</strong>&raquo; non mapp&eacute;e &mdash; v&eacute;rifiez le dictionnaire</small>';
            }
            print '</td></tr>';

            // Choix carnet
            print '<tr><td style="padding:7px 0">Carnet à débiter</td>';
            print '<td style="padding:7px 0"><select name="fk_carnet" class="flat minwidth300">'.$opts_auto.$opts.'</select></td></tr>';

            // Validation client
            print '<tr><td style="padding:7px 0">Option</td>';
            print '<td style="padding:7px 0"><label>';
            print '<input type="checkbox" name="require_client_validation" value="1"> ';
            print 'Envoyer un mail au client pour valider avant débit</label></td></tr>';

            print '</table>';
            print '<div style="margin-top:12px"><button type="submit" class="butAction"><span class="fas fa-check"></span> Qualifier et débiter</button></div>';
            print '</form>';
            print '</div>';

            // ── Formulaire 2 : Rattacher sans qualification automatique ───────
            print '<div style="border:1px solid #ddd;border-radius:6px;padding:15px;background:#fafafa">';
            print '<h4 style="margin:0 0 8px 0;color:#7f8c8d"><span class="fas fa-link"></span> Rattacher un ticket déjà traité</h4>';
            print '<p style="margin:0 0 12px 0;font-size:0.88em;color:#999">Pour les tickets anciens ou saisis manuellement — choisissez si vous débitez le carnet ou non.</p>';
            print '<form method="POST" action="'.dol_escape_htmltag($backurl).'">';
            print '<input type="hidden" name="token" value="'.newToken().'">';
            print '<input type="hidden" name="action" value="attach_ticket">';

            print '<table style="width:100%;border-collapse:collapse">';
            print '<tr><td style="width:200px;padding:6px 0"><strong>Carnet *</strong></td>';
            print '<td style="padding:6px 0"><select name="fk_carnet_attach" class="flat minwidth300">'.$opts.'</select></td></tr>';

            print '<tr><td style="padding:6px 0"><strong>Complexité *</strong></td><td style="padding:6px 0">';
            print '<select name="complexity_attach" class="flat">';
            foreach (SupportCarnet::$COMPLEXITY_COST as $key => $cost) {
                print '<option value="'.$key.'">'.SupportCarnet::getComplexityLabel($key).'</option>';
            }
            print '</select></td></tr>';

            print '<tr><td style="padding:6px 0">Débit</td><td style="padding:6px 0">';
            print '<label><input type="checkbox" name="no_debit" value="1"> ';
            print 'Rattachement sans débit (traçabilité uniquement)</label>';
            print '</td></tr>';
            print '</table>';

            print '<div style="margin-top:10px"><button type="submit" class="butAction" style="background:#7f8c8d"><span class="fas fa-link"></span> Rattacher</button></div>';
            print '</form>';
            print '</div>';
        }
    }
}

// Fermer l'accordéon si tickets existants (formulaire était dans <details>)
if (!empty($forms_in_details)) {
    print '</div></details>';
}

print '</div>';

llxFooter();
$db->close();

// ════════════════════════════════════════════════════════════════════════════
// FONCTIONS
// ════════════════════════════════════════════════════════════════════════════

// _sc_consumeOnCarnet() supprimée — remplacée par SupportCarnet::consumeOnCarnet()
// Voir class/supportcarnet.class.php

// _sc_sendValidationMail() supprimée — remplacée par sc_send_validation_email() dans lib/supportcredits.lib.php
