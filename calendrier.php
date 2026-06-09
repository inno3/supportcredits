<?php
/**
 * SupportCredits — Calendrier des expirations de carnets
 *
 * Vue mensuelle affichant les carnets qui expirent sur la période.
 * Permet d'anticiper les renouvellements.
 *
 * URL : /custom/supportcredits/calendrier.php
 *       /custom/supportcredits/calendrier.php?year=2026&month=3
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
$year  = (int)(GETPOST('year',  'int') ?: date('Y'));
$month = (int)(GETPOST('month', 'int') ?: date('m'));
if ($month < 1)  { $month = 12; $year--; }
if ($month > 12) { $month =  1; $year++; }

$month_names = array(
    1=>'Janvier', 2=>'Février',  3=>'Mars',      4=>'Avril',
    5=>'Mai',     6=>'Juin',     7=>'Juillet',   8=>'Août',
    9=>'Septembre',10=>'Octobre',11=>'Novembre', 12=>'Décembre'
);
$month_label = $month_names[$month].' '.$year;

// Mois précédent et suivant pour la navigation
$prev_m = $month - 1; $prev_y = $year;
if ($prev_m < 1) { $prev_m = 12; $prev_y--; }
$next_m = $month + 1; $next_y = $year;
if ($next_m > 12) { $next_m = 1; $next_y++; }

$date_start = sprintf('%04d-%02d-01', $year, $month);
$date_end   = date('Y-m-t', mktime(0, 0, 0, $month, 1, $year));
$today      = date('Y-m-d');
$days_in_month = (int)date('t', mktime(0, 0, 0, $month, 1, $year));

// ── Requête : carnets actifs ou périmés ce mois ───────────────────────────────
// On récupère tous les carnets dont la date_end est dans le mois affiché
$sql = "SELECT c.rowid, c.ref, c.tickets_total, c.tickets_used, c.status,
               c.date_start, c.date_end,
               s.rowid as fk_soc, s.nom as soc_name,
               DATEDIFF(c.date_end, CURDATE()) as days_left,
               (c.tickets_total - c.tickets_used) as remaining,
               DAY(c.date_end) as exp_day
        FROM ".MAIN_DB_PREFIX."supportcredits_carnet c
        JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c.fk_soc
        WHERE c.date_end BETWEEN '".$db->escape($date_start)."' AND '".$db->escape($date_end)."'
          AND c.status IN (".SupportCarnet::STATUS_ACTIVE.",".SupportCarnet::STATUS_EXPIRED.",".SupportCarnet::STATUS_EXHAUSTED.")
        ORDER BY c.date_end ASC, s.nom ASC";

$resql = sc_query($db, $sql, 'calendrier/query');

// Indexer les carnets par jour d'expiration
$by_day = array();
$all_carnets = array();
while ($obj = $db->fetch_object($resql)) {
    $day = (int)$obj->exp_day;
    if (!isset($by_day[$day])) $by_day[$day] = array();
    $by_day[$day][] = $obj;
    $all_carnets[]  = $obj;
}

// ── Statistiques du mois ──────────────────────────────────────────────────────
$nb_expirant  = 0; // carnets actifs qui expirent ce mois
$nb_expires   = 0; // carnets déjà expirés ce mois
$tickets_perdus = 0; // tickets perdus dans les carnets expirés
foreach ($all_carnets as $obj) {
    if ($obj->status == SupportCarnet::STATUS_ACTIVE) {
        $nb_expirant++;
    } elseif (in_array($obj->status, array(SupportCarnet::STATUS_EXPIRED, SupportCarnet::STATUS_EXHAUSTED))) {
        $nb_expires++;
        if ($obj->status == SupportCarnet::STATUS_EXPIRED) {
            $tickets_perdus += max(0, (int)$obj->remaining);
        }
    }
}

// ── En-tête ───────────────────────────────────────────────────────────────────
llxHeader('', 'Calendrier des expirations — '.$month_label, '');
print load_fiche_titre('Calendrier des expirations &mdash; '.$month_label, '', 'ticket');

// ── Navigation mois ───────────────────────────────────────────────────────────
$base_url = dol_buildpath('/supportcredits/calendrier.php', 1);
print '<div style="display:flex;align-items:center;gap:12px;margin-bottom:20px">';
print '<a href="'.dol_escape_htmltag($base_url.'?year='.$prev_y.'&month='.$prev_m).'" class="butAction" style="padding:5px 14px">&larr; '.$month_names[$prev_m].'</a>';
print '<strong style="font-size:1.1em">'.$month_label.'</strong>';
print '<a href="'.dol_escape_htmltag($base_url.'?year='.$next_y.'&month='.$next_m).'" class="butAction" style="padding:5px 14px">'.$month_names[$next_m].' &rarr;</a>';
print '<a href="'.dol_escape_htmltag($base_url).'" class="butActionSmall" style="margin-left:8px">Mois courant</a>';
print '</div>';

// ── KPIs du mois ─────────────────────────────────────────────────────────────
print '<div style="display:flex;gap:16px;flex-wrap:wrap;margin-bottom:24px">';

$bg_e = $nb_expirant > 0 ? '#fff3cd' : '#d4edda';
$cl_e = $nb_expirant > 0 ? '#856404' : '#155724';
print '<div style="background:'.$bg_e.';border-radius:8px;padding:12px 20px;text-align:center;min-width:140px">';
print '<div style="font-size:1.8em;font-weight:bold;color:'.$cl_e.'">'.$nb_expirant.'</div>';
print '<div style="font-size:.85em;color:'.$cl_e.'">carnet(s) expirant<br>ce mois</div>';
print '</div>';

if ($nb_expires > 0) {
    print '<div style="background:#f8d7da;border-radius:8px;padding:12px 20px;text-align:center;min-width:140px">';
    print '<div style="font-size:1.8em;font-weight:bold;color:#721c24">'.$nb_expires.'</div>';
    print '<div style="font-size:.85em;color:#721c24">déjà expirés/<br>épuisés</div>';
    print '</div>';
}

if ($tickets_perdus > 0) {
    print '<div style="background:#f8d7da;border-radius:8px;padding:12px 20px;text-align:center;min-width:140px">';
    print '<div style="font-size:1.8em;font-weight:bold;color:#721c24">'.$tickets_perdus.'</div>';
    print '<div style="font-size:.85em;color:#721c24">ticket(s) perdus<br>(carnets expirés)</div>';
    print '</div>';
}

if (empty($all_carnets)) {
    print '<div style="background:#d4edda;border-radius:8px;padding:12px 20px;text-align:center;min-width:200px">';
    print '<div style="font-size:1.1em;color:#155724"><span class="fas fa-check"></span> Aucune expiration ce mois</div>';
    print '</div>';
}

print '</div>';

// ── Grille calendrier ─────────────────────────────────────────────────────────
if (!empty($all_carnets)) {
    // Jour de la semaine du 1er du mois (0=lundi, 6=dimanche)
    $first_dow = (int)date('N', mktime(0, 0, 0, $month, 1, $year)) - 1; // 0=lun
    $day_names = array('Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam', 'Dim');

    print '<div style="overflow-x:auto">';
    print '<table style="width:100%;border-collapse:collapse;table-layout:fixed">';

    // En-têtes jours de la semaine
    print '<tr>';
    foreach ($day_names as $idx => $dn) {
        $is_we = $idx >= 5;
        print '<th style="background:'.($is_we ? '#f8f9fa' : '#2c3e50').';color:'.($is_we ? '#666' : 'white')
            . ';padding:8px;text-align:center;font-size:.85em;width:14.28%">'.$dn.'</th>';
    }
    print '</tr>';

    $day = 1;
    $cell = 0;
    print '<tr>';

    // Cellules vides avant le 1er
    for ($c = 0; $c < $first_dow; $c++) {
        print '<td style="background:#fafafa;border:1px solid #eee;height:90px"></td>';
        $cell++;
    }

    while ($day <= $days_in_month) {
        if ($cell > 0 && $cell % 7 === 0) {
            print '</tr><tr>';
        }

        $is_today   = ($today === sprintf('%04d-%02d-%02d', $year, $month, $day));
        $is_weekend = (($first_dow + $day - 1) % 7) >= 5;
        $has_exp    = isset($by_day[$day]);

        $cell_bg = $is_today   ? '#e8f4fd'
                 : ($is_weekend ? '#fafafa'
                 : ($has_exp    ? '#fffbf0' : 'white'));
        $border  = $is_today ? '2px solid #3498db' : '1px solid #eee';

        print '<td style="background:'.$cell_bg.';border:'.$border.';vertical-align:top;padding:6px;height:90px">';
        print '<div style="font-weight:'.($is_today ? 'bold' : 'normal').';color:'.($is_today ? '#3498db' : '#555')
            . ';font-size:.9em;margin-bottom:4px">'.$day.'</div>';

        if ($has_exp) {
            foreach ($by_day[$day] as $obj) {
                $rem  = max(0, (int)$obj->remaining);
                $is_active = ($obj->status == SupportCarnet::STATUS_ACTIVE);
                $is_past   = ($today > sprintf('%04d-%02d-%02d', $year, $month, $day));

                if ($is_active) {
                    $tag_bg  = '#fff3cd';
                    $tag_clr = '#856404';
                    $tag_bdr = '#ffc107';
                } else {
                    $tag_bg  = '#f8d7da';
                    $tag_clr = '#721c24';
                    $tag_bdr = '#f5c6cb';
                }

                $url_client = dol_buildpath('/supportcredits/client_view.php', 1).'?socid='.(int)$obj->fk_soc.'&tab=carnets';
                $url_carnet = dol_buildpath('/supportcredits/card.php', 1).'?id='.(int)$obj->rowid;

                print '<div style="background:'.$tag_bg.';border:1px solid '.$tag_bdr.';border-radius:3px;padding:3px 5px;margin-bottom:3px;font-size:.75em">';
                print '<div style="font-weight:bold;color:'.$tag_clr.'">';
                print '<a href="'.dol_escape_htmltag($url_client).'" style="color:'.$tag_clr.';text-decoration:none">'.dol_escape_htmltag($obj->soc_name).'</a>';
                print '</div>';
                print '<div style="color:'.$tag_clr.'">';
                print '<a href="'.dol_escape_htmltag($url_carnet).'" style="color:'.$tag_clr.';text-decoration:none">'.dol_escape_htmltag($obj->ref).'</a>';
                print ' &mdash; '.$rem.' tk';
                if ($is_active) print ' <span style="font-size:.85em">(actif)</span>';
                print '</div>';
                print '</div>';
            }
        }

        print '</td>';
        $cell++;
        $day++;
    }

    // Cellules vides après le dernier jour
    $remaining_cells = (7 - ($cell % 7)) % 7;
    for ($c = 0; $c < $remaining_cells; $c++) {
        print '<td style="background:#fafafa;border:1px solid #eee;height:90px"></td>';
    }

    print '</tr>';
    print '</table>';
    print '</div>';

    // ── Liste récapitulative ──────────────────────────────────────────────────
    print '<h4 style="margin:28px 0 10px;color:#555">Récapitulatif — '.$month_label.'</h4>';
    print '<table class="tagtable nobottomiftotal liste">';
    print '<tr class="liste_titre">';
    print '<th>Client</th><th>Carnet</th><th>Expire le</th>';
    print '<th class="center">Restants</th><th>Progression</th><th>Statut</th><th></th>';
    print '</tr>';

    foreach ($all_carnets as $obj) {
        $rem = max(0, (int)$obj->remaining);
        $pct = $obj->tickets_total > 0 ? round(($obj->tickets_total - $rem) * 100 / $obj->tickets_total) : 0;
        $bar = $pct < 75 ? '#27ae60' : ($pct < 90 ? '#e67e22' : '#e74c3c');
        $c_obj = new SupportCarnet($db);
        $c_obj->status = $obj->status;

        $exp_date  = dol_print_date(dol_stringtotime($obj->date_end), 'day');
        $days_left = (int)$obj->days_left;
        $exp_style = '';
        if ($days_left < 0) $exp_style = 'color:#e74c3c';
        elseif ($days_left <= 30) $exp_style = 'color:#e74c3c;font-weight:bold';
        elseif ($days_left <= 60) $exp_style = 'color:#e67e22';

        print '<tr class="oddeven">';
        print '<td><a href="'.dol_buildpath('/supportcredits/client_view.php', 1).'?socid='.(int)$obj->fk_soc.'&tab=carnets">'
            . dol_escape_htmltag($obj->soc_name).'</a></td>';
        print '<td><a href="'.dol_buildpath('/supportcredits/card.php', 1).'?id='.(int)$obj->rowid.'">'
            . dol_escape_htmltag($obj->ref).'</a></td>';
        print '<td style="'.$exp_style.'">'.$exp_date;
        if ($days_left >= 0 && $days_left <= 60) print ' <small>('.$days_left.'j)</small>';
        elseif ($days_left < 0) print ' <small><em>expiré</em></small>';
        print '</td>';
        $rem_clr = $rem > 5 ? '#27ae60' : ($rem > 0 ? '#e67e22' : '#e74c3c');
        print '<td class="center"><strong style="color:'.$rem_clr.'">'.$rem.'</strong></td>';
        print '<td style="min-width:100px">';
        print '<div style="background:#eee;border-radius:3px;height:8px">';
        print '<div style="background:'.$bar.';width:'.$pct.'%;height:8px;border-radius:3px"></div></div>';
        print '<small style="color:#888">'.$pct.'%</small>';
        print '</td>';
        print '<td>'.$c_obj->getLibStatut(1).'</td>';
        print '<td style="white-space:nowrap">';
        if ($obj->status == SupportCarnet::STATUS_ACTIVE) {
            print '<a href="'.dol_buildpath('/supportcredits/card.php', 1).'?action=create&socid='.(int)$obj->fk_soc
                . '" class="butActionSmall">+ Renouveler</a>';
        }
        print '</td>';
        print '</tr>';
    }
    print '</table>';

} else {
    // Aucune expiration ce mois
    print '<div style="text-align:center;padding:40px;background:#f8f9fa;border-radius:8px;color:#7f8c8d">';
    print '<div style="font-size:2em;margin-bottom:12px"><span class="fas fa-check"></span></div>';
    print 'Aucun carnet n\'expire en '.$month_label.'.';
    print '</div>';
}

llxFooter();
$db->close();
