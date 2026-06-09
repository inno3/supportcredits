<?php
/**
 * SupportCredits — Vue par client
 *
 * Deux modes selon le paramètre GET 'socid' :
 *  - Sans socid : tableau de tous les clients avec carnets, widget "à surveiller"
 *  - Avec socid : onglets Carnets / Relevé pour un client précis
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
require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/company.lib.php';

$langs->load('supportcredits@supportcredits');
if (!$user->hasRight('supportcredits', 'read')) accessforbidden();

$socid = GETPOST('socid', 'int');
// Onglet actif dans la vue client : 'carnets' (défaut) ou 'releve'
$tab   = GETPOST('tab', 'alpha');
$tab   = in_array($tab, array('carnets', 'releve')) ? $tab : 'carnets'; // whitelist

// ── Tri (vue liste clients) ──────────────────────────────────────────────────
$sortfield = GETPOST('sortfield', 'aZ09comma') ?: 'nb_actifs';
$sortorder = GETPOST('sortorder', 'aZ09')      ?: 'DESC';

$client_cols = array(
    'soc_name'        => 's.nom',
    'nb_actifs'       => 'nb_actifs',
    'total_remaining' => 'total_remaining',
    'next_expiry'     => 'next_expiry',
    'nb_carnets_total'=> 'nb_carnets_total',
);
if (!array_key_exists($sortfield, $client_cols)) $sortfield = 'nb_actifs';
$sortorder = in_array(strtoupper($sortorder), array('ASC','DESC')) ? strtoupper($sortorder) : 'DESC';
$sortorder_toggle = ($sortorder === 'ASC') ? 'DESC' : 'ASC';

// sc_sort_link_cv() est définie dans lib/supportcredits.lib.php

// ── Vue détaillée d'un client ─────────────────────────────────────────────────
if ($socid) {
    $soc = new Societe($db);
    $soc->fetch($socid);

    llxHeader('', dol_escape_htmltag($soc->nom).' - Carnets de support', '', '', 0, 0, array('/supportcredits/js/supportcredits.js'));

    // ── Bannière native Dolibarr + onglets ────────────────────────────────────
    // company.lib.php est chargé en amont, societe_prepare_head() est disponible
    sc_print_societe_banner($soc);
sc_subnav_html((int)$socid, 'carnets');

    // ── Bandeau résumé solde ─────────────────────────────────────────────────
    $sortfield_c = GETPOST('sortfield_c', 'aZ09comma') ?: 'status';
    $sortorder_c = GETPOST('sortorder_c', 'aZ09')      ?: 'ASC';
    $carnet_cols = array(
        'ref'       => 'c.ref',
        'status'    => 'c.status',
        'date_end'  => 'c.date_end',
        'remaining' => '(c.tickets_total - c.tickets_used)',
        'pct'       => '(c.tickets_used / GREATEST(c.tickets_total,1))',
    );
    if (!array_key_exists($sortfield_c, $carnet_cols)) $sortfield_c = 'status';
    $sortorder_c = in_array(strtoupper($sortorder_c), array('ASC','DESC')) ? strtoupper($sortorder_c) : 'ASC';
    $sortorder_c_toggle = ($sortorder_c === 'ASC') ? 'DESC' : 'ASC';

    // sc_sort_link_carnet() est définie dans lib/supportcredits.lib.php

    $sql_sort_c = $carnet_cols[$sortfield_c] . ' ' . $sortorder_c;

    $sql = "SELECT c.rowid, c.ref, c.tickets_total, c.tickets_used, c.status,
                   c.date_start, c.date_end, c.note_private,
                   c.fk_contrat, c.fk_commande,
                   DATEDIFF(c.date_end, CURDATE()) as days_left,
                   (SELECT COUNT(*) FROM ".MAIN_DB_PREFIX."supportcredits_consumption con
                    WHERE con.fk_carnet = c.rowid) as nb_tickets_linked
            FROM ".MAIN_DB_PREFIX."supportcredits_carnet c
            WHERE c.fk_soc = ".(int)$socid."
            ORDER BY ".$sql_sort_c;
    $resql = sc_query($db, $sql, 'client_view/query');

    $total_remaining = 0; $total_used = 0; $nb_actifs = 0;
    $rows = array();
    while ($obj = $db->fetch_object($resql)) {
        $rows[] = $obj;
        if ($obj->status == SupportCarnet::STATUS_ACTIVE) {
            $total_remaining += max(0, $obj->tickets_total - $obj->tickets_used);
            $total_used      += $obj->tickets_used;
            $nb_actifs++;
        }
    }

    // Bandeau résumé
    print '<div style="display:flex;gap:20px;margin-bottom:20px">';
    print '<div style="background:#e8f5e9;border-left:4px solid #27ae60;padding:15px 20px;border-radius:4px;flex:1">';
    print '<div style="font-size:2.5em;font-weight:bold;color:#27ae60">'.$total_remaining.'</div>';
    print '<div>tickets restants</div>';
    print '</div>';
    print '<div style="background:#f0f4ff;border-left:4px solid #3498db;padding:15px 20px;border-radius:4px;flex:1">';
    print '<div style="font-size:2.5em;font-weight:bold;color:#3498db">'.$nb_actifs.'</div>';
    print '<div>carnet(s) actif(s)</div>';
    print '</div>';
    print '<div style="background:#fafafa;border-left:4px solid #bbb;padding:15px 20px;border-radius:4px;flex:1">';
    print '<div style="font-size:2.5em;font-weight:bold;color:#888">'.count($rows).'</div>';
    print '<div>carnets au total</div>';
    print '</div>';
    print '</div>';

    // ── Actions ──────────────────────────────────────────────────────────────
    print '<div class="tabsAction">';
    print '<a href="'.dol_buildpath('/supportcredits/card.php', 1).'?action=create&socid='.$socid.'" class="butAction">+ Nouveau carnet</a>';
    print '<a href="'.dol_buildpath('/supportcredits/export.php', 1).'?fk_soc='.$socid.'" class="butAction"><span class="fas fa-download pictofixedwidth"></span> Exporter</a>';
    print '<a href="'.dol_buildpath('/supportcredits/unlinked_tickets.php', 1).'?search_fk_soc='.$socid.'&search_soc='.urlencode($soc->nom).'" class="butAction">Tickets non rattach&eacute;s</a>';
    if ($user->hasRight('supportcredits', 'write') && getDolGlobalString('SUPPORTCREDITS_PUBLIC_PORTAL_ENABLED', '1')) {
        $publicUrl = SupportCarnet::getPublicUrl((int)$socid);
        print '<a href="#" class="butAction" id="sc-btn-share" title="'.$langs->trans('SCPublicCopyLinkTooltip').'">';
        print '<span class="fas fa-link pictofixedwidth"></span> '.$langs->trans('SCPublicCopyLink').'</a>';
        // Data bridge: pass the public URL and i18n messages to supportcredits.js
        print '<div id="sc-share-data"'
            .' data-url="'.dol_escape_htmltag($publicUrl).'"'
            .' data-msg-copied="'.dol_escape_htmltag($langs->trans('SCPublicLinkCopied')).'"'
            .' data-msg-manual="'.dol_escape_htmltag($langs->trans('SCPublicCopyManual')).'"'
            .' style="display:none;"></div>';
    }
    print '</div>';

    // ── Tableau carnets ───────────────────────────────────────────────────────
    print '<table class="tagtable nobottomiftotal liste">';
    print '<tr class="liste_titre">';
    print '<th>' . sc_sort_link_carnet($socid, 'ref', 'Référence', $sortfield_c, $sortorder_c, $sortorder_c_toggle) . '</th>';
    print '<th>Période</th>';
    print '<th class="center">' . sc_sort_link_carnet($socid, 'remaining', 'Total/Restants', $sortfield_c, $sortorder_c, $sortorder_c_toggle) . '</th>';
    print '<th>' . sc_sort_link_carnet($socid, 'pct', 'Progression', $sortfield_c, $sortorder_c, $sortorder_c_toggle) . '</th>';
    print '<th>' . sc_sort_link_carnet($socid, 'status', 'Statut', $sortfield_c, $sortorder_c, $sortorder_c_toggle) . '</th>';
    print '<th>Liens</th>';
    print '</tr>';

    foreach ($rows as $obj) {
        $rem = max(0, $obj->tickets_total - $obj->tickets_used);
        $pct = $obj->tickets_total > 0 ? round($obj->tickets_used * 100 / $obj->tickets_total) : 0;
        $bar_color = $pct < 75 ? '#27ae60' : ($pct < 90 ? '#e67e22' : '#e74c3c');
        $c_obj = new SupportCarnet($db);
        $c_obj->status = $obj->status;
        $row_style = $obj->status == SupportCarnet::STATUS_ACTIVE ? '' : 'opacity:0.6';

        print '<tr class="oddeven" style="'.$row_style.'">';
        print '<td><a href="'.dol_buildpath('/supportcredits/card.php', 1).'?id='.$obj->rowid.'"><strong>'.$obj->ref.'</strong></a></td>';

        $exp_style = '';
        if ($obj->days_left <= 30 && $obj->days_left >= 0) $exp_style = 'color:#e74c3c;font-weight:bold';
        elseif ($obj->days_left <= 60) $exp_style = 'color:#e67e22';
        print '<td><small>'.dol_print_date(dol_stringtotime($obj->date_start), 'day').' → ';
        print '<span style="'.$exp_style.'">'.dol_print_date(dol_stringtotime($obj->date_end), 'day');
        if ($obj->days_left >= 0 && $obj->days_left <= 60) print ' ('.$obj->days_left.'j)';
        elseif ($obj->days_left < 0) print ' <em>expiré</em>';
        print '</span></small></td>';

        print '<td class="center">'.$obj->tickets_total.' / <strong style="color:'.($rem > 5 ? '#27ae60' : ($rem > 0 ? '#e67e22' : '#e74c3c')).'">'.$rem.'</strong></td>';

        print '<td style="min-width:100px">';
        print '<div style="background:#eee;border-radius:3px;height:8px">';
        print '<div style="background:'.$bar_color.';width:'.$pct.'%;height:8px;border-radius:3px"></div></div>';
        print '<small style="color:#888">'.$pct.'%</small>';
        print '</td>';

        print '<td>'.$c_obj->getLibStatut(1).'</td>';

        print '<td style="font-size:0.82em">';
        if ($obj->fk_contrat) print '<a href="'.DOL_URL_ROOT.'/contrat/card.php?id='.$obj->fk_contrat.'" title="Contrat">&#x1F4C4; Contrat</a> ';
        if ($obj->fk_commande) print '<a href="'.DOL_URL_ROOT.'/commande/card.php?id='.$obj->fk_commande.'" title="Commande">&#x1F6D2; Commande</a>';
        print '</td>';
        print '</tr>';

        if ($obj->nb_tickets_linked > 0) {
            print '<tr style="background:#f9f9f9;'.$row_style.'">';
            print '<td colspan="6" style="padding:3px 10px 8px 30px;font-size:0.82em;color:#666">';
            print '&#x21B3; '.$obj->nb_tickets_linked.' ticket(s) li&eacute;s &mdash; ';
            print '<a href="'.dol_buildpath('/supportcredits/consumptions.php', 1).'?id='.$obj->rowid.'">voir le d&eacute;tail</a>';
            print '</td></tr>';
        }
    }
    print '</table>';

    // ── Consommations par mois (6 derniers) ──────────────────────────────────
    print '<h4 style="margin:28px 0 10px;color:#555">Consommations r&eacute;centes</h4>';
    print '<p style="font-size:0.85em;color:#888;margin:0 0 10px">Tickets rattach&eacute;s &agrave; un carnet, group&eacute;s par mois de qualification.</p>';

    $sql_conso = "SELECT
                    DATE_FORMAT(con.date_qualify, '%Y-%m') as month_key,
                    DATE_FORMAT(con.date_qualify, '%M %Y') as month_label,
                    COUNT(con.rowid) as nb_tickets,
                    SUM(con.tickets_cost) as total_cost
                  FROM ".MAIN_DB_PREFIX."supportcredits_consumption con
                  JOIN ".MAIN_DB_PREFIX."supportcredits_carnet c ON c.rowid = con.fk_carnet
                  WHERE c.fk_soc = ".(int)$socid."
                    AND con.date_qualify >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
                  GROUP BY DATE_FORMAT(con.date_qualify, '%Y-%m')
                  ORDER BY month_key DESC
                  LIMIT 6";
    $rc = sc_query_soft($db, $sql_conso, 'client_view/conso');
    if ($rc && $db->num_rows($rc) > 0) {
        print '<table class="noborder" style="margin-bottom:16px">';
        print '<tr class="liste_titre"><th>Mois de qualification</th><th class="center">Tickets</th>';
        print '<th class="center">Co&ucirc;t (cr&eacute;dits)</th><th></th></tr>';
        while ($oc = $db->fetch_object($rc)) {
            $mk = explode('-', $oc->month_key);
            print '<tr class="oddeven">';
            print '<td>'.dol_escape_htmltag($oc->month_label).'</td>';
            print '<td class="center">'.(int)$oc->nb_tickets.'</td>';
            print '<td class="center"><strong style="color:#e67e22">-'.(int)$oc->total_cost.'</strong></td>';
            print '<td><a href="'.dol_buildpath('/supportcredits/rapport_mensuel.php', 1).'?socid='.(int)$socid
                . '&year='.(int)$mk[0].'&month='.(int)$mk[1]
                . '" class="butActionSmall">Voir le relev&eacute;</a></td>';
            print '</tr>';
        }
        print '</table>';
    } else {
        print '<p style="color:#888;font-style:italic">Aucune consommation qualifi&eacute;e sur les 6 derniers mois.</p>';
    }

    print dol_get_fiche_end();

} else {
    // ── Vue liste de tous les clients ─────────────────────────────────────────
    llxHeader('', 'Vue clients - SupportCredits', '', '', 0, 0, array('/supportcredits/js/supportcredits.js'));
    print load_fiche_titre($langs->trans('SupportCredits').' &mdash; '.$langs->trans('ThirdParties'), '', 'company');

    print '<div class="tabsAction" style="margin-bottom:0">';
    print '<a href="'.dol_buildpath('/supportcredits/export.php', 1).'" class="butAction"><span class="fas fa-download pictofixedwidth"></span> Exporter tous les clients</a>';
    print '</div>';

    $sort_col_sql = $client_cols[$sortfield] ?? 'nb_actifs';

    $sql = "SELECT
                s.rowid as fk_soc,
                s.nom as soc_name,
                COUNT(c.rowid) as nb_carnets_total,
                SUM(CASE WHEN c.status = ".SupportCarnet::STATUS_ACTIVE." THEN 1 ELSE 0 END) as nb_actifs,
                SUM(CASE WHEN c.status = ".SupportCarnet::STATUS_ACTIVE."
                         THEN (c.tickets_total - c.tickets_used) ELSE 0 END) as total_remaining,
                SUM(CASE WHEN c.status = ".SupportCarnet::STATUS_ACTIVE."
                         THEN c.tickets_total ELSE 0 END) as total_actifs_tickets,
                MIN(CASE WHEN c.status = ".SupportCarnet::STATUS_ACTIVE."
                         THEN c.date_end END) as next_expiry,
                MIN(CASE WHEN c.status = ".SupportCarnet::STATUS_ACTIVE."
                         THEN DATEDIFF(c.date_end, CURDATE()) END) as min_days_left,
                SUM(CASE WHEN c.status = ".SupportCarnet::STATUS_ACTIVE."
                         THEN c.tickets_used ELSE 0 END) as total_used
            FROM ".MAIN_DB_PREFIX."supportcredits_carnet c
            JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c.fk_soc
            GROUP BY s.rowid, s.nom
            ORDER BY ".$sort_col_sql." ".$sortorder.", s.nom ASC";

    $resql = sc_query($db, $sql, 'client_view/query');
    $nb    = $resql ? $db->num_rows($resql) : 0;

    if ($nb == 0) {
        print '<div style="padding:20px;background:#f5f5f5;border-radius:6px;text-align:center">';
        print 'Aucun client avec des carnets de support pour le moment.';
        print '</div>';
    } else {
        // ── Widget : clients à surveiller ────────────────────────────────────
        $sql_watch = "SELECT s.rowid as fk_soc, s.nom as soc_name,
                             SUM(CASE WHEN c2.status = ".SupportCarnet::STATUS_ACTIVE."
                                      THEN c2.tickets_total - c2.tickets_used ELSE 0 END) as remaining,
                             SUM(CASE WHEN c2.status = ".SupportCarnet::STATUS_ACTIVE."
                                      THEN c2.tickets_total ELSE 0 END) as total_active,
                             MIN(CASE WHEN c2.status = ".SupportCarnet::STATUS_ACTIVE."
                                      THEN DATEDIFF(c2.date_end, CURDATE()) END) as min_days,
                             MIN(CASE WHEN c2.status = ".SupportCarnet::STATUS_ACTIVE."
                                      THEN c2.date_end END) as next_expiry
                      FROM ".MAIN_DB_PREFIX."supportcredits_carnet c2
                      JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c2.fk_soc
                      WHERE c2.status = ".SupportCarnet::STATUS_ACTIVE."
                        AND c2.date_end >= CURDATE()
                      GROUP BY s.rowid, s.nom
                      HAVING (remaining * 100 / GREATEST(total_active,1)) <= 30
                         OR min_days <= 60
                      ORDER BY (remaining * 100 / GREATEST(total_active,1)) ASC, min_days ASC
                      LIMIT 10";
        $rw = sc_query_soft($db, $sql_watch, 'client_view/watch');
        if ($rw && $db->num_rows($rw) > 0) {
            print '<div style="background:#fff3cd;border:1px solid #ffc107;border-radius:8px;padding:16px;margin-bottom:20px">';
            print '<h4 style="margin:0 0 12px;color:#856404">&#x26A0;&#xFE0F; Clients &agrave; surveiller ('.($db->num_rows($rw)).')</h4>';
            print '<div style="font-size:.85em;color:#856404;margin-bottom:10px">Solde &le; 30&nbsp;% ou expiration &le; 60 jours</div>';
            print '<table style="width:100%;border-collapse:collapse;font-size:.9em">';
            print '<tr style="background:rgba(0,0,0,.04)">';
            print '<th style="padding:6px 10px;text-align:left">Client</th>';
            print '<th style="padding:6px 10px;text-align:center">Restants</th>';
            print '<th style="padding:6px 10px;text-align:center">% utilis&eacute;</th>';
            print '<th style="padding:6px 10px;text-align:right">Expiration</th>';
            print '<th style="padding:6px 10px"></th>';
            print '</tr>';
            while ($ow = $db->fetch_object($rw)) {
                $rem   = max(0, (int)$ow->remaining);
                $tot   = max(1, (int)$ow->total_active);
                $pct   = round((1 - $rem/$tot)*100);
                $days  = (int)$ow->min_days;
                $expiry = dol_print_date(dol_stringtotime((string)$ow->next_expiry), 'day');
                $r_clr = $rem > 5 ? '#856404' : ($rem > 0 ? '#e67e22' : '#e74c3c');
                $d_clr = $days <= 30 ? '#e74c3c' : ($days <= 60 ? '#e67e22' : '#495057');
                print '<tr style="border-top:1px solid rgba(0,0,0,.08)">';
                print '<td style="padding:6px 10px">';
                print '<a href="'.dol_buildpath('/supportcredits/client_view.php', 1).'?socid='.(int)$ow->fk_soc.'&tab=carnets"><strong>';
                print dol_escape_htmltag($ow->soc_name).'</strong></a></td>';
                print '<td style="padding:6px 10px;text-align:center;color:'.$r_clr.';font-weight:bold">'.$rem.'</td>';
                print '<td style="padding:6px 10px;text-align:center">'.$pct.'%</td>';
                print '<td style="padding:6px 10px;text-align:right;color:'.$d_clr.'">'.$expiry.' ('.$days.'j)</td>';
                print '<td style="padding:6px 10px;white-space:nowrap">';
                print '<a href="'.dol_buildpath('/supportcredits/card.php', 1).'?action=create&socid='.(int)$ow->fk_soc
                    . '" class="butActionSmall">+ Carnet</a>';
                print '</td></tr>';
            }
            print '</table></div>';
        }

        // Stats globales
        $sql_g = "SELECT
                    SUM(CASE WHEN status = ".SupportCarnet::STATUS_ACTIVE." THEN tickets_total - tickets_used ELSE 0 END) as total_rem,
                    SUM(CASE WHEN status = ".SupportCarnet::STATUS_ACTIVE." THEN tickets_used ELSE 0 END) as total_used_a,
                    SUM(CASE WHEN status = ".SupportCarnet::STATUS_ACTIVE." THEN tickets_total ELSE 0 END) as total_tot,
                    COUNT(CASE WHEN status = ".SupportCarnet::STATUS_ACTIVE." THEN 1 END) as nb_actifs_g
                  FROM ".MAIN_DB_PREFIX."supportcredits_carnet";
        $rg = sc_query_soft($db, $sql_g, 'client_view/global');
        $g  = $rg ? $db->fetch_object($rg) : null;

        if ($g) {
            $pct_g = $g->total_tot > 0 ? round($g->total_used_a * 100 / $g->total_tot) : 0;
            print '<div style="display:flex;gap:16px;margin-bottom:20px;flex-wrap:wrap">';
            print '<div style="background:#e8f5e9;border-radius:8px;padding:14px 20px;text-align:center">';
            print '<div style="font-size:2em;font-weight:bold;color:#27ae60">'.(int)$g->total_rem.'</div>';
            print '<div style="color:#155724;font-size:.9em">tickets restants (total)</div>';
            print '</div>';
            print '<div style="background:#f0f4ff;border-radius:8px;padding:14px 20px;text-align:center">';
            print '<div style="font-size:2em;font-weight:bold;color:#3498db">'.(int)$g->nb_actifs_g.'</div>';
            print '<div style="color:#2980b9;font-size:.9em">carnets actifs</div>';
            print '</div>';
            print '<div style="background:#fff3cd;border-radius:8px;padding:14px 20px;text-align:center">';
            print '<div style="font-size:2em;font-weight:bold;color:#856404">'.$pct_g.'%</div>';
            print '<div style="color:#856404;font-size:.9em">consomm&eacute; (carnets actifs)</div>';
            print '</div>';
            print '</div>';
        }

        // Tableau clients
        print '<div style="overflow-x:auto">';
        print '<table class="tagtable nobottomiftotal liste">';
        print '<tr class="liste_titre">';
        print '<th>'.sc_sort_link_cv('soc_name',        'Client',          $sortfield, $sortorder, $sortorder_toggle).'</th>';
        print '<th class="center">'.sc_sort_link_cv('nb_actifs',       'Carnets actifs', $sortfield, $sortorder, $sortorder_toggle).'</th>';
        print '<th class="center">'.sc_sort_link_cv('total_remaining', 'Tickets restants',$sortfield,$sortorder,$sortorder_toggle).'</th>';
        print '<th>'.sc_sort_link_cv('total_remaining', 'Progression',    $sortfield, $sortorder, $sortorder_toggle).'</th>';
        print '<th>'.sc_sort_link_cv('next_expiry',     'Prochaine exp.',  $sortfield, $sortorder, $sortorder_toggle).'</th>';
        print '<th class="center">'.sc_sort_link_cv('nb_carnets_total','Total carnets',  $sortfield, $sortorder, $sortorder_toggle).'</th>';
        print '<th></th>';
        print '</tr>';

        while ($obj = $db->fetch_object($resql)) {
            $rem     = max(0, (int)$obj->total_remaining);
            $total_a = max(1, (int)$obj->total_actifs_tickets);
            $used_a  = (int)$obj->total_used;
            $pct     = round($used_a * 100 / $total_a);
            $bar     = $pct < 75 ? '#27ae60' : ($pct < 90 ? '#e67e22' : '#e74c3c');

            $exp_style = '';
            $days = (int)$obj->min_days_left;
            if ($days <= 30) $exp_style = 'color:#e74c3c;font-weight:bold';
            elseif ($days <= 60) $exp_style = 'color:#e67e22';

            $row_color = $obj->nb_actifs > 0 ? '' : 'opacity:0.55';

            print '<tr class="oddeven" style="'.$row_color.'">';
            print '<td><a href="'.dol_buildpath('/supportcredits/client_view.php', 1).'?socid='.$obj->fk_soc.'&tab=carnets"><strong>'.dol_escape_htmltag($obj->soc_name).'</strong></a></td>';

            print '<td class="center">';
            if ($obj->nb_actifs > 0) {
                print '<span style="background:#27ae60;color:white;padding:2px 10px;border-radius:10px;font-weight:bold">'.$obj->nb_actifs.'</span>';
            } else {
                print '<span style="color:#ccc">0</span>';
            }
            print '</td>';

            print '<td class="center">';
            $col_rem = $rem > 10 ? '#27ae60' : ($rem > 0 ? '#e67e22' : '#e74c3c');
            print '<span style="font-size:1.3em;font-weight:bold;color:'.$col_rem.'">'.$rem.'</span>';
            print '</td>';

            print '<td style="min-width:130px">';
            print '<div style="background:#eee;border-radius:3px;height:10px">';
            print '<div style="background:'.$bar.';width:'.$pct.'%;height:10px;border-radius:3px"></div></div>';
            print '<small style="color:#888">'.$used_a.' / '.$total_a.' ('.$pct.'%)</small>';
            print '</td>';

            print '<td>';
            if ($obj->next_expiry) {
                print '<span style="'.$exp_style.'">'.dol_print_date(dol_stringtotime($obj->next_expiry), 'day');
                if ($days >= 0 && $days <= 60) print ' <small>('.$days.'j)</small>';
                print '</span>';
            } else {
                print '<span style="color:#ccc">&mdash;</span>';
            }
            print '</td>';

            print '<td class="center" style="color:#888">'.$obj->nb_carnets_total.'</td>';

            print '<td>';
            print '<a href="'.dol_buildpath('/supportcredits/client_view.php', 1).'?socid='.$obj->fk_soc.'&tab=carnets" class="butAction" style="padding:3px 10px;font-size:0.85em">D&eacute;tail</a>';
            print '</td>';
            print '</tr>';
        }
        print '</table></div>';
    }
}

llxFooter();
$db->close();
