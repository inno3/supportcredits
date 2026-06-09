<?php
/**
 * SupportCredits — Relevé mensuel de consommation
 *
 * Affiche le détail des tickets qualifiés sur une période pour un client :
 * - Filtrable par date de qualification OU date de création du ticket
 * - Bouton d'envoi email au client
 *
 * Accessible depuis l'onglet "Relevé mensuel" de client_view.php?socid=X
 *
 * URL : /custom/supportcredits/rapport_mensuel.php?socid=42
 *       /custom/supportcredits/rapport_mensuel.php?socid=42&year=2025&month=11
 *       /custom/supportcredits/rapport_mensuel.php?socid=42&year=2025&month=11&date_mode=ticket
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
require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/company.lib.php';

$langs->load('supportcredits@supportcredits');
if (!$user->hasRight('supportcredits', 'read')) accessforbidden();

$socid     = GETPOST('socid', 'int');
$year      = (int)(GETPOST('year',  'int') ?: date('Y'));
$month     = (int)(GETPOST('month', 'int') ?: date('m'));
// Normalisation (si month hors plage)
if ($month < 1)  { $month = 12; $year--; }
if ($month > 12) { $month =  1; $year++; }
// date_mode : 'qualify' (défaut) = date de qualification | 'ticket' = date de création du ticket
$date_mode = GETPOST('date_mode', 'alpha') === 'ticket' ? 'ticket' : 'qualify';
$action    = GETPOST('action', 'alpha');

// Sans client → retour à la liste
if (!$socid && $action !== 'send_report') {
    header('Location: '.dol_buildpath('/supportcredits/client_view.php', 1));
    exit;
}

// ── Chargement client ─────────────────────────────────────────────────────────
$soc = new Societe($db);
$soc->fetch($socid);

$_month_names = array(1=>'Janvier',2=>'Février',3=>'Mars',4=>'Avril',5=>'Mai',6=>'Juin',
                      7=>'Juillet',8=>'Août',9=>'Septembre',10=>'Octobre',11=>'Novembre',12=>'Décembre');
$month_label  = $_month_names[$month].' '.$year;

$date_start = sprintf('%04d-%02d-01', $year, $month);
$date_end   = date('Y-m-t', mktime(0, 0, 0, $month, 1, $year));

// ── Action : envoi email ──────────────────────────────────────────────────────
if ($action === 'send_report' && $user->hasRight('supportcredits', 'write') && $socid > 0) {
    if (GETPOST('token', 'alpha') != currentToken()) {
        accessforbidden('Invalid token');
    }
    require_once DOL_DOCUMENT_ROOT.'/core/class/CMailFile.class.php';
    $sent = sc_send_monthly_report($db, $socid, $year, $month);
    if ($sent === true) {
        setEventMessages('Rapport envoyé au client.', null, 'mesgs');
    } elseif ($sent === 0) {
        setEventMessages('Aucune consommation ce mois-ci — rapport non envoyé.', null, 'warnings');
    } else {
        setEventMessages('Erreur lors de l\'envoi du rapport.', null, 'errors');
    }
    header('Location: '.dol_buildpath('/supportcredits/rapport_mensuel.php', 1).'?socid='.$socid.'&year='.$year.'&month='.$month.'&date_mode='.$date_mode);
    exit;
}

// ── En-tête ───────────────────────────────────────────────────────────────────
llxHeader('', 'Relevé — '.dol_escape_htmltag($soc->nom).' — '.$month_label, '');

// ── Bannière native Dolibarr + onglets ────────────────────────────────────────
// company.lib.php est chargé en amont, societe_prepare_head() est disponible
sc_print_societe_banner($soc);
sc_subnav_html((int)$socid, 'releve', $year, $month);

// ── Sélecteur de période + mode de date ──────────────────────────────────────
print '<form method="GET" action="'.dol_buildpath('/supportcredits/rapport_mensuel.php', 1).'" style="margin-bottom:16px;display:flex;align-items:center;gap:12px;flex-wrap:wrap">';
print '<input type="hidden" name="socid" value="'.(int)$socid.'">';

print '<label style="margin:0">Mois&nbsp;:';
print '<select name="month" class="flat" style="margin-left:6px">';
foreach ($_month_names as $m => $mname) {
    print '<option value="'.$m.'"'.($m == $month ? ' selected' : '').'>'.htmlspecialchars($mname, ENT_QUOTES).'</option>';
}
print '</select></label>';

print '<label style="margin:0">Ann&eacute;e&nbsp;:';
print '<select name="year" class="flat" style="margin-left:6px">';
for ($y = (int)date('Y'); $y >= (int)date('Y') - 3; $y--) {
    print '<option value="'.$y.'"'.($y == $year ? ' selected' : '').'>'.$y.'</option>';
}
print '</select></label>';

// Sélecteur du mode de date — explication inline
print '<label style="margin:0;font-size:0.9em">Filtrer par&nbsp;:';
print '<select name="date_mode" class="flat" style="margin-left:6px">';
print '<option value="qualify"'.($date_mode === 'qualify' ? ' selected' : '').'>Date de qualification</option>';
print '<option value="ticket"' .($date_mode === 'ticket'  ? ' selected' : '').'>Date de cr&eacute;ation du ticket</option>';
print '</select></label>';

print '<button type="submit" class="butAction" style="margin:0;padding:5px 14px">Afficher</button>';
print '</form>';

// Explication contextuelle du mode actif
if ($date_mode === 'qualify') {
    print '<div class="info" style="margin-bottom:14px;font-size:0.88em">';
    print '<strong>Mode&nbsp;: date de qualification.</strong> Seuls les tickets <em>qualifi&eacute;s</em> en '.$month_label.' apparaissent ici.';
    print ' Un ticket cr&eacute;&eacute; en janvier et qualifi&eacute; en f&eacute;vrier appara&icirc;t en f&eacute;vrier.';
    print ' Pour voir par date de cr&eacute;ation du ticket, changez le filtre ci-dessus.';
    print '</div>';
} else {
    print '<div class="info" style="margin-bottom:14px;font-size:0.88em">';
    print '<strong>Mode&nbsp;: date de cr&eacute;ation du ticket.</strong> Tous les tickets <em>cr&eacute;&eacute;s</em> en '.$month_label.' apparaissent ici, ';
    print 'qu\'ils soient qualifi&eacute;s ou non.';
    print '</div>';
}

// ── Requête adaptée selon le mode ────────────────────────────────────────────
if ($date_mode === 'qualify') {
    // Mode normal : tickets qualifiés ce mois
    $sql = "SELECT con.rowid, con.fk_ticket, con.tickets_cost, con.complexity,
                   con.date_qualify, con.client_validated,
                   t.track_id, t.subject,
                   DATE(con.date_qualify) as date_display,
                   c.ref as carnet_ref
            FROM ".MAIN_DB_PREFIX."supportcredits_consumption con
            JOIN ".MAIN_DB_PREFIX."supportcredits_carnet c ON c.rowid = con.fk_carnet
            JOIN ".MAIN_DB_PREFIX."ticket t ON t.rowid = con.fk_ticket
            WHERE c.fk_soc = ".(int)$socid."
              AND DATE(con.date_qualify) BETWEEN '".$db->escape($date_start)."' AND '".$db->escape($date_end)."'
            ORDER BY con.date_qualify ASC";
} else {
    // Mode "par date ticket" : tickets créés ce mois (avec ou sans consommation)
    // datec dans llx_ticket est un INTEGER Unix timestamp → FROM_UNIXTIME()
    $sql = "SELECT con.rowid, con.fk_ticket, con.tickets_cost, con.complexity,
                   con.date_qualify, con.client_validated,
                   t.track_id, t.subject,
                   DATE(FROM_UNIXTIME(t.datec)) as date_display,
                   c.ref as carnet_ref
            FROM ".MAIN_DB_PREFIX."ticket t
            JOIN ".MAIN_DB_PREFIX."supportcredits_consumption con ON con.fk_ticket = t.rowid
            JOIN ".MAIN_DB_PREFIX."supportcredits_carnet c ON c.rowid = con.fk_carnet
            WHERE c.fk_soc = ".(int)$socid."
              AND DATE(FROM_UNIXTIME(t.datec)) BETWEEN '".$db->escape($date_start)."' AND '".$db->escape($date_end)."'
            ORDER BY t.datec ASC";
}

$resql       = $db->query($sql);
$rows        = array();
$total_cost  = 0;
$total_tickets = 0;

if ($resql) {
    while ($o = $db->fetch_object($resql)) {
        $rows[] = $o;
        $total_tickets++;
        $total_cost += (int)$o->tickets_cost;
    }
}

// ── Résumé KPI ───────────────────────────────────────────────────────────────
$summary = SupportCarnet::getSummaryForSoc($db, $socid);
$rem     = $summary ? (int)$summary->remaining_all : 0;

print '<div style="display:flex;gap:16px;flex-wrap:wrap;margin-bottom:20px">';

$bg  = $total_cost > 0 ? '#fff3cd' : '#d4edda';
$clr = $total_cost > 0 ? '#856404' : '#155724';
print '<div style="background:'.$bg.';border-radius:8px;padding:14px 20px;min-width:160px;text-align:center">';
print '<div style="font-size:2em;font-weight:bold;color:'.$clr.'">'.$total_cost.'</div>';
print '<div style="color:'.$clr.';font-size:.9em">cr&eacute;dits consomm&eacute;s<br>'.$month_label.'</div>';
print '</div>';

$bg2 = $rem > 5 ? '#d4edda' : ($rem > 0 ? '#fff3cd' : '#f8d7da');
$cl2 = $rem > 5 ? '#155724' : ($rem > 0 ? '#856404' : '#721c24');
print '<div style="background:'.$bg2.';border-radius:8px;padding:14px 20px;min-width:160px;text-align:center">';
print '<div style="font-size:2em;font-weight:bold;color:'.$cl2.'">'.$rem.'</div>';
print '<div style="color:'.$cl2.';font-size:.9em">tickets restants<br>(solde actuel)</div>';
print '</div>';

if ($total_tickets > 0) {
    print '<div style="background:#f8f9fa;border-radius:8px;padding:14px 20px;min-width:160px;text-align:center">';
    print '<div style="font-size:2em;font-weight:bold;color:#495057">'.$total_tickets.'</div>';
    print '<div style="color:#6c757d;font-size:.9em">tickets ce mois</div>';
    print '</div>';
}
print '</div>';

// ── Actions ───────────────────────────────────────────────────────────────────
// ── Actions principales ───────────────────────────────────────────────────────
print '<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px">';

// Bouton PDF (disponible même si aucune conso — utile pour prouver un mois vide)
$pdf_url = dol_buildpath('/supportcredits/rapport_pdf.php', 1).'?socid='.(int)$socid.'&year='.$year.'&month='.$month;
print '<a href="'.dol_escape_htmltag($pdf_url).'" target="_blank"'
    . ' class="butAction" style="background:#2c3e50">'
    . '<span class="fas fa-print pictofixedwidth"></span> Aperçu PDF</a>';

// Bouton envoi email (seulement si conso en mode qualify)
if ($user->hasRight('supportcredits', 'write') && $total_tickets > 0 && $date_mode === 'qualify') {
    print '<a href="'.dol_buildpath('/supportcredits/rapport_mensuel.php', 1).'?socid='.(int)$socid.'&year='.$year.'&month='.$month.'&date_mode='.$date_mode.'&action=send_report&token='.currentToken().'"'
        . ' class="butAction" style="background:#3498db">'
        . '<span class="fas fa-envelope pictofixedwidth"></span> Envoyer par email</a>';
}

print '</div>';

// ── Tableau ───────────────────────────────────────────────────────────────────
if (empty($rows)) {
    print '<div class="info">Aucune consommation trouv&eacute;e en '.$month_label;
    if ($date_mode === 'qualify') {
        print ' (filtre sur la date de qualification).';
        // Proposer de basculer en mode ticket
        $url_switch = dol_buildpath('/supportcredits/rapport_mensuel.php', 1).'?socid='.(int)$socid.'&year='.$year.'&month='.$month.'&date_mode=ticket';
        print ' <a href="'.$url_switch.'">Voir par date de cr&eacute;ation du ticket &rarr;</a>';
    } else {
        print ' (filtre sur la date de cr&eacute;ation des tickets).';
    }
    print '</div>';
} else {
    $col_date = $date_mode === 'qualify' ? 'Date qualif.' : 'Date ticket';
    print '<table class="noborder centpercent">';
    print '<tr class="liste_titre">';
    print '<th>'.$col_date.'</th><th>Ticket</th><th>Sujet</th>';
    print '<th class="center">Complexit&eacute;</th>';
    print '<th class="center">Co&ucirc;t</th>';
    if ($date_mode === 'ticket') print '<th class="center">Qualifi&eacute; le</th>';
    print '<th>Carnet</th>';
    print '</tr>';

    foreach ($rows as $o) {
        $date_display = dol_print_date(strtotime($o->date_display), 'daytext');
        print '<tr class="oddeven">';
        print '<td>'.$date_display.'</td>';
        print '<td><a href="'.DOL_URL_ROOT.'/ticket/card.php?track_id='.dol_escape_htmltag($o->track_id).'">'
            . dol_escape_htmltag($o->track_id).'</a></td>';
        print '<td>'.dol_escape_htmltag($o->subject).'</td>';
        print '<td class="center">'.sc_badge_complexity($o->complexity).'</td>';
        print '<td class="center"><strong style="color:#e67e22">-'.(int)$o->tickets_cost.'</strong></td>';
        if ($date_mode === 'ticket') {
            $dq = $o->date_qualify ? dol_print_date($db->jdate($o->date_qualify), 'day') : '<em style="color:#aaa">Non qualifi&eacute;</em>';
            print '<td class="center">'.$dq.'</td>';
        }
        print '<td><code>'.dol_escape_htmltag($o->carnet_ref).'</code></td>';
        print '</tr>';
    }

    print '<tr style="background:#f8f9fa;font-weight:bold">';
    $colspan = $date_mode === 'ticket' ? 5 : 4;
    print '<td colspan="'.$colspan.'" style="text-align:right;padding:8px">Total '.$month_label.'</td>';
    print '<td class="center" style="color:#e67e22">-'.$total_cost.' cr&eacute;dit(s)</td>';
    print '<td></td>';
    print '</tr>';
    print '</table>';
}

// ── Tickets en cours (non qualifiés) ────────────────────────────────────────
// Montre les tickets créés pendant la période qui ne sont pas encore rattachés à un carnet
$sql_open = "SELECT t.rowid, t.track_id, t.subject, t.severity_code,
                    t.fk_statut as ticket_status,
                    DATE(FROM_UNIXTIME(t.datec)) as date_created
             FROM ".MAIN_DB_PREFIX."ticket t
             WHERE t.fk_soc = ".(int)$socid."
               AND DATE(FROM_UNIXTIME(t.datec)) BETWEEN '".$db->escape($date_start)."' AND '".$db->escape($date_end)."'
               AND t.rowid NOT IN (
                   SELECT con.fk_ticket FROM ".MAIN_DB_PREFIX."supportcredits_consumption con
                   JOIN ".MAIN_DB_PREFIX."supportcredits_carnet c ON c.rowid = con.fk_carnet
                   WHERE c.fk_soc = ".(int)$socid."
               )
               AND t.fk_statut NOT IN (8, 9)
             ORDER BY t.datec ASC";
$r_open = $db->query($sql_open);
$open_tickets = array();
if ($r_open) {
    while ($o = $db->fetch_object($r_open)) {
        $open_tickets[] = $o;
    }
}

if (!empty($open_tickets)) {
    print '<div style="margin-top:24px;border-top:2px solid #dee2e6;padding-top:16px">';
    print '<h3 style="margin:0 0 12px;font-size:1em;color:#e67e22">';
    print '<span class="fas fa-hourglass-half" style="color:#e67e22"></span> Tickets en cours (non qualifi&eacute;s) &mdash; '.count($open_tickets);
    print '</h3>';
    print '<p style="font-size:0.88em;color:#6c757d;margin:0 0 10px">Ces tickets ont &eacute;t&eacute; cr&eacute;&eacute;s en '.$month_label.' mais n\'ont pas encore &eacute;t&eacute; qualifi&eacute;s ni d&eacute;bit&eacute;s d\'un carnet.</p>';
    print '<table class="noborder centpercent">';
    print '<tr class="liste_titre">';
    print '<th>Date</th><th>Ticket</th><th>Sujet</th>';
    print '<th class="center">S&eacute;v&eacute;rit&eacute;</th>';
    print '<th class="center">Complexit&eacute; estim&eacute;e</th>';
    print '</tr>';
    foreach ($open_tickets as $ot) {
        $cplx_est = SupportCarnet::complexityFromSeverity($ot->severity_code);
        $cost_est = !empty($cplx_est) ? SupportCarnet::$COMPLEXITY_COST[$cplx_est] : '?';
        print '<tr class="oddeven">';
        print '<td>'.dol_print_date(strtotime($ot->date_created), 'daytext').'</td>';
        print '<td><a href="'.DOL_URL_ROOT.'/ticket/card.php?track_id='.dol_escape_htmltag($ot->track_id).'">'
            .dol_escape_htmltag($ot->track_id).'</a></td>';
        print '<td>'.dol_escape_htmltag($ot->subject).'</td>';
        print '<td class="center">'.dol_escape_htmltag($ot->severity_code ?: '—').'</td>';
        print '<td class="center">';
        if (!empty($cplx_est)) {
            print sc_badge_complexity($cplx_est).' <small style="color:#999">('.$cost_est.' cr.)</small>';
        } else {
            print '<span style="color:#999">&mdash;</span>';
        }
        print '</td>';
        print '</tr>';
    }
    print '</table>';
    print '</div>';
}

print dol_get_fiche_end();
llxFooter();
$db->close();

// sc_send_monthly_report() est définie dans lib/supportcredits.lib.php
// Elle est chargée via require_once en haut du fichier.
