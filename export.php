<?php
/**
 * SupportCredits — Export des carnets et consommations
 *
 * Génère un fichier CSV ou XLSX (selon PhpSpreadsheet disponible) avec
 * trois onglets : carnets actifs, consommations, résumé par client.
 * Accessible via le menu ou les boutons d'export dans client_view.php.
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

$format    = GETPOST('format', 'alpha') ?: 'xlsx'; // xlsx | ods | csv
$fk_soc    = GETPOST('fk_soc', 'int');             // 0 = tous
$do_export = GETPOST('export', 'int');

// ── Page de lancement ─────────────────────────────────────────────────────────
if (!$do_export) {
    llxHeader('', 'Export SupportCredits', '');
    print load_fiche_titre('<span class="fas fa-download pictofixedwidth"></span> Exporter le suivi des carnets', '', 'ticket');

    print '<form method="POST" action="'.dol_buildpath('/supportcredits/export.php', 1).'">';
    print '<input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="export" value="1">';

    print '<table class="border centpercent tablefiche" style="max-width:600px">';

    // Filtre client
    print '<tr><td class="titlefield" style="width:200px">Client</td><td>';
    print '<select name="fk_soc" class="flat minwidth300">';
    print '<option value="0">Tous les clients</option>';
    $sql_s = "SELECT DISTINCT s.rowid, s.nom
              FROM ".MAIN_DB_PREFIX."societe s
              JOIN ".MAIN_DB_PREFIX."supportcredits_carnet c ON c.fk_soc = s.rowid
              ORDER BY s.nom";
    $r_s = $db->query($sql_s);
    while ($r_s && $o = $db->fetch_object($r_s)) {
        print '<option value="'.$o->rowid.'"'.($fk_soc == $o->rowid ? ' selected' : '').'>'.dol_escape_htmltag($o->nom).'</option>';
    }
    print '</select>';
    print '</td></tr>';

    // Format
    print '<tr><td>Format</td><td>';
    foreach (array('xlsx' => '<span class="fas fa-file-excel pictofixedwidth"></span> Excel (.xlsx)', 'ods' => '<span class="fas fa-file-alt pictofixedwidth"></span> Calc (.ods)', 'csv' => '<span class="fas fa-file-csv pictofixedwidth"></span> CSV (.csv)') as $k => $v) {
        print '<label style="margin-right:20px"><input type="radio" name="format" value="'.$k.'"'.($format === $k ? ' checked' : '').('xlsx' === $k && !$format ? ' checked' : '').'> '.$v.'</label>';
    }
    print '</td></tr>';

    // Contenu
    print '<tr><td>Contenu</td><td>';
    print '<label><input type="checkbox" name="inc_synthese" value="1" checked> Synthèse clients</label><br>';
    print '<label><input type="checkbox" name="inc_carnets" value="1" checked> Détail carnets</label><br>';
    print '<label><input type="checkbox" name="inc_tickets" value="1" checked> Tickets consommés</label>';
    print '</td></tr>';

    print '</table>';
    print '<div style="margin-top:15px">';
    print '<button type="submit" class="butAction"><span class="fas fa-download pictofixedwidth"></span> Télécharger l\'export</button>';
    print ' <a href="list.php" class="butAction" style="background:#7f8c8d">Annuler</a>';
    print '</div>';
    print '</form>';

    llxFooter();
    $db->close();
    exit;
}

// ════════════════════════════════════════════════════════════════════════════
// GÉNÉRATION DU FICHIER
// ════════════════════════════════════════════════════════════════════════════

$inc_synthese = GETPOST('inc_synthese', 'int');
$inc_carnets  = GETPOST('inc_carnets', 'int');
$inc_tickets  = GETPOST('inc_tickets', 'int');

// Charger PhpSpreadsheet (inclus dans Dolibarr)
$spreadsheet_path = DOL_DOCUMENT_ROOT.'/includes/phpspreadsheet/vendor/autoload.php';
if (!file_exists($spreadsheet_path)) {
    // Fallback : export CSV si PhpSpreadsheet absent
    $format = 'csv';
} else {
    require_once $spreadsheet_path;
}

// ── Récupération des données ──────────────────────────────────────────────────
$where_soc = $fk_soc > 0 ? " AND c.fk_soc = ".(int)$fk_soc : '';

// Données carnets
$sql_carnets = "SELECT c.rowid, c.ref, c.fk_soc, c.tickets_total, c.tickets_used,
                       c.status, c.date_start, c.date_end, c.note_private,
                       (c.tickets_total - c.tickets_used) as remaining,
                       s.nom as soc_name
                FROM ".MAIN_DB_PREFIX."supportcredits_carnet c
                LEFT JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c.fk_soc
                WHERE 1=1".$where_soc."
                ORDER BY s.nom ASC, c.date_end ASC";
$r_carnets = $db->query($sql_carnets);

// Données tickets consommés
$sql_tickets = "SELECT con.rowid, con.complexity, con.tickets_cost, con.date_qualify,
                       con.client_validated, con.note,
                       t.track_id, t.subject, t.fk_statut, t.severity_code,
                       c.ref as carnet_ref, c.fk_soc,
                       s.nom as soc_name,
                       u.firstname, u.lastname
                FROM ".MAIN_DB_PREFIX."supportcredits_consumption con
                JOIN ".MAIN_DB_PREFIX."supportcredits_carnet c ON c.rowid = con.fk_carnet
                JOIN ".MAIN_DB_PREFIX."ticket t ON t.rowid = con.fk_ticket
                LEFT JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c.fk_soc
                LEFT JOIN ".MAIN_DB_PREFIX."user u ON u.rowid = con.fk_user_qualify
                WHERE 1=1".($fk_soc > 0 ? " AND c.fk_soc = ".(int)$fk_soc : '')."
                ORDER BY s.nom ASC, con.date_qualify DESC";
$r_tickets = $db->query($sql_tickets);

// Données synthèse par client
$sql_synth = "SELECT s.rowid, s.nom,
                     COUNT(c.rowid) as nb_carnets,
                     SUM(CASE WHEN c.status = ".SupportCarnet::STATUS_ACTIVE." THEN 1 ELSE 0 END) as nb_actifs,
                     SUM(c.tickets_total) as total_tickets,
                     SUM(c.tickets_used) as used_tickets,
                     SUM(CASE WHEN c.status = ".SupportCarnet::STATUS_ACTIVE."
                         THEN (c.tickets_total - c.tickets_used) ELSE 0 END) as remaining,
                     MIN(CASE WHEN c.status = ".SupportCarnet::STATUS_ACTIVE." THEN c.date_end END) as next_expiry
              FROM ".MAIN_DB_PREFIX."supportcredits_carnet c
              JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c.fk_soc
              WHERE 1=1".$where_soc."
              GROUP BY s.rowid, s.nom
              ORDER BY s.nom ASC";
$r_synth = $db->query($sql_synth);

$ticket_statuts = array(0 => 'Nouveau', 1 => 'En cours', 3 => 'Suspendu', 5 => 'Résolu', 6 => 'Clos');
$status_labels  = array(
    SupportCarnet::STATUS_DRAFT     => 'Brouillon',
    SupportCarnet::STATUS_ACTIVE    => 'Actif',
    SupportCarnet::STATUS_EXPIRED   => 'Périmé',
    SupportCarnet::STATUS_EXHAUSTED => 'Épuisé',
    SupportCarnet::STATUS_CANCELLED => 'Annulé',
);

$date_export = date('Y-m-d');

// ════════════════════════════════════════════════════════════════════════════
// CSV (fallback ou choix)
// ════════════════════════════════════════════════════════════════════════════
if ($format === 'csv') {
    $filename = 'supportcredits-export-'.$date_export.'.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="'.$filename.'"');
    header('Cache-Control: no-cache');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF)); // BOM UTF-8

    // Synthèse
    fputcsv($out, array('=== SYNTHÈSE PAR CLIENT ==='), ';');
    fputcsv($out, array('Client', 'Carnets actifs', 'Total carnets', 'Tickets total', 'Tickets utilisés', 'Tickets restants', 'Prochain expiry'), ';');
    while ($r_synth && $o = $db->fetch_object($r_synth)) {
        fputcsv($out, array(
            $o->nom, $o->nb_actifs, $o->nb_carnets,
            $o->total_tickets, $o->used_tickets, max(0,$o->remaining),
            $o->next_expiry ? date('d/m/Y', strtotime($o->next_expiry)) : '',
        ), ';');
    }
    fputcsv($out, array(), ';');

    // Carnets
    fputcsv($out, array('=== CARNETS ==='), ';');
    fputcsv($out, array('Client', 'Référence', 'Statut', 'Début', 'Fin', 'Total', 'Utilisés', 'Restants', '% utilisé', 'Note'), ';');
    while ($r_carnets && $o = $db->fetch_object($r_carnets)) {
        $pct = $o->tickets_total > 0 ? round($o->tickets_used * 100 / $o->tickets_total) : 0;
        fputcsv($out, array(
            $o->soc_name, $o->ref, $status_labels[$o->status] ?? $o->status,
            $o->date_start ? date('d/m/Y', strtotime($o->date_start)) : '',
            $o->date_end   ? date('d/m/Y', strtotime($o->date_end))   : '',
            $o->tickets_total, $o->tickets_used, max(0,$o->remaining), $pct.'%',
            $o->note_private,
        ), ';');
    }
    fputcsv($out, array(), ';');

    // Tickets
    fputcsv($out, array('=== TICKETS CONSOMMÉS ==='), ';');
    fputcsv($out, array('Client', 'Carnet', 'Ticket #', 'Sujet', 'Sévérité', 'Complexité', 'Crédits', 'Date', 'Qualifié par', 'Validé client', 'Note'), ';');
    while ($r_tickets && $o = $db->fetch_object($r_tickets)) {
        fputcsv($out, array(
            $o->soc_name, $o->carnet_ref, $o->track_id, $o->subject,
            $o->severity_code, SupportCarnet::getComplexityLabel($o->complexity),
            $o->tickets_cost,
            $o->date_qualify ? date('d/m/Y', $db->jdate($o->date_qualify)) : '',
            trim($o->firstname.' '.$o->lastname),
            $o->client_validated ? 'Oui' : 'Non',
            $o->note,
        ), ';');
    }
    fclose($out);
    $db->close();
    exit;
}

// ════════════════════════════════════════════════════════════════════════════
// XLSX / ODS via PhpSpreadsheet
// ════════════════════════════════════════════════════════════════════════════

$spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
$spreadsheet->getProperties()
    ->setCreator('inno³ SupportCredits')
    ->setTitle('Suivi carnets support — '.$date_export)
    ->setSubject('Export SupportCredits');

// Styles réutilisables
$style_header = array(
    'font'      => array('bold' => true, 'color' => array('rgb' => 'FFFFFF'), 'size' => 10, 'name' => 'Arial'),
    'fill'      => array('fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => array('rgb' => '2c3e50')),
    'alignment' => array('horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER),
    'borders'   => array('allBorders' => array('borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => array('rgb' => 'CCCCCC'))),
);
$style_title = array(
    'font'      => array('bold' => true, 'size' => 13, 'name' => 'Arial', 'color' => array('rgb' => '2c3e50')),
    'alignment' => array('horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_LEFT),
);
$style_cell = array(
    'font'    => array('size' => 9, 'name' => 'Arial'),
    'borders' => array('allBorders' => array('borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => array('rgb' => 'E0E0E0'))),
);
$style_total = array(
    'font'  => array('bold' => true, 'size' => 9, 'name' => 'Arial'),
    'fill'  => array('fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => array('rgb' => 'ECF0F1')),
    'borders' => array('allBorders' => array('borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => array('rgb' => 'CCCCCC'))),
);

$sheet_index = 0;

// ════════════════════════════════════════════════════════════════════════════
// ONGLET 1 — Synthèse clients
// ════════════════════════════════════════════════════════════════════════════
if ($inc_synthese) {
    $ws = $sheet_index === 0 ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
    $ws->setTitle('Synthèse clients');
    $sheet_index++;

    $ws->getCell('A1')->setValue('Suivi des carnets de support — inno³');
    $ws->getStyle('A1')->applyFromArray($style_title);
    $ws->getCell('A2')->setValue('Export du '.$date_export.($fk_soc ? ' — client ID '.$fk_soc : ' — tous clients'));
    $ws->getStyle('A2')->getFont()->setSize(9)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FF888888'));

    $headers = array('Client', 'Carnets actifs', 'Total carnets', 'Tickets total', 'Tickets utilisés', 'Tickets restants', '% consommé', 'Prochain expiry');
    $row = 4;
    foreach ($headers as $col => $h) {
        $cell = $ws->getCellByColumnAndRow($col + 1, $row);
        $cell->setValue($h);
    }
    $ws->getStyle('A'.$row.':H'.$row)->applyFromArray($style_header);
    $ws->getRowDimension($row)->setRowHeight(20);

    $row++;
    $total_rem = 0; $total_used_g = 0; $total_tkt = 0;
    while ($r_synth && $o = $db->fetch_object($r_synth)) {
        $rem = max(0, (int)$o->remaining);
        $total_rem   += $rem;
        $total_used_g += (int)$o->used_tickets;
        $total_tkt    += (int)$o->total_tickets;
        $pct = $o->total_tickets > 0 ? round($o->used_tickets * 100 / $o->total_tickets) : 0;

        $ws->getCellByColumnAndRow(1, $row)->setValue($o->nom);
        $ws->getCellByColumnAndRow(2, $row)->setValue((int)$o->nb_actifs);
        $ws->getCellByColumnAndRow(3, $row)->setValue((int)$o->nb_carnets);
        $ws->getCellByColumnAndRow(4, $row)->setValue((int)$o->total_tickets);
        $ws->getCellByColumnAndRow(5, $row)->setValue((int)$o->used_tickets);
        $ws->getCellByColumnAndRow(6, $row)->setValue($rem);
        $ws->getCellByColumnAndRow(7, $row)->setValue($pct/100);
        $ws->getStyleByColumnAndRow(7, $row)->getNumberFormat()->setFormatCode('0%');
        if ($o->next_expiry) {
            $ws->getCellByColumnAndRow(8, $row)->setValue(\PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(strtotime($o->next_expiry)));
            $ws->getStyleByColumnAndRow(8, $row)->getNumberFormat()->setFormatCode('DD/MM/YYYY');
        }
        $ws->getStyle('A'.$row.':H'.$row)->applyFromArray($style_cell);

        // Colorier les restants selon niveau
        $color_rem = $rem > 10 ? 'C8E6C9' : ($rem > 0 ? 'FFF9C4' : 'FFCDD2');
        $ws->getStyleByColumnAndRow(6, $row)->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB($color_rem);
        $row++;
    }

    // Total
    $ws->getCellByColumnAndRow(1, $row)->setValue('TOTAL');
    $ws->getCellByColumnAndRow(4, $row)->setValue($total_tkt);
    $ws->getCellByColumnAndRow(5, $row)->setValue($total_used_g);
    $ws->getCellByColumnAndRow(6, $row)->setValue($total_rem);
    $ws->getStyle('A'.$row.':H'.$row)->applyFromArray($style_total);

    // Largeurs
    foreach (array('A' => 30, 'B' => 14, 'C' => 14, 'D' => 14, 'E' => 16, 'F' => 16, 'G' => 12, 'H' => 16) as $col => $w) {
        $ws->getColumnDimension($col)->setWidth($w);
    }
    $ws->freezePane('A5');
}

// ════════════════════════════════════════════════════════════════════════════
// ONGLET 2 — Détail carnets
// ════════════════════════════════════════════════════════════════════════════
if ($inc_carnets) {
    $ws = $sheet_index === 0 ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
    $ws->setTitle('Carnets');
    $sheet_index++;

    $headers = array('Client', 'Référence', 'Statut', 'Début', 'Fin', 'Total', 'Utilisés', 'Restants', '% utilisé', 'Note interne');
    $row = 1;
    foreach ($headers as $col => $h) {
        $ws->getCellByColumnAndRow($col + 1, $row)->setValue($h);
    }
    $ws->getStyle('A1:J1')->applyFromArray($style_header);
    $ws->getRowDimension(1)->setRowHeight(20);

    $row = 2;
    $prev_soc = '';
    while ($r_carnets && $o = $db->fetch_object($r_carnets)) {
        // Séparateur client
        if ($o->soc_name !== $prev_soc) {
            $prev_soc = $o->soc_name;
            if ($row > 2) $row++;
            $ws->getCellByColumnAndRow(1, $row)->setValue($o->soc_name);
            $ws->getStyle('A'.$row.':J'.$row)->applyFromArray(array(
                'font' => array('bold' => true, 'size' => 9, 'name' => 'Arial'),
                'fill' => array('fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => array('rgb' => 'D5DBDB')),
            ));
            $ws->mergeCells('A'.$row.':J'.$row);
            $row++;
        }

        $pct = $o->tickets_total > 0 ? round($o->tickets_used * 100 / $o->tickets_total) : 0;
        $rem = max(0, (int)$o->remaining);

        $ws->getCellByColumnAndRow(1, $row)->setValue($o->soc_name);
        $ws->getCellByColumnAndRow(2, $row)->setValue($o->ref);
        $ws->getCellByColumnAndRow(3, $row)->setValue($status_labels[$o->status] ?? $o->status);
        if ($o->date_start) {
            $ws->getCellByColumnAndRow(4, $row)->setValue(\PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(strtotime($o->date_start)));
            $ws->getStyleByColumnAndRow(4, $row)->getNumberFormat()->setFormatCode('DD/MM/YYYY');
        }
        if ($o->date_end) {
            $ws->getCellByColumnAndRow(5, $row)->setValue(\PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(strtotime($o->date_end)));
            $ws->getStyleByColumnAndRow(5, $row)->getNumberFormat()->setFormatCode('DD/MM/YYYY');
        }
        $ws->getCellByColumnAndRow(6, $row)->setValue((int)$o->tickets_total);
        $ws->getCellByColumnAndRow(7, $row)->setValue((int)$o->tickets_used);
        $ws->getCellByColumnAndRow(8, $row)->setValue($rem);
        $ws->getCellByColumnAndRow(9, $row)->setValue($pct/100);
        $ws->getStyleByColumnAndRow(9, $row)->getNumberFormat()->setFormatCode('0%');
        $ws->getCellByColumnAndRow(10, $row)->setValue($o->note_private ?? '');
        $ws->getStyle('A'.$row.':J'.$row)->applyFromArray($style_cell);

        $color_rem = $rem > 10 ? 'C8E6C9' : ($rem > 0 ? 'FFF9C4' : 'FFCDD2');
        $ws->getStyleByColumnAndRow(8, $row)->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB($color_rem);
        $row++;
    }

    foreach (array('A' => 28, 'B' => 20, 'C' => 12, 'D' => 13, 'E' => 13, 'F' => 9, 'G' => 10, 'H' => 10, 'I' => 9, 'J' => 35) as $col => $w) {
        $ws->getColumnDimension($col)->setWidth($w);
    }
    $ws->freezePane('A2');
}

// ════════════════════════════════════════════════════════════════════════════
// ONGLET 3 — Tickets consommés
// ════════════════════════════════════════════════════════════════════════════
if ($inc_tickets) {
    $ws = $sheet_index === 0 ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
    $ws->setTitle('Tickets consommés');
    $sheet_index++;

    $headers = array('Client', 'Carnet', 'Ticket #', 'Sujet', 'Sévérité', 'Complexité', 'Crédits', 'Date', 'Qualifié par', 'Validé', 'Note');
    $row = 1;
    foreach ($headers as $col => $h) {
        $ws->getCellByColumnAndRow($col + 1, $row)->setValue($h);
    }
    $ws->getStyle('A1:K1')->applyFromArray($style_header);
    $ws->getRowDimension(1)->setRowHeight(20);

    $row = 2;
    $prev_soc = '';
    while ($r_tickets && $o = $db->fetch_object($r_tickets)) {
        if ($o->soc_name !== $prev_soc) {
            $prev_soc = $o->soc_name;
            if ($row > 2) $row++;
            $ws->getCellByColumnAndRow(1, $row)->setValue($o->soc_name);
            $ws->getStyle('A'.$row.':K'.$row)->applyFromArray(array(
                'font' => array('bold' => true, 'size' => 9, 'name' => 'Arial'),
                'fill' => array('fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => array('rgb' => 'D5DBDB')),
            ));
            $ws->mergeCells('A'.$row.':K'.$row);
            $row++;
        }

        $ws->getCellByColumnAndRow(1,  $row)->setValue($o->soc_name);
        $ws->getCellByColumnAndRow(2,  $row)->setValue($o->carnet_ref);
        $ws->getCellByColumnAndRow(3,  $row)->setValue('#'.$o->track_id);
        $ws->getCellByColumnAndRow(4,  $row)->setValue($o->subject);
        $ws->getCellByColumnAndRow(5,  $row)->setValue($o->severity_code ?? '');
        $ws->getCellByColumnAndRow(6,  $row)->setValue(SupportCarnet::getComplexityLabel($o->complexity));
        $ws->getCellByColumnAndRow(7,  $row)->setValue((int)$o->tickets_cost);
        if ($o->date_qualify) {
            $ws->getCellByColumnAndRow(8, $row)->setValue(\PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel($db->jdate($o->date_qualify)));
            $ws->getStyleByColumnAndRow(8, $row)->getNumberFormat()->setFormatCode('DD/MM/YYYY');
        }
        $ws->getCellByColumnAndRow(9,  $row)->setValue(trim($o->firstname.' '.$o->lastname));
        $ws->getCellByColumnAndRow(10, $row)->setValue($o->client_validated ? 'Oui' : 'Non');
        $ws->getCellByColumnAndRow(11, $row)->setValue($o->note ?? '');
        $ws->getStyle('A'.$row.':K'.$row)->applyFromArray($style_cell);

        // Colorier la colonne complexité
        $complex_colors = array('simple' => 'C8E6C9', 'medium' => 'FFF9C4', 'complex' => 'FFCDD2');
        $c_color = $complex_colors[$o->complexity] ?? 'FFFFFF';
        $ws->getStyleByColumnAndRow(6, $row)->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB($c_color);
        $row++;
    }

    foreach (array('A' => 25, 'B' => 20, 'C' => 10, 'D' => 40, 'E' => 12, 'F' => 12, 'G' => 9, 'H' => 13, 'I' => 20, 'J' => 8, 'K' => 30) as $col => $w) {
        $ws->getColumnDimension($col)->setWidth($w);
    }
    $ws->freezePane('A2');
}

// ── Envoi du fichier ──────────────────────────────────────────────────────────
$filename = 'supportcredits-export-'.$date_export.'.'.($format === 'ods' ? 'ods' : 'xlsx');

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
if ($format === 'ods') header('Content-Type: application/vnd.oasis.opendocument.spreadsheet');
header('Content-Disposition: attachment; filename="'.$filename.'"');
header('Cache-Control: max-age=0');

$writer = $format === 'ods' ? new \PhpOffice\PhpSpreadsheet\Writer\Ods($spreadsheet) : new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
$writer->save('php://output');

$db->close();
exit;
