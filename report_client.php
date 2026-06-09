<?php
/**
 * SupportCredits — Rapport client avec export PDF (TCPDF)
 *
 * Generates an HTML report summarizing support credit usage for a given
 * thirdparty, including all carnets (active + expired), consumption history,
 * summary statistics, and a consumption timeline chart.
 *
 * Also supports PDF export via action=generate_pdf using TCPDF.
 *
 * Accessed via ?socid=X  or without socid to show a client selector.
 *
 * @package SupportCredits
 * @author  inno3
 * @version 1.14.0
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
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formcompany.class.php';

$langs->load('supportcredits@supportcredits');

// ── Security ───────────────────────────────────────────────────────────────────
if (!$user->hasRight('supportcredits', 'read')) {
    accessforbidden();
}

$socid  = GETPOST('socid', 'int');
$action = GETPOST('action', 'alpha');

// ── No socid: show client selector ─────────────────────────────────────────────
if ($socid <= 0 && $action != 'generate_pdf') {
    llxHeader('', $langs->trans('SCClientReportTitle'), '');
    print load_fiche_titre($langs->trans('SCClientReportTitle'), '', 'ticket');

    $formcompany = new FormCompany($db);
    print '<form method="GET" action="'.dol_buildpath('/supportcredits/report_client.php', 1).'">';
    print '<div class="fichecenter">';
    print '<table class="border centpercent tablefiche">';
    print '<tr><td class="fieldrequired titlefield">'.$langs->trans('SCSelectClient').'</td><td>';
    print $formcompany->select_company('', 'socid', '', $langs->trans('SCSelectClientPlaceholder'), 1, 0, null, 0, 'minwidth300');
    print '</td></tr>';
    print '</table>';
    print '</div>';
    print '<div class="center" style="margin-top: 12px;">';
    print '<button type="submit" class="butAction">'.$langs->trans('SCShowReport').'</button>';
    print '</div>';
    print '</form>';
    llxFooter();
    $db->close();
    exit;
}

// ── Fetch thirdparty ───────────────────────────────────────────────────────────
$soc = new Societe($db);
if ($soc->fetch($socid) <= 0) {
    setEventMessages('Client introuvable (id='.$socid.')', null, 'errors');
    llxHeader('', $langs->trans('SCClientReportTitle'), '');
    llxFooter();
    $db->close();
    exit;
}

// ── Fetch ALL carnets (active + expired + exhausted) ───────────────────────────
$carnets = array();
$sql_carnets = "SELECT c.rowid, c.ref, c.tickets_total, c.tickets_used,"
    . " c.date_start, c.date_end, c.status,"
    . " (c.tickets_total - c.tickets_used) AS remaining"
    . " FROM ".MAIN_DB_PREFIX."supportcredits_carnet c"
    . " WHERE c.fk_soc = ".(int) $socid
    . " AND c.status IN (".SupportCarnet::STATUS_ACTIVE.", ".SupportCarnet::STATUS_EXHAUSTED.", ".SupportCarnet::STATUS_EXPIRED.")"
    . " ORDER BY c.date_end DESC, c.rowid DESC";

$resql = $db->query($sql_carnets);
if ($resql) {
    while ($obj = $db->fetch_object($resql)) {
        $carnets[] = $obj;
    }
}

// ── Fetch consumption history (all time for PDF, last 12 months for display) ──
$consumptions = array();
$twelve_months_ago = date('Y-m-d', strtotime('-12 months'));
$sql_cons = "SELECT co.rowid, co.fk_carnet, co.fk_ticket, co.tickets_cost,"
    . " co.complexity, co.date_creation, co.date_qualify,"
    . " co.fk_user_qualify,"
    . " t.ref AS ticket_ref, t.track_id, t.subject AS ticket_subject,"
    . " ca.ref AS carnet_ref,"
    . " u.firstname AS qualify_firstname, u.lastname AS qualify_lastname"
    . " FROM ".MAIN_DB_PREFIX."supportcredits_consumption co"
    . " INNER JOIN ".MAIN_DB_PREFIX."supportcredits_carnet ca ON ca.rowid = co.fk_carnet"
    . " LEFT JOIN ".MAIN_DB_PREFIX."ticket t ON t.rowid = co.fk_ticket"
    . " LEFT JOIN ".MAIN_DB_PREFIX."user u ON u.rowid = co.fk_user_qualify"
    . " WHERE ca.fk_soc = ".(int) $socid
    . " AND co.date_creation >= '".$db->escape($twelve_months_ago)." 00:00:00'"
    . " ORDER BY co.date_creation DESC";

$resql = $db->query($sql_cons);
if ($resql) {
    while ($obj = $db->fetch_object($resql)) {
        $consumptions[] = $obj;
    }
}

// ── Calculate summary stats ────────────────────────────────────────────────────
$stats = array(
    'total_purchased' => 0,
    'total_consumed'  => 0,
    'total_remaining' => 0,
    'avg_resolution'  => null,
);

$sql_stats = "SELECT"
    . " COALESCE(SUM(c.tickets_total), 0) AS total_purchased,"
    . " COALESCE(SUM(c.tickets_used), 0) AS total_consumed,"
    . " COALESCE(SUM(c.tickets_total - c.tickets_used), 0) AS total_remaining"
    . " FROM ".MAIN_DB_PREFIX."supportcredits_carnet c"
    . " WHERE c.fk_soc = ".(int) $socid;

$resql = $db->query($sql_stats);
if ($resql && ($obj = $db->fetch_object($resql))) {
    $stats['total_purchased'] = (int) $obj->total_purchased;
    $stats['total_consumed']  = (int) $obj->total_consumed;
    $stats['total_remaining'] = (int) $obj->total_remaining;
}

// Active carnets only for the "active remaining" stat
$stats_active = array('active_remaining' => 0, 'active_count' => 0);
$sql_active = "SELECT"
    . " COALESCE(SUM(c.tickets_total - c.tickets_used), 0) AS active_remaining,"
    . " COUNT(*) AS active_count"
    . " FROM ".MAIN_DB_PREFIX."supportcredits_carnet c"
    . " WHERE c.fk_soc = ".(int) $socid
    . " AND c.status = ".SupportCarnet::STATUS_ACTIVE;
$resql = $db->query($sql_active);
if ($resql && ($obj = $db->fetch_object($resql))) {
    $stats_active['active_remaining'] = (int) $obj->active_remaining;
    $stats_active['active_count']     = (int) $obj->active_count;
}

// Average resolution time
$sql_avg = "SELECT AVG(TIMESTAMPDIFF(HOUR, t.datec, co.date_creation)) AS avg_hours"
    . " FROM ".MAIN_DB_PREFIX."supportcredits_consumption co"
    . " INNER JOIN ".MAIN_DB_PREFIX."supportcredits_carnet ca ON ca.rowid = co.fk_carnet"
    . " INNER JOIN ".MAIN_DB_PREFIX."ticket t ON t.rowid = co.fk_ticket"
    . " WHERE ca.fk_soc = ".(int) $socid
    . " AND co.date_creation >= '".$db->escape($twelve_months_ago)." 00:00:00'";

$resql = $db->query($sql_avg);
if ($resql && ($obj = $db->fetch_object($resql))) {
    $stats['avg_resolution'] = $obj->avg_hours !== null ? round((float) $obj->avg_hours, 1) : null;
}

// ── Monthly consumption data for timeline chart ────────────────────────────────
$monthly_data = array();
$sql_monthly = "SELECT DATE_FORMAT(co.date_creation, '%Y-%m') AS month_key,"
    . " SUM(co.tickets_cost) AS month_total"
    . " FROM ".MAIN_DB_PREFIX."supportcredits_consumption co"
    . " INNER JOIN ".MAIN_DB_PREFIX."supportcredits_carnet ca ON ca.rowid = co.fk_carnet"
    . " WHERE ca.fk_soc = ".(int) $socid
    . " AND co.date_creation >= '".$db->escape($twelve_months_ago)." 00:00:00'"
    . " GROUP BY month_key"
    . " ORDER BY month_key ASC";

$resql = $db->query($sql_monthly);
if ($resql) {
    while ($obj = $db->fetch_object($resql)) {
        $monthly_data[$obj->month_key] = (int) $obj->month_total;
    }
}

// Fill missing months
$filled_monthly = array();
for ($m = 11; $m >= 0; $m--) {
    $key = date('Y-m', strtotime("-{$m} months"));
    $filled_monthly[$key] = isset($monthly_data[$key]) ? $monthly_data[$key] : 0;
}

// ── Helper: status label for PDF (no HTML) ─────────────────────────────────────
function sc_status_label_plain($status)
{
    $map = array(
        SupportCarnet::STATUS_DRAFT     => 'Brouillon',
        SupportCarnet::STATUS_ACTIVE    => 'Actif',
        SupportCarnet::STATUS_EXHAUSTED => 'Epuise',
        SupportCarnet::STATUS_EXPIRED   => 'Perime',
        SupportCarnet::STATUS_CANCELLED => 'Annule',
    );
    return isset($map[$status]) ? $map[$status] : '?';
}

function sc_complexity_label_plain($complexity)
{
    $map = array(
        'simple'  => 'Simple (1)',
        'medium'  => 'Moyen (3)',
        'complex' => 'Complexe (5)',
    );
    return isset($map[$complexity]) ? $map[$complexity] : $complexity;
}


// ═══════════════════════════════════════════════════════════════════════════════
// ── PDF GENERATION ─────────────────────────────────────────────────────────────
// ═══════════════════════════════════════════════════════════════════════════════
if ($action == 'generate_pdf' && GETPOST('token', 'alpha') == currentToken()) {
    require_once DOL_DOCUMENT_ROOT.'/core/lib/pdf.lib.php';

    // Create PDF instance (portrait A4)
    $pdf = pdf_getInstance();
    $pdf->SetCreator('Dolibarr / SupportCredits');
    $pdf->SetAuthor(dol_escape_htmltag($user->getFullName($langs)));
    $pdf->SetTitle($langs->transnoentities('SCClientReportTitle').' - '.$soc->name);
    $pdf->SetAutoPageBreak(true, 20);
    $pdf->SetMargins(15, 15, 15);

    // ── Page 1: Header + KPIs + Carnets table ──────────────────────────────────
    $pdf->AddPage('P', 'A4');

    // Header
    $pdf->SetFont('', 'B', 18);
    $pdf->SetTextColor(44, 62, 80);
    $pdf->Cell(0, 12, $langs->transnoentities('SCClientReportTitle'), 0, 1, 'C');
    $pdf->SetFont('', '', 13);
    $pdf->SetTextColor(52, 73, 94);
    $pdf->Cell(0, 8, $soc->name, 0, 1, 'C');
    $pdf->SetFont('', '', 9);
    $pdf->SetTextColor(136, 136, 136);
    $pdf->Cell(0, 6, $langs->transnoentities('SCReportGenerated').' '.dol_print_date(dol_now(), 'dayhour'), 0, 1, 'C');
    $pdf->Ln(6);

    // KPIs row
    $pdf->SetFont('', 'B', 11);
    $pdf->SetTextColor(44, 62, 80);
    $pdf->Cell(0, 8, $langs->transnoentities('SCPdfSummary'), 0, 1, 'L');

    $kpi_w = 45;
    $kpi_h = 18;
    $startX = $pdf->GetX();
    $startY = $pdf->GetY();

    // KPI boxes
    $kpis_pdf = array(
        array($langs->transnoentities('SCTotalPurchased'), $stats['total_purchased'], array(21, 101, 192)),
        array($langs->transnoentities('SCTotalConsumed'),  $stats['total_consumed'],  array(230, 126, 34)),
        array($langs->transnoentities('SCTotalRemaining'), $stats['total_remaining'], array(39, 174, 96)),
        array($langs->transnoentities('SCPdfActiveRemaining'), $stats_active['active_remaining'].' ('.$stats_active['active_count'].' carnets)', array(142, 68, 173)),
    );

    foreach ($kpis_pdf as $idx => $kpi) {
        $x = $startX + ($idx * $kpi_w);
        $pdf->SetFillColor(244, 246, 248);
        $pdf->RoundedRect($x, $startY, $kpi_w - 2, $kpi_h, 2, '1111', 'F');
        $pdf->SetFont('', 'B', 14);
        $pdf->SetTextColor($kpi[2][0], $kpi[2][1], $kpi[2][2]);
        $pdf->SetXY($x, $startY + 2);
        $pdf->Cell($kpi_w - 2, 7, $kpi[1], 0, 1, 'C');
        $pdf->SetFont('', '', 7);
        $pdf->SetTextColor(102, 102, 102);
        $pdf->SetXY($x, $startY + 9);
        $pdf->Cell($kpi_w - 2, 5, $kpi[0], 0, 1, 'C');
    }
    $pdf->SetY($startY + $kpi_h + 6);

    // Average resolution time
    if ($stats['avg_resolution'] !== null) {
        $avg_display = $stats['avg_resolution'] < 24
            ? round($stats['avg_resolution'], 1).'h'
            : round($stats['avg_resolution'] / 24, 1).'j';
        $pdf->SetFont('', '', 9);
        $pdf->SetTextColor(102, 102, 102);
        $pdf->Cell(0, 5, $langs->transnoentities('SCAvgResolution').': '.$avg_display, 0, 1, 'L');
        $pdf->Ln(3);
    }

    // Consumption percentage
    $pct_global = $stats['total_purchased'] > 0
        ? round($stats['total_consumed'] * 100 / $stats['total_purchased'])
        : 0;
    $pdf->SetFont('', '', 9);
    $pdf->SetTextColor(102, 102, 102);
    $pdf->Cell(0, 5, $langs->transnoentities('SCPdfGlobalUsage').': '.$pct_global.'%', 0, 1, 'L');
    $pdf->Ln(4);

    // ── Table 1: Carnets ───────────────────────────────────────────────────────
    $pdf->SetFont('', 'B', 11);
    $pdf->SetTextColor(44, 62, 80);
    $pdf->Cell(0, 8, $langs->transnoentities('SCPdfCarnetsTitle'), 'B', 1, 'L');
    $pdf->Ln(2);

    if (!empty($carnets)) {
        // Column widths
        $col_w = array(25, 25, 25, 20, 20, 20, 20, 25);
        $headers = array('Ref', 'DateStart', 'DateEnd', 'TicketsTotal', 'TicketsUsed', 'TicketsRemaining', 'SCPdfPctUsed', 'Status');

        // Header row
        $pdf->SetFont('', 'B', 7);
        $pdf->SetFillColor(244, 246, 248);
        $pdf->SetTextColor(44, 62, 80);
        foreach ($headers as $i => $h) {
            $pdf->Cell($col_w[$i], 6, $langs->transnoentities($h), 1, 0, 'C', true);
        }
        $pdf->Ln();

        // Data rows
        $pdf->SetFont('', '', 7);
        $fill = false;
        foreach ($carnets as $c) {
            $remaining = max(0, (int) $c->remaining);
            $pct = ($c->tickets_total > 0) ? (int) round($c->tickets_used * 100 / $c->tickets_total) : 0;
            $status_label = sc_status_label_plain((int) $c->status);

            if ($fill) { $pdf->SetFillColor(249, 249, 249); } else { $pdf->SetFillColor(255, 255, 255); }
            $pdf->SetTextColor(51, 51, 51);

            $pdf->Cell($col_w[0], 5, $c->ref, 1, 0, 'L', true);
            $pdf->Cell($col_w[1], 5, dol_print_date(dol_stringtotime($c->date_start), 'day'), 1, 0, 'C', true);
            $pdf->Cell($col_w[2], 5, dol_print_date(dol_stringtotime($c->date_end), 'day'), 1, 0, 'C', true);
            $pdf->Cell($col_w[3], 5, (int) $c->tickets_total, 1, 0, 'C', true);
            $pdf->Cell($col_w[4], 5, (int) $c->tickets_used, 1, 0, 'C', true);
            // Remaining: colored
            if ($remaining <= 0) { $pdf->SetTextColor(231, 76, 60); }
            elseif ($remaining <= 5) { $pdf->SetTextColor(230, 126, 34); }
            else { $pdf->SetTextColor(39, 174, 96); }
            $pdf->Cell($col_w[5], 5, $remaining, 1, 0, 'C', true);
            $pdf->SetTextColor(51, 51, 51);
            $pdf->Cell($col_w[6], 5, $pct.'%', 1, 0, 'C', true);
            $pdf->Cell($col_w[7], 5, $status_label, 1, 0, 'C', true);
            $pdf->Ln();
            $fill = !$fill;

            // Check if we need a page break
            if ($pdf->GetY() > 260) {
                $pdf->AddPage('P', 'A4');
            }
        }
    } else {
        $pdf->SetFont('', 'I', 9);
        $pdf->SetTextColor(136, 136, 136);
        $pdf->Cell(0, 6, $langs->transnoentities('SCPublicNoCarnets'), 0, 1, 'L');
    }

    $pdf->Ln(6);

    // ── Consumption timeline (simple bar chart) ────────────────────────────────
    if (!empty($filled_monthly) && array_sum($filled_monthly) > 0) {
        // Check page break
        if ($pdf->GetY() > 210) {
            $pdf->AddPage('P', 'A4');
        }

        $pdf->SetFont('', 'B', 11);
        $pdf->SetTextColor(44, 62, 80);
        $pdf->Cell(0, 8, $langs->transnoentities('SCPdfConsumptionChart'), 'B', 1, 'L');
        $pdf->Ln(4);

        $chart_x = 20;
        $chart_y = $pdf->GetY();
        $chart_w = 165;
        $chart_h = 45;
        $max_val = max(1, max($filled_monthly));
        $bar_count = count($filled_monthly);
        $bar_w = $chart_w / $bar_count;

        // Y-axis label
        $pdf->SetFont('', '', 6);
        $pdf->SetTextColor(136, 136, 136);
        $pdf->SetXY($chart_x - 8, $chart_y);
        $pdf->Cell(8, 4, $max_val, 0, 0, 'R');
        $pdf->SetXY($chart_x - 8, $chart_y + $chart_h - 4);
        $pdf->Cell(8, 4, '0', 0, 0, 'R');

        // Draw bars
        $idx = 0;
        foreach ($filled_monthly as $month_key => $val) {
            $bar_h = $chart_h * ($val / $max_val);
            $x = $chart_x + ($idx * $bar_w);
            $y = $chart_y + $chart_h - $bar_h;

            // Bar
            if ($bar_h > 0) {
                $pdf->SetFillColor(52, 152, 219);
                $pdf->Rect($x + 1, $y, $bar_w - 2, $bar_h, 'F');

                // Value on top
                if ($val > 0) {
                    $pdf->SetFont('', 'B', 6);
                    $pdf->SetTextColor(52, 152, 219);
                    $pdf->SetXY($x, $y - 5);
                    $pdf->Cell($bar_w, 5, $val, 0, 0, 'C');
                }
            }

            // Month label
            $month_parts = explode('-', $month_key);
            $month_label = $month_parts[1].'/'.$month_parts[0][2].$month_parts[0][3];
            $pdf->SetFont('', '', 5);
            $pdf->SetTextColor(102, 102, 102);
            $pdf->SetXY($x, $chart_y + $chart_h + 1);
            $pdf->Cell($bar_w, 4, $month_label, 0, 0, 'C');

            $idx++;
        }

        // Baseline
        $pdf->SetDrawColor(200, 200, 200);
        $pdf->Line($chart_x, $chart_y + $chart_h, $chart_x + $chart_w, $chart_y + $chart_h);

        $pdf->SetY($chart_y + $chart_h + 10);
    }

    $pdf->Ln(4);

    // ── Table 2: Consumption detail ────────────────────────────────────────────
    // Check page break
    if ($pdf->GetY() > 220) {
        $pdf->AddPage('P', 'A4');
    }

    $pdf->SetFont('', 'B', 11);
    $pdf->SetTextColor(44, 62, 80);
    $pdf->Cell(0, 8, $langs->transnoentities('SCConsumptionHistory').' ('.$langs->transnoentities('SCPdf12Months').')', 'B', 1, 'L');
    $pdf->Ln(2);

    if (!empty($consumptions)) {
        $col_c = array(22, 20, 60, 22, 14, 22, 20);
        $headers_c = array('SCPublicTicket', 'SCReportDate', 'Subject', 'Complexity', 'SCPublicCost', 'SCPdfQualifiedBy', 'Carnet');

        // Header row
        $pdf->SetFont('', 'B', 7);
        $pdf->SetFillColor(244, 246, 248);
        $pdf->SetTextColor(44, 62, 80);
        foreach ($headers_c as $i => $h) {
            $pdf->Cell($col_c[$i], 6, $langs->transnoentities($h), 1, 0, 'C', true);
        }
        $pdf->Ln();

        // Data rows
        $pdf->SetFont('', '', 7);
        $fill = false;
        foreach ($consumptions as $co) {
            // Page break check
            if ($pdf->GetY() > 270) {
                $pdf->AddPage('P', 'A4');
                // Re-print header
                $pdf->SetFont('', 'B', 7);
                $pdf->SetFillColor(244, 246, 248);
                $pdf->SetTextColor(44, 62, 80);
                foreach ($headers_c as $i => $h) {
                    $pdf->Cell($col_c[$i], 6, $langs->transnoentities($h), 1, 0, 'C', true);
                }
                $pdf->Ln();
                $pdf->SetFont('', '', 7);
            }

            $ticket_label = !empty($co->ticket_ref) ? $co->ticket_ref : (!empty($co->track_id) ? '#'.$co->track_id : '-');
            $subject_text = !empty($co->ticket_subject) ? dol_trunc($co->ticket_subject, 45) : '-';
            $qualified_by = '';
            if (!empty($co->qualify_firstname) || !empty($co->qualify_lastname)) {
                $qualified_by = trim($co->qualify_firstname.' '.$co->qualify_lastname);
            }
            $date_display = !empty($co->date_qualify)
                ? dol_print_date($db->jdate($co->date_qualify), 'day')
                : dol_print_date(dol_stringtotime($co->date_creation), 'day');

            if ($fill) { $pdf->SetFillColor(249, 249, 249); } else { $pdf->SetFillColor(255, 255, 255); }
            $pdf->SetTextColor(51, 51, 51);

            $pdf->Cell($col_c[0], 5, $ticket_label, 1, 0, 'L', true);
            $pdf->Cell($col_c[1], 5, $date_display, 1, 0, 'C', true);
            $pdf->Cell($col_c[2], 5, $subject_text, 1, 0, 'L', true);
            $pdf->Cell($col_c[3], 5, sc_complexity_label_plain($co->complexity), 1, 0, 'C', true);
            $pdf->SetFont('', 'B', 7);
            $pdf->Cell($col_c[4], 5, (int) $co->tickets_cost, 1, 0, 'C', true);
            $pdf->SetFont('', '', 7);
            $pdf->Cell($col_c[5], 5, dol_trunc($qualified_by, 18), 1, 0, 'C', true);
            $pdf->Cell($col_c[6], 5, $co->carnet_ref, 1, 0, 'C', true);
            $pdf->Ln();
            $fill = !$fill;
        }

        // Totals row
        $total_cost = 0;
        foreach ($consumptions as $co) {
            $total_cost += (int) $co->tickets_cost;
        }
        $pdf->SetFont('', 'B', 7);
        $pdf->SetFillColor(244, 246, 248);
        $pdf->SetTextColor(44, 62, 80);
        $pdf->Cell($col_c[0] + $col_c[1] + $col_c[2] + $col_c[3], 6, $langs->transnoentities('SCPdfTotal').' ('.count($consumptions).' tickets)', 1, 0, 'R', true);
        $pdf->Cell($col_c[4], 6, $total_cost, 1, 0, 'C', true);
        $pdf->Cell($col_c[5] + $col_c[6], 6, '', 1, 0, 'C', true);
        $pdf->Ln();
    } else {
        $pdf->SetFont('', 'I', 9);
        $pdf->SetTextColor(136, 136, 136);
        $pdf->Cell(0, 6, $langs->transnoentities('SCNoConsumption'), 0, 1, 'L');
    }

    // ── Footer summary ─────────────────────────────────────────────────────────
    $pdf->Ln(8);
    $pdf->SetFont('', 'B', 9);
    $pdf->SetTextColor(44, 62, 80);
    $pdf->Cell(0, 6, $langs->transnoentities('SCPdfFooterSummary'), 'B', 1, 'L');
    $pdf->SetFont('', '', 9);
    $pdf->SetTextColor(51, 51, 51);
    $pdf->Ln(2);
    $pdf->Cell(90, 5, $langs->transnoentities('SCTotalPurchased').': '.$stats['total_purchased'], 0, 0, 'L');
    $pdf->Cell(90, 5, $langs->transnoentities('SCTotalConsumed').': '.$stats['total_consumed'], 0, 1, 'L');
    $pdf->Cell(90, 5, $langs->transnoentities('SCTotalRemaining').': '.$stats['total_remaining'], 0, 0, 'L');
    $pdf->Cell(90, 5, $langs->transnoentities('SCPdfGlobalUsage').': '.$pct_global.'%', 0, 1, 'L');

    // ── Output PDF ─────────────────────────────────────────────────────────────
    $filename = 'rapport_support_'.dol_sanitizeFileName($soc->name).'_'.date('Y-m-d').'.pdf';
    $pdf->Output($filename, 'D'); // D = force download
    exit;
}


// ═══════════════════════════════════════════════════════════════════════════════
// ── HTML DISPLAY ───────────────────────────────────────────────────────────────
// ═══════════════════════════════════════════════════════════════════════════════
llxHeader('', $langs->trans('SCClientReportTitle').' - '.$soc->name, '');

// Print-friendly CSS
print '<style>
@media print {
    .tabBar, .side-nav, #id-left, #id-right, .fiche > .tabsAction,
    .sc-no-print, .tabBarWithBottom, div.mainmenu, div.leftContent,
    .login_block, #tmenu_tooltip, .fiche > .tabs { display: none !important; }
    body, .fiche { margin: 0 !important; padding: 0 !important; }
    .sc-report { border: none !important; box-shadow: none !important; }
}
.sc-report { max-width: 900px; margin: 0 auto; }
.sc-report h2 { border-bottom: 2px solid #2c3e50; padding-bottom: 6px; margin-top: 24px; color: #2c3e50; }
.sc-report table { border-collapse: collapse; width: 100%; margin-bottom: 16px; }
.sc-report table th { background: #f4f6f8; text-align: left; padding: 8px 10px; border: 1px solid #ddd; font-size: 0.88em; }
.sc-report table td { padding: 7px 10px; border: 1px solid #ddd; font-size: 0.88em; }
.sc-report .sc-kpi-box { display: inline-block; background: #f4f6f8; border-radius: 8px; padding: 12px 20px; margin: 0 10px 10px 0; min-width: 140px; text-align: center; }
.sc-report .sc-kpi-val { font-size: 1.7em; font-weight: bold; color: #2c3e50; }
.sc-report .sc-kpi-label { font-size: 0.82em; color: #666; }
.sc-progress-mini { background: #e9ecef; border-radius: 3px; height: 8px; display: inline-block; width: 80px; vertical-align: middle; }
.sc-progress-mini-fill { height: 8px; border-radius: 3px; }
.sc-chart-bar { display: inline-block; vertical-align: bottom; margin: 0 2px; background: #3498db; border-radius: 2px 2px 0 0; min-width: 1px; }
.sc-chart-container { display: flex; align-items: flex-end; height: 120px; border-bottom: 1px solid #ddd; padding: 0 5px; }
.sc-chart-labels { display: flex; padding: 4px 5px 0; }
.sc-chart-labels span { flex: 1; text-align: center; font-size: 0.72em; color: #888; }
</style>';

print '<div class="sc-report">';

// ── Action buttons ─────────────────────────────────────────────────────────────
print '<div class="sc-no-print" style="margin-bottom: 16px; text-align: right;">';
print '<a class="butAction" href="'.dol_buildpath('/supportcredits/report_client.php', 1).'?socid='.(int) $socid.'&action=generate_pdf&token='.newToken().'">'.$langs->trans('SCGeneratePdf').'</a>';
print ' <a class="butAction" href="javascript:window.print();">'.$langs->trans('SCClientReport').' (Print)</a>';
print ' <a class="butAction" href="'.dol_buildpath('/supportcredits/list.php', 1).'">'.$langs->trans('SupportCreditsArea').'</a>';
print '</div>';

// ── Header ─────────────────────────────────────────────────────────────────────
print '<div style="text-align: center; margin-bottom: 24px;">';
print '<h1 style="margin: 0; color: #2c3e50;">'.$langs->trans('SCClientReportTitle').'</h1>';
print '<p style="font-size: 1.15em; margin: 6px 0;">'.dol_escape_htmltag($soc->name).'</p>';
print '<p style="color: #888; font-size: 0.9em;">'.$langs->trans('SCReportGenerated').' '.dol_print_date(dol_now(), 'dayhour').'</p>';
print '</div>';

// ── Summary stats (KPIs) ───────────────────────────────────────────────────────
print '<h2>'.$langs->trans('SupportCredits').'</h2>';
print '<div style="margin-bottom: 20px;">';

$kpis = array(
    array($langs->trans('SCTotalPurchased'), $stats['total_purchased'], '#1565c0'),
    array($langs->trans('SCTotalConsumed'),  $stats['total_consumed'],  '#e67e22'),
    array($langs->trans('SCTotalRemaining'), $stats['total_remaining'], '#27ae60'),
    array($langs->trans('SCPdfActiveRemaining'), $stats_active['active_remaining'].' ('.$stats_active['active_count'].')', '#8e44ad'),
);
if ($stats['avg_resolution'] !== null) {
    $avg_display = $stats['avg_resolution'] < 24
        ? round($stats['avg_resolution'], 1).'h'
        : round($stats['avg_resolution'] / 24, 1).'j';
    $kpis[] = array($langs->trans('SCAvgResolution'), $avg_display, '#8e44ad');
}
foreach ($kpis as $kpi) {
    print '<div class="sc-kpi-box">';
    print '<div class="sc-kpi-val" style="color: '.$kpi[2].';">'.$kpi[1].'</div>';
    print '<div class="sc-kpi-label">'.$kpi[0].'</div>';
    print '</div>';
}
print '</div>';

// ── Consumption timeline chart (HTML) ──────────────────────────────────────────
if (!empty($filled_monthly) && array_sum($filled_monthly) > 0) {
    print '<h2>'.$langs->trans('SCPdfConsumptionChart').'</h2>';
    $max_val = max(1, max($filled_monthly));

    print '<div class="sc-chart-container">';
    foreach ($filled_monthly as $month_key => $val) {
        $bar_h = ($val > 0) ? max(4, (int) round(($val / $max_val) * 110)) : 0;
        $title_text = dol_escape_htmltag($month_key.': '.$val.' tickets');
        print '<div style="flex:1; text-align:center; position:relative;">';
        if ($val > 0) {
            print '<span style="font-size:0.72em; color:#3498db; display:block; margin-bottom:2px;">'.$val.'</span>';
        }
        print '<div class="sc-chart-bar" style="height:'.$bar_h.'px; width:80%;" title="'.$title_text.'"></div>';
        print '</div>';
    }
    print '</div>';
    print '<div class="sc-chart-labels">';
    foreach ($filled_monthly as $month_key => $val) {
        $parts = explode('-', $month_key);
        print '<span>'.$parts[1].'/'.$parts[0][2].$parts[0][3].'</span>';
    }
    print '</div>';
    print '<br>';
}

// ── All carnets table ──────────────────────────────────────────────────────────
print '<h2>'.$langs->trans('SCPdfCarnetsTitle').'</h2>';

if (empty($carnets)) {
    print '<p class="opacitymedium">'.$langs->trans('SCPublicNoCarnets').'</p>';
} else {
    print '<table>';
    print '<tr>';
    print '<th>'.$langs->trans('Ref').'</th>';
    print '<th>'.$langs->trans('DateStart').'</th>';
    print '<th>'.$langs->trans('DateEnd').'</th>';
    print '<th>'.$langs->trans('TicketsTotal').'</th>';
    print '<th>'.$langs->trans('TicketsUsed').'</th>';
    print '<th>'.$langs->trans('TicketsRemaining').'</th>';
    print '<th>'.$langs->trans('SCPdfPctUsed').'</th>';
    print '<th>'.$langs->trans('Status').'</th>';
    print '<th>'.$langs->trans('SCPublicProgress').'</th>';
    print '</tr>';

    foreach ($carnets as $c) {
        $remaining = max(0, (int) $c->remaining);
        $pct = ($c->tickets_total > 0) ? (int) round($c->tickets_used * 100 / $c->tickets_total) : 0;
        $pclr = $pct < 75 ? '#27ae60' : ($pct < 90 ? '#e67e22' : '#e74c3c');

        print '<tr>';
        print '<td><a href="'.dol_buildpath('/supportcredits/card.php', 1).'?id='.(int) $c->rowid.'">'.dol_escape_htmltag($c->ref).'</a></td>';
        print '<td class="center">'.dol_print_date(dol_stringtotime($c->date_start), 'day').'</td>';
        print '<td class="center">'.dol_print_date(dol_stringtotime($c->date_end), 'day').'</td>';
        print '<td class="center">'.(int) $c->tickets_total.'</td>';
        print '<td class="center">'.(int) $c->tickets_used.'</td>';
        print '<td class="center"><strong>'.$remaining.'</strong></td>';
        print '<td class="center">'.$pct.'%</td>';
        print '<td class="center">'.sc_badge_status((int) $c->status).'</td>';
        print '<td>';
        print '<div class="sc-progress-mini"><div class="sc-progress-mini-fill" style="background: '.$pclr.'; width: '.$pct.'%;"></div></div>';
        print ' <span style="font-size: 0.82em; color: #888;">'.$pct.'%</span>';
        print '</td>';
        print '</tr>';
    }
    print '</table>';
}

// ── Consumption history ────────────────────────────────────────────────────────
print '<h2>'.$langs->trans('SCConsumptionHistory').' ('.$langs->trans('SCPdf12Months').')</h2>';

if (empty($consumptions)) {
    print '<p class="opacitymedium">'.$langs->trans('SCNoConsumption').'</p>';
} else {
    print '<table>';
    print '<tr>';
    print '<th>'.$langs->trans('SCPublicTicket').'</th>';
    print '<th>'.$langs->trans('SCReportDate').'</th>';
    print '<th>'.$langs->trans('Subject').'</th>';
    print '<th>'.$langs->trans('Complexity').'</th>';
    print '<th>'.$langs->trans('SCPublicCost').'</th>';
    print '<th>'.$langs->trans('SCPdfQualifiedBy').'</th>';
    print '<th>'.$langs->trans('Carnet').'</th>';
    print '</tr>';

    $total_cost = 0;
    foreach ($consumptions as $co) {
        $ticket_label = !empty($co->ticket_ref) ? dol_escape_htmltag($co->ticket_ref) : (!empty($co->track_id) ? '#'.dol_escape_htmltag($co->track_id) : $langs->trans('SCPublicTicketDeleted'));
        $subject_label = !empty($co->ticket_subject) ? dol_escape_htmltag(dol_trunc($co->ticket_subject, 50)) : '-';
        $qualified_by = '';
        if (!empty($co->qualify_firstname) || !empty($co->qualify_lastname)) {
            $qualified_by = dol_escape_htmltag(trim($co->qualify_firstname.' '.$co->qualify_lastname));
        }
        $date_display = !empty($co->date_qualify)
            ? dol_print_date($db->jdate($co->date_qualify), 'day')
            : dol_print_date(dol_stringtotime($co->date_creation), 'day');

        $total_cost += (int) $co->tickets_cost;

        print '<tr class="oddeven">';
        if (!empty($co->ticket_ref)) {
            print '<td><a href="'.DOL_URL_ROOT.'/ticket/card.php?id='.(int) $co->fk_ticket.'">'.$ticket_label.'</a></td>';
        } else {
            print '<td>'.$ticket_label.'</td>';
        }
        print '<td class="center">'.$date_display.'</td>';
        print '<td>'.$subject_label.'</td>';
        print '<td class="center">'.sc_badge_complexity($co->complexity).'</td>';
        print '<td class="center"><strong>'.(int) $co->tickets_cost.'</strong></td>';
        print '<td class="center">'.$qualified_by.'</td>';
        print '<td>'.dol_escape_htmltag($co->carnet_ref).'</td>';
        print '</tr>';
    }

    // Totals row
    print '<tr style="background:#f4f6f8; font-weight:bold;">';
    print '<td colspan="4" style="text-align:right">'.$langs->trans('SCPdfTotal').' ('.count($consumptions).' tickets)</td>';
    print '<td class="center">'.$total_cost.'</td>';
    print '<td colspan="2"></td>';
    print '</tr>';
    print '</table>';
}

// ── Footer summary ─────────────────────────────────────────────────────────────
$pct_global = $stats['total_purchased'] > 0
    ? round($stats['total_consumed'] * 100 / $stats['total_purchased'])
    : 0;
print '<div style="margin-top: 20px; padding: 12px 16px; background: #f4f6f8; border-radius: 8px;">';
print '<strong>'.$langs->trans('SCPdfFooterSummary').'</strong><br>';
print $langs->trans('SCTotalPurchased').': '.$stats['total_purchased'].' &mdash; ';
print $langs->trans('SCTotalConsumed').': '.$stats['total_consumed'].' &mdash; ';
print $langs->trans('SCTotalRemaining').': '.$stats['total_remaining'].' &mdash; ';
print $langs->trans('SCPdfGlobalUsage').': '.$pct_global.'%';
print '</div>';

print '</div>'; // .sc-report

print '<br>';
llxFooter();
$db->close();
