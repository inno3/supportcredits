<?php
/**
 * SupportCredits — Fiche carnet de support
 *
 * Gère le cycle de vie complet d'un carnet :
 *  - Création (formulaire + validation immédiate ou brouillon)
 *  - Consultation (statut, solde, historique des consommations)
 *  - Activation manuelle d'un carnet brouillon
 *  - Annulation d'un carnet actif
 *  - Notification client par email (bouton ou automatique si option activée)
 *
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
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formcompany.class.php';

$langs->load('supportcredits@supportcredits');

if (!$user->hasRight('supportcredits', 'read')) accessforbidden();

$id     = GETPOST('id', 'int');
$action = GETPOST('action', 'alpha');
$socid  = GETPOST('socid', 'int');
$renew  = GETPOST('renew', 'int');

$carnet = new SupportCarnet($db);
$form   = new Form($db);
$formcompany = new FormCompany($db);

// Redirect to list if no ID and not creating
if (empty($id) && $action !== 'create' && $action !== 'add') {
    header('Location: '.dol_buildpath('/supportcredits/list.php', 1));
    exit;
}

// ── Actions ──────────────────────────────────────────────────────────────────

if ($action == 'add' && $user->hasRight('supportcredits', 'write') && GETPOST('token', 'alpha') == currentToken()) {
    $carnet->fk_soc       = GETPOST('fk_soc', 'int');
    $carnet->tickets_total = GETPOST('tickets_total', 'int');
    $carnet->note_public  = GETPOST('note_public', 'restricthtml');
    $carnet->note_private = GETPOST('note_private', 'restricthtml');

    // Reconstruction des dates depuis les champs séparés de selectDate()
    $ts_start = dol_mktime(0, 0, 0,
        GETPOST('date_startmonth', 'int'),
        GETPOST('date_startday', 'int'),
        GETPOST('date_startyear', 'int')
    );
    $ts_end = dol_mktime(0, 0, 0,
        GETPOST('date_endmonth', 'int'),
        GETPOST('date_endday', 'int'),
        GETPOST('date_endyear', 'int')
    );
    $carnet->date_start = $ts_start ? date('Y-m-d', $ts_start) : date('Y-m-d');
    $months = (int) getDolGlobalString('SUPPORTCREDITS_DEFAULT_VALIDITY_MONTHS', 12);
    $carnet->date_end   = $ts_end   ? date('Y-m-d', $ts_end)   : date('Y-m-d', strtotime("+{$months} months"));

    $id = $carnet->create($user);
    if ($id > 0) {
        if (GETPOST('validate', 'alpha')) {
            $carnet->validate($user);
            dol_include_once('/supportcredits/lib/supportcredits.lib.php');
            sc_send_carnet_notification($db, $carnet);
        }
        header('Location: card.php?id='.$id);
        exit;
    } else {
        setEventMessages($carnet->error, null, 'errors');
    }
}

if ($action == 'notify_client' && $user->hasRight('supportcredits', 'write') && GETPOST('token', 'alpha') == currentToken()) {
    $carnet->fetch($id);
    dol_include_once('/supportcredits/lib/supportcredits.lib.php');
    $sent = sc_send_carnet_notification($db, $carnet);
    if ($sent) {
        setEventMessages('Email envoyé au client.', null, 'mesgs');
    } else {
        setEventMessages('Impossible d\'envoyer l\'email (aucun destinataire ou option désactivée).', null, 'warnings');
    }
    header('Location: card.php?id='.$id);
    exit;
}

if ($action == 'validate' && $user->hasRight('supportcredits', 'write') && GETPOST('token', 'alpha') == currentToken()) {
    $carnet->fetch($id);
    $carnet->validate($user);
    dol_include_once('/supportcredits/lib/supportcredits.lib.php');
    sc_send_carnet_notification($db, $carnet);
    header('Location: card.php?id='.$id);
    exit;
}

if ($action == 'cancel' && $user->hasRight('supportcredits', 'write') && GETPOST('token', 'alpha') == currentToken()) {
    $carnet->fetch($id);
    $carnet->setStatus($user, SupportCarnet::STATUS_CANCELLED);
    header('Location: card.php?id='.$id);
    exit;
}

if ($action == 'create_invoice' && $user->hasRight('supportcredits', 'write') && GETPOST('token', 'alpha') == currentToken()) {
    $carnet->fetch($id);
    $facture_id = $carnet->createInvoiceFromCarnet($user);
    if ($facture_id > 0) {
        setEventMessages($langs->trans('SCInvoiceCreatedSuccess'), null, 'mesgs');
        header('Location: '.DOL_URL_ROOT.'/compta/facture/card.php?facid='.$facture_id);
        exit;
    } else {
        setEventMessages($carnet->error, $carnet->errors, 'errors');
        header('Location: card.php?id='.$id);
        exit;
    }
}

if ($action == 'reactivate' && $user->hasRight('supportcredits', 'write') && GETPOST('token', 'alpha') == currentToken()) {
    $carnet->fetch($id);
    $result = $carnet->reactivate($user);
    if ($result > 0) {
        setEventMessages($langs->trans('SupportCreditsReactivate').': OK', null, 'mesgs');
    } else {
        setEventMessages($carnet->error, null, 'errors');
    }
    header('Location: card.php?id='.$id);
    exit;
}

if ($id > 0 && $action != 'create') {
    $ret = $carnet->fetch($id);
    if ($ret <= 0) {
        setEventMessages('Carnet introuvable', null, 'errors');
        header('Location: list.php');
        exit;
    }
}

// ── En-tête ──────────────────────────────────────────────────────────────────
llxHeader('', ($action == 'create' ? 'Nouveau carnet' : 'Carnet '.$carnet->ref), '', '', 0, 0, array('/supportcredits/js/supportcredits.js'));

// ── Formulaire de création ────────────────────────────────────────────────────
if ($action == 'create') {
    // Pré-remplissage si renouvellement d'un carnet existant
    $renew_source = null;
    $renew_tickets = 0;
    $renew_date_start = 0;
    $renew_date_end = 0;
    if ($renew > 0) {
        $renew_source = new SupportCarnet($db);
        if ($renew_source->fetch($renew) > 0) {
            $socid = $renew_source->fk_soc;
            $renew_tickets = $renew_source->tickets_total;
            // Date début = lendemain de la date de fin du carnet source
            $renew_date_start = strtotime($renew_source->date_end . ' +1 day');
            // Calculer la même durée que le carnet d'origine
            $start_ts = strtotime($renew_source->date_start);
            $end_ts   = strtotime($renew_source->date_end);
            $diff_days = (int) round(($end_ts - $start_ts) / 86400);
            $renew_date_end = strtotime(date('Y-m-d', $renew_date_start) . ' +' . $diff_days . ' days');
        } else {
            $renew_source = null;
        }
    }

    print load_fiche_titre('Créer un nouveau carnet de support', '', 'ticket');
    print '<form method="POST" action="'.dol_buildpath('/supportcredits/card.php', 1).'">';
    print '<input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="action" value="add">';

    if ($renew_source) {
        print '<div class="info">'.$langs->trans('SCRenewFrom', dol_escape_htmltag($renew_source->ref)).'</div>';
    }

    print dol_get_fiche_head();
    print '<table class="border centpercent tablefiche">';

    // Client
    print '<tr><td class="fieldrequired">Client</td><td>';
    print $formcompany->select_company($socid, 'fk_soc', '', 'Sélectionner un client', 1, 0, null, 0, 'minwidth300');
    print '</td></tr>';

    // Nb tickets
    $default_tickets = $renew_tickets > 0 ? $renew_tickets : getDolGlobalString('SUPPORTCREDITS_DEFAULT_TICKETS', 20);
    print '<tr><td class="fieldrequired">Nombre de tickets</td><td>';
    print '<input type="number" name="tickets_total" value="'.(int)$default_tickets.'" min="1" class="flat width75"> ';
    print '<small class="opacitymedium">(standard : '.getDolGlobalString('SUPPORTCREDITS_DEFAULT_TICKETS', 20).')</small>';
    print '</td></tr>';

    // Dates
    $months = getDolGlobalString('SUPPORTCREDITS_DEFAULT_VALIDITY_MONTHS', 12);
    $date_start = date('d/m/Y');
    $date_end   = date('d/m/Y', strtotime("+{$months} months"));
    print '<tr><td class="fieldrequired">Date de début</td><td>';
    $date_start_val = $renew_date_start > 0 ? $renew_date_start : -1;
    print $form->selectDate($date_start_val, 'date_start', 0, 0, 0, 'carnet_form', 1, 1);
    print '</td></tr>';
    print '<tr><td class="fieldrequired">Date d\'expiration</td><td>';
    $date_end_val = $renew_date_end > 0 ? $renew_date_end : dol_time_plus_duree(dol_now(), $months, 'm');
    print $form->selectDate($date_end_val, 'date_end', 0, 0, 0, 'carnet_form', 1, 1);
    print '<small class="opacitymedium"> (durée standard : '.$months.' mois)</small>';
    print '</td></tr>';

    // Notes
    print '<tr><td>Note publique (visible client)</td><td>';
    print '<textarea name="note_public" class="flat" rows="3" style="width:100%"></textarea>';
    print '</td></tr>';
    print '<tr><td>Note interne</td><td>';
    print '<textarea name="note_private" class="flat" rows="2" style="width:100%"></textarea>';
    print '</td></tr>';

    print '</table>';
    print dol_get_fiche_end();

    print '<div class="center">';
    print '<button type="submit" class="butAction" name="validate" value="1">Créer et activer</button>&nbsp;';
    print '<button type="submit" class="butAction" name="validate" value="0">Créer (brouillon)</button>&nbsp;';
    print '<a href="list.php" class="butActionDelete">Annuler</a>';
    print '</div>';
    print '</form>';

} else {
    // ── Fiche consultation ────────────────────────────────────────────────────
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

    print dol_get_fiche_head($head, 'card', 'Carnet de support', -1, 'ticket');

    $soc = new Societe($db);
    $soc->fetch($carnet->fk_soc);

    // Bandeau carnet épuisé
    if ($carnet->status == SupportCarnet::STATUS_EXHAUSTED || $carnet->tickets_used >= $carnet->tickets_total) {
        $renew_url = dol_buildpath('/supportcredits/card.php', 1).'?action=create&socid='.(int)$carnet->fk_soc.'&renew='.(int)$carnet->id;
        print '<div class="error" style="padding:10px">';
        print '<span class="fas fa-exclamation-triangle" style="margin-right:5px"></span> ';
        print $langs->trans('SCCarnetExhausted');
        print ' &nbsp; ';
        if (empty($carnet->fk_facture) && $user->hasRight('supportcredits', 'write')) {
            $create_invoice_url = dol_buildpath('/supportcredits/card.php', 1).'?id='.(int)$carnet->id.'&action=create_invoice&token='.newToken();
            print '<a href="'.dol_escape_htmltag($create_invoice_url).'" class="butAction" style="margin:0 5px">'.$langs->trans('SCCreateInvoice').'</a>';
        }
        if ($user->hasRight('supportcredits', 'write')) {
            print '<a href="'.dol_escape_htmltag($renew_url).'" class="butAction" style="margin:0 5px">'.$langs->trans('SCRenewCarnet').'</a>';
        }
        print '</div>';
    }

    // Boutons d'action
    print '<div class="tabsAction">';
    if ($carnet->status == SupportCarnet::STATUS_DRAFT && $user->hasRight('supportcredits', 'write')) {
        print '<a href="card.php?id='.$id.'&action=validate&token='.newToken().'" class="butAction">Activer</a>';
    }
    if ($carnet->status == SupportCarnet::STATUS_ACTIVE && $user->hasRight('supportcredits', 'write')) {
        // Bouton "Créer un ticket" — pré-remplit le client
        $ticket_url = DOL_URL_ROOT.'/ticket/card.php?action=create&socid='.$carnet->fk_soc;
        print '<a href="'.dol_escape_htmltag($ticket_url).'" class="butAction" title="Cr&eacute;er un ticket pour ce client (sera d&eacute;bit&eacute; du carnet)">Cr&eacute;er un ticket</a>';
        print '<a href="card.php?id='.$id.'&action=notify_client&token='.newToken().'" class="butAction" title="Envoyer un email au client pour lui indiquer son solde actuel">Notifier le client</a>';
        print '<a href="card.php?id='.$id.'&action=cancel&token='.newToken().'" class="butActionDelete confirm-action" data-confirm="'.dol_escape_htmltag('Annuler définitivement ce carnet ? Cette action est irréversible.').'">Annuler ce carnet</a>';
    }
    if ($user->hasRight('supportcredits', 'write')) {
        // Réactiver un carnet périmé, ou un carnet épuisé avec des tickets restants (suite à annulation de consommation)
        if ($carnet->status == SupportCarnet::STATUS_EXPIRED
            || ($carnet->status == SupportCarnet::STATUS_EXHAUSTED && $carnet->getTicketsRemaining() > 0)) {
            print '<a href="card.php?id='.$id.'&action=reactivate&token='.newToken().'" class="butAction confirm-action" data-confirm="'.dol_escape_htmltag($langs->trans('SupportCreditsReactivateConfirm')).'">'.$langs->trans('SupportCreditsReactivate').'</a>';
        }
    }
    print '<a href="card.php?action=create&socid='.$carnet->fk_soc.'" class="butAction">+ Nouveau carnet</a>';
    print '<a href="'.dol_buildpath('/supportcredits/export.php', 1).'?fk_soc='.$carnet->fk_soc.'" class="butAction">Exporter</a>';
    print '<a class="butAction" href="'.dol_buildpath('/supportcredits/report_client.php', 1).'?socid='.$carnet->fk_soc.'">'.$langs->trans('SCClientReport').'</a>';
    print '</div>';

    // Infos principales
    print '<table class="border centpercent tablefiche">';

    print '<tr><td class="titlefield">Référence</td><td><strong>'.$carnet->ref.'</strong></td>';
    print '<td>Statut</td><td>';
    // If status is Active but expiry date is past, show "Expired" orange badge
    if ($carnet->status == SupportCarnet::STATUS_ACTIVE && !empty($carnet->date_end) && $carnet->getDaysBeforeExpiry() <= 0) {
        print '<span class="badge badge-status1 badge-status" style="background-color:#e67e22;color:#fff">'.$langs->trans('SupportCreditsStatusExpired').'</span>';
    } else {
        print $carnet->getLibStatut(1);
    }
    print '</td></tr>';

    print '<tr><td>Client</td><td colspan="3">';
    print '<a href="'.DOL_URL_ROOT.'/societe/card.php?socid='.$carnet->fk_soc.'">'.$soc->nom.'</a>';
    print ' — <a href="'.dol_buildpath('/supportcredits/client_view.php', 1).'?socid='.$carnet->fk_soc.'" style="font-size:0.9em;color:#7f8c8d">Voir tous les carnets de ce client</a>';
    print '</td></tr>';

    // Contrat et commande liés
    if ($carnet->fk_contrat || $carnet->fk_commande) {
        print '<tr><td>Documents liés</td><td colspan="3">';
        if ($carnet->fk_contrat) {
            // Récupérer la référence du contrat
            $r_contrat = sc_query_soft($db, "SELECT rowid, ref FROM ".MAIN_DB_PREFIX."contrat WHERE rowid = ".(int)$carnet->fk_contrat, 'card/contrat');
            $o_contrat = $r_contrat ? $db->fetch_object($r_contrat) : null;
            print '<a href="'.DOL_URL_ROOT.'/contrat/card.php?id='.$carnet->fk_contrat.'"><span class="fas fa-file-alt pictofixedwidth"></span> Contrat '.($o_contrat ? dol_escape_htmltag($o_contrat->ref) : '#'.$carnet->fk_contrat).'</a>';
            if ($carnet->fk_commande) print ' &nbsp;|&nbsp; ';
        }
        if ($carnet->fk_commande) {
            $r_cmd = sc_query_soft($db, "SELECT rowid, ref FROM ".MAIN_DB_PREFIX."commande WHERE rowid = ".(int)$carnet->fk_commande, 'card/commande');
            $o_cmd = $r_cmd ? $db->fetch_object($r_cmd) : null;
            print '<a href="'.DOL_URL_ROOT.'/commande/card.php?id='.$carnet->fk_commande.'"><span class="fas fa-shopping-cart pictofixedwidth"></span> Commande '.($o_cmd ? dol_escape_htmltag($o_cmd->ref) : '#'.$carnet->fk_commande).'</a>';
        }
        print '</td></tr>';
    }

    // Facture liée
    print '<tr><td>'.$langs->trans('SCLinkedInvoice').'</td><td colspan="3">';
    if (!empty($carnet->fk_facture)) {
        $r_facture = sc_query_soft($db, "SELECT rowid, ref, fk_statut FROM ".MAIN_DB_PREFIX."facture WHERE rowid = ".(int)$carnet->fk_facture, 'card/facture');
        $o_facture = $r_facture ? $db->fetch_object($r_facture) : null;
        if ($o_facture) {
            print '<a href="'.DOL_URL_ROOT.'/compta/facture/card.php?facid='.(int)$carnet->fk_facture.'"><span class="fas fa-file-invoice pictofixedwidth"></span> '.dol_escape_htmltag($o_facture->ref).'</a>';
            // Afficher le statut de la facture
            $invoice_statuts = array(
                0 => array('label' => $langs->trans('BillStatusDraft'), 'badge' => 'status0'),
                1 => array('label' => $langs->trans('BillStatusNotPaid'), 'badge' => 'status1'),
                2 => array('label' => $langs->trans('BillStatusPaid'), 'badge' => 'status6'),
                3 => array('label' => $langs->trans('BillStatusCanceled'), 'badge' => 'status9'),
            );
            $fk_statut = isset($o_facture->fk_statut) ? (int)$o_facture->fk_statut : 0;
            if (isset($invoice_statuts[$fk_statut])) {
                print ' <span class="badge '.$invoice_statuts[$fk_statut]['badge'].'">'.$invoice_statuts[$fk_statut]['label'].'</span>';
            }
        } else {
            print '<a href="'.DOL_URL_ROOT.'/compta/facture/card.php?facid='.(int)$carnet->fk_facture.'"><span class="fas fa-file-invoice pictofixedwidth"></span> #'.$carnet->fk_facture.'</a>';
        }
    } else {
        print '<span class="opacitymedium">'.$langs->trans('SCNoLinkedInvoice').'</span>';
        if ($user->hasRight('supportcredits', 'write')) {
            $create_invoice_url = dol_buildpath('/supportcredits/card.php', 1).'?id='.(int)$carnet->id.'&action=create_invoice&token='.newToken();
            print ' &nbsp; <a href="'.dol_escape_htmltag($create_invoice_url).'" class="button" style="font-size:0.85em">'.$langs->trans('SCCreateInvoice').'</a>';
        }
    }
    print '</td></tr>';

    print '<tr><td>Date de début</td><td>'.dol_print_date(dol_stringtotime($carnet->date_start), 'day').'</td>';
    print '<td>Date d\'expiration</td><td>';
    $days = $carnet->getDaysBeforeExpiry();
    print dol_print_date(dol_stringtotime($carnet->date_end), 'day');
    if ($days > 0 && $days <= 60) print ' <span style="color:#e67e22"> ('.$days.' jours restants)</span>';
    if ($days <= 0) print ' <span class="badge badge-danger">PÉRIMÉ</span>';
    print '</td></tr>';

    // Décompte tickets — c'est le cœur de la fiche
    $remaining = $carnet->getTicketsRemaining();
    $pct_used  = $carnet->tickets_total > 0 ? round($carnet->tickets_used * 100 / $carnet->tickets_total) : 0;
    $bar_color = $pct_used < 75 ? '#27ae60' : ($pct_used < 90 ? '#e67e22' : '#e74c3c');

    print '<tr><td colspan="4"><hr style="margin:5px 0"></td></tr>';
    print '<tr><td>Tickets total</td><td><strong>'.$carnet->tickets_total.'</strong></td>';
    print '<td>Consommés</td><td><strong>'.$carnet->tickets_used.'</strong></td></tr>';

    print '<tr><td colspan="2">Tickets restants</td>';
    print '<td colspan="2">';
    print '<span style="font-size:1.4em;font-weight:bold;color:'.($remaining > 5 ? '#27ae60' : '#e74c3c').'">'.$remaining.'</span>';
    print ' / '.$carnet->tickets_total;
    print '<div style="background:#eee;border-radius:6px;height:16px;margin-top:5px;width:300px">';
    print '<div style="background:'.$bar_color.';width:'.$pct_used.'%;height:16px;border-radius:6px"></div>';
    print '</div>';
    print '<small>'.$pct_used.'% utilisé</small>';
    print '</td></tr>';

    if ($carnet->note_public) {
        print '<tr><td>Note client</td><td colspan="3">'.nl2br(dol_escape_htmltag($carnet->note_public)).'</td></tr>';
    }
    if ($carnet->note_private) {
        print '<tr><td>Note interne</td><td colspan="3"><em>'.nl2br(dol_escape_htmltag($carnet->note_private)).'</em></td></tr>';
    }
    print '</table>';

    // ── Historique des consommations ──────────────────────────────────────
    print '<br>';
    print load_fiche_titre('Historique des tickets consommés', '', '');

    $sql = "SELECT con.rowid, con.tickets_cost, con.complexity, con.date_qualify,
                   con.client_validated,
                   t.track_id, t.subject, t.fk_statut as ticket_status,
                   u.firstname, u.lastname
            FROM ".MAIN_DB_PREFIX."supportcredits_consumption con
            JOIN ".MAIN_DB_PREFIX."ticket t ON t.rowid = con.fk_ticket
            LEFT JOIN ".MAIN_DB_PREFIX."user u ON u.rowid = con.fk_user_qualify
            WHERE con.fk_carnet = ".(int)$id."
            ORDER BY con.date_qualify DESC";
    $r = sc_query($db, $sql, 'card/consumptions_list');

    print '<table class="tagtable nobottomiftotal liste">';
    print '<tr class="liste_titre">';
    print '<th>Ticket</th><th>Sujet</th><th>Complexité</th>';
    print '<th class="center">Coût</th><th>Qualifié par</th><th>Date</th><th>Validé client</th>';
    print '</tr>';

    $nb_cons = 0;
    if ($r) {
        while ($obj = $db->fetch_object($r)) {
            $nb_cons++;
            print '<tr class="oddeven">';
            print '<td><a href="'.DOL_URL_ROOT.'/ticket/card.php?track_id='.$obj->track_id.'">#'.$obj->track_id.'</a></td>';
            print '<td>'.dol_escape_htmltag($obj->subject).'</td>';
            print '<td>'.SupportCarnet::getComplexityLabel($obj->complexity).'</td>';
            print '<td class="center"><strong>'.$obj->tickets_cost.'</strong></td>';
            print '<td>'.dol_escape_htmltag($obj->firstname.' '.$obj->lastname).'</td>';
            print '<td>'.dol_print_date($db->jdate($obj->date_qualify), 'dayhour').'</td>';
            print '<td class="center">'.($obj->client_validated ? '<span class="badge badge-success"><span class="fas fa-check"></span></span>' : '<span class="badge badge-warning">En attente</span>').'</td>';
            print '</tr>';
        }
    }
    if ($nb_cons == 0) {
        print '<tr><td colspan="7" class="opacitymedium center">Aucune consommation enregistrée</td></tr>';
    }
    print '</table>';

    print dol_get_fiche_end();
}

llxFooter();
$db->close();
