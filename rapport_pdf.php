<?php
/**
 * SupportCredits — Version imprimable du relevé mensuel (PDF/Print)
 *
 * Génère un document HTML standalone optimisé pour l'impression et
 * l'enregistrement en PDF via le navigateur (Ctrl+P / Enregistrer en PDF).
 *
 * Accessible depuis rapport_mensuel.php via le bouton "Télécharger en PDF".
 *
 * URL : /custom/supportcredits/rapport_pdf.php?socid=42&year=2026&month=1
 *
 * Authentification Dolibarr requise (pas de NOLOGIN).
 * Le document généré peut ensuite être envoyé manuellement au client.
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
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

// ── Contrôle d'accès ──────────────────────────────────────────────────────────
if (!$user->hasRight('supportcredits', 'read')) {
    http_response_code(403);
    die('Accès refusé.');
}

// ── Paramètres ────────────────────────────────────────────────────────────────
$socid = (int)GETPOST('socid', 'int');
$year  = (int)(GETPOST('year',  'int') ?: date('Y'));
$month = (int)(GETPOST('month', 'int') ?: date('m'));
if ($month < 1)  { $month = 12; $year--; }
if ($month > 12) { $month =  1; $year++; }

if (!$socid) {
    header('Location: '.dol_buildpath('/supportcredits/client_view.php', 1));
    exit;
}

// ── Chargement données ────────────────────────────────────────────────────────
$soc = new Societe($db);
if ($soc->fetch($socid) <= 0 || !$soc->id) {
    http_response_code(404);
    die('Client introuvable.');
}

$month_names = array(
    1=>'Janvier', 2=>'Février',  3=>'Mars',      4=>'Avril',
    5=>'Mai',     6=>'Juin',     7=>'Juillet',   8=>'Août',
    9=>'Septembre',10=>'Octobre',11=>'Novembre', 12=>'Décembre'
);
$month_label = $month_names[$month].' '.$year;
$date_start  = sprintf('%04d-%02d-01', $year, $month);
$date_end    = date('Y-m-t', mktime(0, 0, 0, $month, 1, $year));
$generated   = dol_print_date(dol_now(), 'daytext');

// Consommations du mois (filtre date de qualification — référence facturation)
$sql = "SELECT con.rowid, con.fk_ticket, con.tickets_cost, con.complexity,
               con.date_qualify, con.client_validated,
               t.track_id, t.subject,
               c.ref as carnet_ref
        FROM ".MAIN_DB_PREFIX."supportcredits_consumption con
        JOIN ".MAIN_DB_PREFIX."supportcredits_carnet c ON c.rowid = con.fk_carnet
        JOIN ".MAIN_DB_PREFIX."ticket t ON t.rowid = con.fk_ticket
        WHERE c.fk_soc = ".(int)$socid."
          AND DATE(con.date_qualify) BETWEEN '".$db->escape($date_start)."' AND '".$db->escape($date_end)."'
        ORDER BY con.date_qualify ASC";

$resql      = $db->query($sql);
$rows       = array();
$total_cost = 0;
$nb_simple  = 0;
$nb_medium  = 0;
$nb_complex = 0;

if ($resql) {
    while ($o = $db->fetch_object($resql)) {
        $rows[] = $o;
        $total_cost += (int)$o->tickets_cost;
        if ($o->complexity === 'simple')  $nb_simple++;
        elseif ($o->complexity === 'medium')  $nb_medium++;
        elseif ($o->complexity === 'complex') $nb_complex++;
    }
}

// Solde carnets actifs du client
$summary = SupportCarnet::getSummaryForSoc($db, $socid);
$rem     = $summary ? max(0, (int)$summary->remaining_all) : 0;
$total   = $summary ? (int)$summary->total_all : 0;
$nb_actifs = $summary ? (int)$summary->nb_carnets : 0;

// Carnets actifs (pour le récapitulatif en bas)
$sql_carnets = "SELECT c.ref, c.tickets_total, c.tickets_used, c.date_end,
                       (c.tickets_total - c.tickets_used) as remaining,
                       DATEDIFF(c.date_end, CURDATE()) as days_left
                FROM ".MAIN_DB_PREFIX."supportcredits_carnet c
                WHERE c.fk_soc = ".(int)$socid."
                  AND c.status = ".SupportCarnet::STATUS_ACTIVE."
                ORDER BY c.date_end ASC";
$rc_carnets = $db->query($sql_carnets);
$carnets    = array();
if ($rc_carnets) {
    while ($cc = $db->fetch_object($rc_carnets)) {
        $carnets[] = $cc;
    }
}

// ── Génération du document HTML ───────────────────────────────────────────────
// Ce document est autonome : pas de dépendance Dolibarr après ce point.
// La page est conçue pour @media print (CSS intégré).
// Pas d'appel à llxHeader() — on génère le HTML complet nous-mêmes.

$nom_client = htmlspecialchars($soc->nom, ENT_QUOTES);
$complexity_labels = array('simple' => 'Simple', 'medium' => 'Moyen', 'complex' => 'Complexe');

// Construire les lignes du tableau
$rows_html = '';
foreach ($rows as $o) {
    $date_str = dol_print_date($db->jdate($o->date_qualify), 'daytext');
    $cplx     = isset($complexity_labels[$o->complexity]) ? $complexity_labels[$o->complexity] : htmlspecialchars((string)$o->complexity, ENT_QUOTES);
    $cplx_clr = $o->complexity === 'complex' ? '#c0392b' : ($o->complexity === 'medium' ? '#e67e22' : '#27ae60');
    $validated = $o->client_validated ? '✓' : '';
    $rows_html .= '<tr>'
        . '<td>'.htmlspecialchars((string)$date_str, ENT_QUOTES).'</td>'
        . '<td><code>'.htmlspecialchars((string)$o->track_id, ENT_QUOTES).'</code></td>'
        . '<td class="subject">'.htmlspecialchars((string)$o->subject, ENT_QUOTES).'</td>'
        . '<td class="center" style="color:'.$cplx_clr.'">'.$cplx.'</td>'
        . '<td class="center cost">-'.(int)$o->tickets_cost.'</td>'
        . '<td class="center">'.htmlspecialchars((string)$o->carnet_ref, ENT_QUOTES).'</td>'
        . '</tr>';
}

// Récapitulatif carnets actifs
$carnets_html = '';
foreach ($carnets as $cc) {
    $pct = $cc->tickets_total > 0 ? round(($cc->tickets_total - $cc->remaining) * 100 / $cc->tickets_total) : 0;
    $exp_clr = $cc->days_left <= 30 ? '#c0392b' : ($cc->days_left <= 60 ? '#e67e22' : '#2c3e50');
    $rem_clr = $cc->remaining > 5 ? '#27ae60' : ($cc->remaining > 0 ? '#e67e22' : '#c0392b');
    $exp_date = dol_print_date(dol_stringtotime($cc->date_end), 'daytext');
    $carnets_html .= '<tr>'
        . '<td><strong>'.htmlspecialchars((string)$cc->ref, ENT_QUOTES).'</strong></td>'
        . '<td class="center">'.(int)$cc->tickets_total.'</td>'
        . '<td class="center" style="color:'.$rem_clr.';font-weight:bold">'.(int)$cc->remaining.'</td>'
        . '<td class="center">'.$pct.'%</td>'
        . '<td class="center" style="color:'.$exp_clr.'">'.$exp_date.($cc->days_left >= 0 && $cc->days_left <= 60 ? ' ('.(int)$cc->days_left.'j)' : '').'</td>'
        . '</tr>';
}

header('Content-Type: text/html; charset=UTF-8');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Relevé support <?php echo $nom_client; ?> — <?php echo htmlspecialchars($month_label, ENT_QUOTES); ?></title>
    <style>
        /* ── Styles généraux ───────────────────────────────────────────── */
        *, *::before, *::after { box-sizing: border-box; }
        body {
            font-family: 'Helvetica Neue', Arial, sans-serif;
            font-size: 11pt;
            color: #2c3e50;
            background: #f0f0f0;
            margin: 0;
            padding: 20px;
        }
        .page {
            background: white;
            max-width: 820px;
            margin: 0 auto;
            padding: 40px 48px;
            box-shadow: 0 2px 20px rgba(0,0,0,0.12);
        }

        /* ── Entête document ───────────────────────────────────────────── */
        .doc-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            border-bottom: 3px solid #2c3e50;
            padding-bottom: 16px;
            margin-bottom: 24px;
        }
        .doc-header .brand { font-size: 18pt; font-weight: bold; color: #2c3e50; }
        .doc-header .brand span { color: #3498db; }
        .doc-header .meta { text-align: right; font-size: 9pt; color: #7f8c8d; }

        h1 { font-size: 14pt; color: #2c3e50; margin: 0 0 4px; }
        h2 { font-size: 11pt; color: #555; margin: 24px 0 10px; border-bottom: 1px solid #eee; padding-bottom: 4px; }

        .client-block {
            background: #f8f9fa;
            border-left: 4px solid #3498db;
            padding: 10px 16px;
            margin-bottom: 20px;
            border-radius: 0 4px 4px 0;
        }
        .client-block .client-name { font-size: 13pt; font-weight: bold; }
        .client-block .period { font-size: 9pt; color: #7f8c8d; margin-top: 2px; }

        /* ── KPIs ──────────────────────────────────────────────────────── */
        .kpis {
            display: flex;
            gap: 12px;
            margin-bottom: 24px;
        }
        .kpi {
            flex: 1;
            border: 1px solid #e0e0e0;
            border-radius: 6px;
            padding: 12px 14px;
            text-align: center;
        }
        .kpi .val { font-size: 20pt; font-weight: bold; }
        .kpi .lbl { font-size: 8pt; color: #7f8c8d; margin-top: 2px; }

        /* ── Tableau consommations ─────────────────────────────────────── */
        table { width: 100%; border-collapse: collapse; margin-bottom: 16px; font-size: 9pt; }
        thead tr { background: #2c3e50; color: white; }
        thead th { padding: 7px 10px; text-align: left; font-weight: 600; }
        tbody tr:nth-child(even) { background: #f8f9fa; }
        tbody td { padding: 6px 10px; border-bottom: 1px solid #eee; vertical-align: top; }
        .center { text-align: center; }
        .subject { max-width: 220px; }
        .cost { font-weight: bold; color: #e67e22; }

        tfoot tr { background: #f0f0f0; font-weight: bold; }
        tfoot td { padding: 7px 10px; border-top: 2px solid #dee2e6; }

        /* ── Récap carnets ─────────────────────────────────────────────── */
        .carnets-table thead tr { background: #27ae60; }

        /* ── Note de complexité ────────────────────────────────────────── */
        .complexity-note {
            font-size: 8pt;
            color: #7f8c8d;
            margin-bottom: 24px;
            background: #f8f9fa;
            padding: 8px 12px;
            border-radius: 4px;
        }
        .complexity-note span { margin-right: 16px; }

        /* ── Pied de page ──────────────────────────────────────────────── */
        .doc-footer {
            margin-top: 32px;
            padding-top: 12px;
            border-top: 1px solid #eee;
            font-size: 8pt;
            color: #aaa;
            display: flex;
            justify-content: space-between;
        }

        /* ── Bouton impression (masqué à l'impression) ─────────────────── */
        .print-bar {
            text-align: center;
            margin-bottom: 20px;
        }
        .btn-print {
            background: #2c3e50;
            color: white;
            border: none;
            padding: 10px 24px;
            border-radius: 4px;
            font-size: 10pt;
            cursor: pointer;
            margin-right: 8px;
        }
        .btn-back {
            background: #7f8c8d;
            color: white;
            border: none;
            padding: 10px 18px;
            border-radius: 4px;
            font-size: 10pt;
            cursor: pointer;
            text-decoration: none;
        }
        .btn-print:hover { background: #1a252f; }

        /* ── Media print ───────────────────────────────────────────────── */
        @media print {
            body { background: white; padding: 0; }
            .page { box-shadow: none; padding: 20px; max-width: 100%; }
            .print-bar { display: none !important; }
            table { font-size: 8.5pt; }
            thead tr { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .kpi { border: 1px solid #ccc; }
            @page { margin: 1.5cm; }
        }
    </style>
    <script src="<?php echo dol_buildpath('/supportcredits/js/supportcredits.js', 1); ?>"></script>
</head>
<body>

<div class="print-bar">
    <button class="btn-print" data-action="print"><span class="fas fa-print pictofixedwidth"></span> Imprimer / Enregistrer en PDF</button>
    <a class="btn-back" href="<?php echo dol_buildpath('/supportcredits/rapport_mensuel.php', 1).'?socid='.(int)$socid.'&year='.$year.'&month='.$month; ?>">← Retour</a>
</div>

<div class="page">

    <!-- Entête -->
    <div class="doc-header">
        <div>
            <div class="brand">inno<span>³</span></div>
            <div style="font-size:9pt;color:#7f8c8d;margin-top:4px">Solutions open source &amp; communs numériques</div>
        </div>
        <div class="meta">
            <div><strong>Relevé d'activité support</strong></div>
            <div><?php echo htmlspecialchars($month_label, ENT_QUOTES); ?></div>
            <div style="margin-top:6px">Généré le <?php echo $generated; ?></div>
        </div>
    </div>

    <!-- Client + période -->
    <div class="client-block">
        <div class="client-name"><?php echo $nom_client; ?></div>
        <div class="period">Période : <?php echo htmlspecialchars($month_label, ENT_QUOTES); ?> &nbsp;|&nbsp; Filtre : date de qualification</div>
    </div>

    <!-- KPIs -->
    <div class="kpis">
        <div class="kpi">
            <div class="val" style="color:<?php echo $total_cost > 0 ? '#e67e22' : '#27ae60'; ?>"><?php echo $total_cost; ?></div>
            <div class="lbl">crédits consommés<br>ce mois</div>
        </div>
        <div class="kpi">
            <div class="val"><?php echo count($rows); ?></div>
            <div class="lbl">tickets traités</div>
        </div>
        <div class="kpi">
            <div class="val" style="color:<?php echo $rem > 5 ? '#27ae60' : ($rem > 0 ? '#e67e22' : '#c0392b'); ?>"><?php echo $rem; ?></div>
            <div class="lbl">crédits restants<br>(solde actuel)</div>
        </div>
        <div class="kpi">
            <div class="val"><?php echo $nb_actifs; ?></div>
            <div class="lbl">carnet(s) actif(s)</div>
        </div>
    </div>

<?php if (empty($rows)): ?>
    <p style="color:#7f8c8d;font-style:italic;text-align:center;padding:24px">
        Aucune consommation qualifiée en <?php echo htmlspecialchars($month_label, ENT_QUOTES); ?>.
    </p>
<?php else: ?>

    <!-- Tableau consommations -->
    <h2>Détail des consommations</h2>
    <table>
        <thead>
            <tr>
                <th>Date qualif.</th>
                <th>Réf. ticket</th>
                <th>Sujet</th>
                <th class="center">Complexité</th>
                <th class="center">Coût</th>
                <th class="center">Carnet</th>
            </tr>
        </thead>
        <tbody>
            <?php echo $rows_html; ?>
        </tbody>
        <tfoot>
            <tr>
                <td colspan="4" style="text-align:right">Total <?php echo htmlspecialchars($month_label, ENT_QUOTES); ?></td>
                <td class="center" style="color:#e67e22">-<?php echo $total_cost; ?></td>
                <td></td>
            </tr>
        </tfoot>
    </table>

    <!-- Note complexité -->
    <div class="complexity-note">
        <span style="color:#27ae60">■ Simple : 1 crédit</span>
        <span style="color:#e67e22">■ Moyen : 3 crédits</span>
        <span style="color:#c0392b">■ Complexe : 5 crédits</span>
    </div>

<?php endif; ?>

<?php if (!empty($carnets)): ?>
    <!-- Récapitulatif carnets actifs -->
    <h2>État des carnets actifs</h2>
    <table class="carnets-table">
        <thead>
            <tr>
                <th>Référence</th>
                <th class="center">Total</th>
                <th class="center">Restants</th>
                <th class="center">Consommé</th>
                <th class="center">Expiration</th>
            </tr>
        </thead>
        <tbody>
            <?php echo $carnets_html; ?>
        </tbody>
    </table>
<?php endif; ?>

    <!-- Pied de page -->
    <div class="doc-footer">
        <span>inno³ &mdash; Solutions open source &amp; communs numériques</span>
        <span><?php echo $nom_client; ?> &mdash; <?php echo htmlspecialchars($month_label, ENT_QUOTES); ?></span>
    </div>

</div><!-- .page -->

</body>
</html>
<?php
$db->close();
