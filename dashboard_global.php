<?php
/**
 * SupportCredits — Tableau de bord global des carnets
 *
 * Vue consolidée de tous les carnets : KPIs, alertes, graphique consommation, tableau paginé.
 *
 * @package SupportCredits
 * @author  inno³
 * @version 1.18.3
 */

// ── Bootstrap ──────────────────────────────────────────────────────────────────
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

if (!$user->hasRight('supportcredits', 'read')) {
    accessforbidden();
}

// ── Pagination ─────────────────────────────────────────────────────────────────
$page   = max(0, GETPOSTINT('page'));
$limit  = 25;
$offset = $page * $limit;

$threshold_pct = (int)getDolGlobalString('SUPPORTCREDITS_ALERT_THRESHOLD_PCT', 25);
$expiry_days   = (int)getDolGlobalString('SUPPORTCREDITS_ALERT_EXPIRY_DAYS', 60);

// ── KPI globaux ────────────────────────────────────────────────────────────────
$kpi_active      = 0;
$kpi_remaining   = 0;
$kpi_expiring    = 0;  // carnets actifs expirant < 60 j
$kpi_low_balance = 0;  // carnets actifs solde < 30%
$kpi_exhausted_month = 0; // épuisés ce mois-ci

$_rs = $db->query(
    "SELECT"
    . " SUM(CASE WHEN status=" . SupportCarnet::STATUS_ACTIVE . " THEN 1 ELSE 0 END) AS nb_active,"
    . " SUM(CASE WHEN status=" . SupportCarnet::STATUS_ACTIVE . " THEN (tickets_total - tickets_used) ELSE 0 END) AS nb_remaining,"
    . " SUM(CASE WHEN status=" . SupportCarnet::STATUS_ACTIVE
    .      " AND DATEDIFF(date_end, CURDATE()) BETWEEN 0 AND " . (int)$expiry_days . " THEN 1 ELSE 0 END) AS nb_expiring,"
    . " SUM(CASE WHEN status=" . SupportCarnet::STATUS_ACTIVE
    .      " AND tickets_total > 0"
    .      " AND ((tickets_total - tickets_used) * 100.0 / tickets_total) < 30 THEN 1 ELSE 0 END) AS nb_low,"
    . " SUM(CASE WHEN status=" . SupportCarnet::STATUS_EXHAUSTED
    .      " AND YEAR(tms) = YEAR(CURDATE()) AND MONTH(tms) = MONTH(CURDATE()) THEN 1 ELSE 0 END) AS nb_exhausted_month"
    . " FROM " . MAIN_DB_PREFIX . "supportcredits_carnet"
);
if ($_rs && ($_o = $db->fetch_object($_rs))) {
    $kpi_active           = (int)$_o->nb_active;
    $kpi_remaining        = (int)$_o->nb_remaining;
    $kpi_expiring         = (int)$_o->nb_expiring;
    $kpi_low_balance      = (int)$_o->nb_low;
    $kpi_exhausted_month  = (int)$_o->nb_exhausted_month;
}

// ── Données graphique : consommation mensuelle 6 derniers mois ─────────────────
$chart_labels = array();
$chart_values = array();
for ($m = 5; $m >= 0; $m--) {
    $ts        = mktime(0, 0, 0, date('n') - $m, 1, (int)date('Y'));
    $y         = date('Y', $ts);
    $mo        = date('m', $ts);
    $chart_labels[] = date('M Y', $ts);

    $_rc = $db->query(
        "SELECT COALESCE(SUM(tickets_consumed), 0) AS total"
        . " FROM " . MAIN_DB_PREFIX . "supportcredits_consumption"
        . " WHERE YEAR(date_consumption) = " . (int)$y
        . " AND MONTH(date_consumption) = " . (int)$mo
    );
    $val = 0;
    if ($_rc && ($_oc = $db->fetch_object($_rc))) {
        $val = (int)$_oc->total;
    }
    $chart_values[] = $val;
}
$chart_data = json_encode(array('labels' => $chart_labels, 'values' => $chart_values));

// ── Clients à surveiller (solde < 30% OU expiration < 60 j) ───────────────────
$sql_watch = "SELECT c.rowid, c.ref AS c_ref,"
    . " COALESCE(s.nom,'(sans client)') AS soc_name, c.fk_soc,"
    . " c.tickets_total, c.tickets_used,"
    . " (c.tickets_total - c.tickets_used) AS remaining,"
    . " ROUND((c.tickets_total - c.tickets_used) * 100.0 / NULLIF(c.tickets_total, 0)) AS pct_remaining,"
    . " c.date_end,"
    . " DATEDIFF(c.date_end, CURDATE()) AS days_left"
    . " FROM " . MAIN_DB_PREFIX . "supportcredits_carnet c"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "societe s ON s.rowid = c.fk_soc"
    . " WHERE c.status = " . SupportCarnet::STATUS_ACTIVE
    . " AND ("
    . "   (c.tickets_total > 0 AND (c.tickets_total - c.tickets_used) * 100.0 / c.tickets_total < 30)"
    . "   OR DATEDIFF(c.date_end, CURDATE()) <= " . (int)$expiry_days
    . " )"
    . " ORDER BY days_left ASC, pct_remaining ASC"
    . " LIMIT 50";

$watch_rows = array();
$_rw = $db->query($sql_watch);
if ($_rw) {
    while ($o = $db->fetch_object($_rw)) {
        $watch_rows[] = $o;
    }
}

// ── Tableau paginé : tous les carnets actifs ───────────────────────────────────
$sql_count = "SELECT COUNT(*) AS nb FROM " . MAIN_DB_PREFIX . "supportcredits_carnet c"
    . " WHERE c.status = " . SupportCarnet::STATUS_ACTIVE;
$nb_total = 0;
$_rcount = $db->query($sql_count);
if ($_rcount && ($_oc = $db->fetch_object($_rcount))) {
    $nb_total = (int)$_oc->nb;
}

$sql_all = "SELECT c.rowid, c.ref AS c_ref,"
    . " COALESCE(s.nom,'(sans client)') AS soc_name, c.fk_soc,"
    . " c.tickets_total, c.tickets_used,"
    . " (c.tickets_total - c.tickets_used) AS remaining,"
    . " ROUND(c.tickets_used * 100.0 / NULLIF(c.tickets_total, 0)) AS pct_used,"
    . " c.date_end, c.status,"
    . " DATEDIFF(c.date_end, CURDATE()) AS days_left"
    . " FROM " . MAIN_DB_PREFIX . "supportcredits_carnet c"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "societe s ON s.rowid = c.fk_soc"
    . " WHERE c.status = " . SupportCarnet::STATUS_ACTIVE
    . " ORDER BY c.date_end ASC, c.rowid ASC"
    . " LIMIT " . (int)$limit . " OFFSET " . (int)$offset;

$all_rows = array();
$_rall = $db->query($sql_all);
if ($_rall) {
    while ($o = $db->fetch_object($_rall)) {
        $all_rows[] = $o;
    }
}

// ── En-tête HTML ───────────────────────────────────────────────────────────────
$base_url   = dol_buildpath('/supportcredits/dashboard_global.php', 1);
$list_url   = dol_buildpath('/supportcredits/list.php', 1);
$card_url   = dol_buildpath('/supportcredits/card.php', 1);

// Charge le JS du graphique
print '<script src="' . dol_buildpath('/supportcredits/js/dashboard_global.js', 1) . '"></script>';

llxHeader('', $langs->trans('SupportCreditsDashboard'), '');

print load_fiche_titre(
    $langs->trans('SupportCreditsDashboard'),
    '<a class="butAction" href="' . $list_url . '">' . $langs->trans('SupportCreditsArea') . '</a>',
    'ticket'
);

// ── KPI cards ─────────────────────────────────────────────────────────────────
print '<div class="fichecenter">';
print '<div style="display:flex;gap:12px;margin-bottom:24px;flex-wrap:wrap">';

$kpis = array(
    array('label' => 'Carnets actifs',         'value' => $kpi_active,          'bg' => '#e8f5e9', 'col' => '#2e7d32', 'icon' => 'fa-folder-open'),
    array('label' => 'Tickets restants',        'value' => $kpi_remaining,       'bg' => '#e3f2fd', 'col' => '#1565c0', 'icon' => 'fa-ticket-alt'),
    array('label' => 'Expirent &lt;60 j',       'value' => $kpi_expiring,        'bg' => ($kpi_expiring > 0 ? '#fff3e0' : '#f5f5f5'), 'col' => ($kpi_expiring > 0 ? '#e65100' : '#555'), 'icon' => 'fa-clock'),
    array('label' => 'Solde bas (&lt;30%)',     'value' => $kpi_low_balance,     'bg' => ($kpi_low_balance > 0 ? '#fce4ec' : '#f5f5f5'), 'col' => ($kpi_low_balance > 0 ? '#b71c1c' : '#555'), 'icon' => 'fa-chart-line'),
    array('label' => 'Épuisés ce mois',         'value' => $kpi_exhausted_month, 'bg' => '#f3e5f5', 'col' => '#6a1b9a', 'icon' => 'fa-times-circle'),
);

foreach ($kpis as $k) {
    print '<div style="background:' . $k['bg'] . ';border-radius:8px;padding:14px 20px;min-width:140px;flex:1">';
    print '<div style="font-size:.78em;color:' . $k['col'] . ';opacity:.8"><span class="fas ' . $k['icon'] . '"></span> ' . $k['label'] . '</div>';
    print '<div style="font-size:2em;font-weight:bold;color:' . $k['col'] . '">' . $k['value'] . '</div>';
    print '</div>';
}
print '</div>';
print '</div>';

// ── Graphique consommation ────────────────────────────────────────────────────
print '<div class="fichecenter" style="margin-bottom:24px">';
print '<div style="background:#fff;border:1px solid #dee2e6;border-radius:8px;padding:16px">';
print '<h3 style="margin:0 0 12px;font-size:1em;color:#495057"><span class="fas fa-chart-bar"></span> Consommation mensuelle (6 derniers mois)</h3>';
print '<div id="sc-dashboard-chart" data-chart-values="' . dol_escape_htmltag($chart_data) . '" style="position:relative;height:180px">';
print '<canvas id="sc-consumption-canvas" style="width:100%;height:180px"></canvas>';
print '</div>';
print '</div>';
print '</div>';

// ── Clients à surveiller ──────────────────────────────────────────────────────
if (!empty($watch_rows)) {
    print '<div class="fichecenter" style="margin-bottom:24px">';
    print '<div style="background:#fff8e1;border:1px solid #ffc107;border-radius:8px;padding:16px">';
    print '<h3 style="margin:0 0 12px;font-size:1em;color:#e65100"><span class="fas fa-exclamation-triangle"></span> Clients à surveiller (' . count($watch_rows) . ')</h3>';
    print '<div class="div-table-responsive">';
    print '<table class="noborder centpercent">';
    print '<tr class="liste_titre">';
    print '<th>Client</th>';
    print '<th>Référence</th>';
    print '<th class="center">Restants %</th>';
    print '<th class="center">Expire le</th>';
    print '<th class="center">Action</th>';
    print '</tr>';

    foreach ($watch_rows as $row) {
        $pct_rem = ($row->tickets_total > 0) ? (int)round((max(0, (int)$row->remaining) * 100) / (int)$row->tickets_total) : 0;
        $dl      = (int)$row->days_left;

        $pct_col = $pct_rem < 15 ? '#c62828' : ($pct_rem < 30 ? '#e65100' : '#2e7d32');
        $dl_col  = $dl <= 14 ? '#c62828' : ($dl <= 30 ? '#e65100' : '#555');

        print '<tr class="oddeven">';
        print '<td><a href="' . DOL_URL_ROOT . '/societe/card.php?socid=' . (int)$row->fk_soc . '">'
            . dol_escape_htmltag((string)$row->soc_name) . '</a></td>';
        print '<td><a href="' . $card_url . '?id=' . (int)$row->rowid . '">'
            . dol_escape_htmltag((string)$row->c_ref) . '</a></td>';
        print '<td class="center"><strong style="color:' . $pct_col . '">' . $pct_rem . '%</strong>'
            . ' <small style="color:#888">(' . max(0, (int)$row->remaining) . '/' . (int)$row->tickets_total . ')</small></td>';
        print '<td class="center"><span style="color:' . $dl_col . ';font-weight:bold">'
            . dol_print_date(dol_stringtotime((string)$row->date_end), 'day');
        if ($dl >= 0 && $dl <= 90) {
            print ' <small>(' . $dl . 'j)</small>';
        }
        print '</span></td>';
        print '<td class="center"><a href="' . $card_url . '?id=' . (int)$row->rowid . '" class="butActionSmall">Voir</a></td>';
        print '</tr>';
    }
    print '</table>';
    print '</div>';
    print '</div>';
    print '</div>';
}

// ── Tous les carnets actifs (paginés) ─────────────────────────────────────────
print '<div class="fichecenter">';
print '<h3 style="margin:0 0 12px;font-size:1em;color:#495057"><span class="fas fa-list"></span> Tous les carnets actifs</h3>';
print '<div class="div-table-responsive">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<th>Client</th>';
print '<th>Référence</th>';
print '<th class="center">Achetés</th>';
print '<th class="center">Utilisés</th>';
print '<th class="center">Restants %</th>';
print '<th class="center">Expire le</th>';
print '<th class="center">Statut</th>';
print '</tr>';

if (empty($all_rows)) {
    print '<tr><td colspan="7" class="center opacitymedium" style="padding:24px">Aucun carnet actif</td></tr>';
} else {
    foreach ($all_rows as $row) {
        $pct  = ($row->tickets_total > 0) ? (int)$row->pct_used : 0;
        $rem  = max(0, (int)$row->remaining);
        $dl   = (int)$row->days_left;
        $pclr = $pct < 75 ? '#27ae60' : ($pct < 90 ? '#e67e22' : '#e74c3c');

        $row_style = '';
        if ($dl <= 14) {
            $row_style = 'background:#fff0f0';
        } elseif ($dl <= 30) {
            $row_style = 'background:#fffbf0';
        }

        print '<tr class="oddeven"' . ($row_style ? ' style="' . $row_style . '"' : '') . '>';
        print '<td><a href="' . DOL_URL_ROOT . '/societe/card.php?socid=' . (int)$row->fk_soc . '">'
            . dol_escape_htmltag((string)$row->soc_name) . '</a></td>';
        print '<td><a href="' . $card_url . '?id=' . (int)$row->rowid . '">'
            . dol_escape_htmltag((string)$row->c_ref) . '</a></td>';
        print '<td class="center">' . (int)$row->tickets_total . '</td>';
        print '<td class="center">' . (int)$row->tickets_used . '</td>';
        print '<td style="min-width:100px">'
            . '<div style="background:#e9ecef;border-radius:3px;height:7px;margin-bottom:2px">'
            . '<div style="background:' . $pclr . ';width:' . min(100, $pct) . '%;height:7px;border-radius:3px"></div></div>'
            . '<span style="color:#888;font-size:.78em">' . (100 - $pct) . '% restants (' . $rem . ')</span></td>';
        print '<td class="center">';
        $dl_style = $dl <= 14 ? 'color:#c0392b;font-weight:bold' : ($dl <= 30 ? 'color:#c0392b' : ($dl <= 60 ? 'color:#e67e22' : ''));
        print '<span' . ($dl_style ? ' style="' . $dl_style . '"' : '') . '>'
            . dol_print_date(dol_stringtotime((string)$row->date_end), 'day');
        if ($dl >= 0 && $dl <= 90) {
            print ' <small>(' . $dl . 'j)</small>';
        }
        print '</span></td>';
        print '<td class="center">' . sc_badge_status((int)$row->status) . '</td>';
        print '</tr>';
    }
}
print '</table>';
print '</div>';

// Pagination
if ($nb_total > $limit) {
    $nb_pages = (int)ceil($nb_total / $limit);
    print '<div class="center" style="margin-top:12px">';
    for ($p = 0; $p < $nb_pages; $p++) {
        $url_p = $base_url . '?page=' . $p;
        if ($p === $page) {
            print '<strong style="background:#3498db;color:#fff;padding:4px 9px;border-radius:3px;margin:1px">'
                . ($p + 1) . '</strong> ';
        } else {
            print '<a href="' . $url_p . '" style="color:#3498db;padding:4px 9px;margin:1px">'
                . ($p + 1) . '</a> ';
        }
    }
    print '<small style="color:#888;margin-left:8px">' . $nb_total . ' carnet(s) actif(s)</small>';
    print '</div>';
}

print '</div>';

print '<br>';
llxFooter();
$db->close();
