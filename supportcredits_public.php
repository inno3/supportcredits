<?php
/**
 * SupportCredits — Portail client public (lecture seule)
 *
 * Page accessible sans connexion Dolibarr via un lien sécurisé par token.
 * Affiche le solde des carnets de support, les carnets actifs, et les
 * consommations récentes pour un tiers donné.
 *
 * URL : supportcredits_public.php?socid=XX&token=sha256hash
 *
 * @package SupportCredits
 * @author  inno³
 * @version 1.8.0
 */

define('NOLOGIN', 1);
define('NOCSRFCHECK', 1);
define('NOBROWSERNOTIF', 1);
define('NOIPCHECK', 1);

// Dolibarr bootstrap loader (compatible Cloudron / non-standard installs)
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
    $res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
    $i--;
    $j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
    $res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
    $res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
    $res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
    $res = @include "../../../main.inc.php";
}
if (!$res) {
    die("Include of main fails");
}

dol_include_once('/supportcredits/class/supportcarnet.class.php');
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php'; // dol_stringtotime() n'est pas chargé par défaut sur les pages NOLOGIN

$langs->loadLangs(array('supportcredits@supportcredits', 'main', 'projects', 'ticket', 'companies'));

// ── Parameters ──────────────────────────────────────────────────────────
$socid = GETPOST('socid', 'int');
$token = GETPOST('token', 'alphanohtml');

// ── Rate limiting (simple session-based) ────────────────────────────────
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$rate_key = 'sc_public_hits';
$rate_window = 60; // seconds
$rate_limit = 30;  // max requests per window
if (!isset($_SESSION[$rate_key])) {
    $_SESSION[$rate_key] = array('count' => 0, 'start' => time());
}
if (time() - $_SESSION[$rate_key]['start'] > $rate_window) {
    $_SESSION[$rate_key] = array('count' => 0, 'start' => time());
}
$_SESSION[$rate_key]['count']++;
$rateLimited = ($_SESSION[$rate_key]['count'] > $rate_limit);

// ── Feature toggle check ────────────────────────────────────────────────
$portalEnabled = getDolGlobalString('SUPPORTCREDITS_PUBLIC_PORTAL_ENABLED', '1');

// ── Access control ──────────────────────────────────────────────────────
$accessOk = false;
$soc = null;

if (!$rateLimited && $portalEnabled && !empty($socid) && !empty($token)) {
    $expectedToken = hash('sha256', $socid . getDolGlobalString('MAIN_SECURITY_HASH') . 'supportcredits');
    if (hash_equals($expectedToken, $token)) {
        $soc = new Societe($db);
        if ($soc->fetch($socid) > 0) {
            $accessOk = true;
        }
    }
}

// ── Data loading (only if access OK) ────────────────────────────────────
$carnets = array();
$total_remaining = 0;
$nb_actifs = 0;
$next_expiry = null;
$next_expiry_days = null;

if ($accessOk) {
    $sql = "SELECT c.rowid, c.ref, c.tickets_total, c.tickets_used, c.status,
                   c.date_start, c.date_end,
                   DATEDIFF(c.date_end, CURDATE()) as days_left
            FROM ".MAIN_DB_PREFIX."supportcredits_carnet c
            WHERE c.fk_soc = ".(int)$socid."
            AND c.status IN (".SupportCarnet::STATUS_ACTIVE.", ".SupportCarnet::STATUS_EXHAUSTED.", ".SupportCarnet::STATUS_EXPIRED.")
            ORDER BY c.status ASC, c.date_end ASC";
    $resql = $db->query($sql);
    if ($resql) {
        while ($obj = $db->fetch_object($resql)) {
            $carnets[] = $obj;
            if ($obj->status == SupportCarnet::STATUS_ACTIVE) {
                $rem = max(0, $obj->tickets_total - $obj->tickets_used);
                $total_remaining += $rem;
                $nb_actifs++;
                if ($next_expiry === null || $obj->date_end < $next_expiry) {
                    $next_expiry = $obj->date_end;
                    $next_expiry_days = (int)$obj->days_left;
                }
            }
        }
    }

    // ===== Fusion portail unique : alerte + tickets + données commerciales =====

    // Alerte "carnet bientôt fini" — réutilise les seuils du système d'alerte e-mail.
    $alert_threshold = getDolGlobalInt('SUPPORTCREDITS_ALERT_THRESHOLD', 20);
    $alert_exp_days  = getDolGlobalInt('SUPPORTCREDITS_ALERT_EXPIRY_DAYS', 60);
    $portal_alert = null; // 'empty' | 'low' | 'expiry' | 'both'
    if ($nb_actifs <= 0 || $total_remaining <= 0) {
        $portal_alert = 'empty';
    } else {
        $low = ($total_remaining <= $alert_threshold);
        $exp = ($next_expiry_days !== null && $next_expiry_days >= 0 && $next_expiry_days <= $alert_exp_days);
        if ($low && $exp)      $portal_alert = 'both';
        elseif ($low)          $portal_alert = 'low';
        elseif ($exp)          $portal_alert = 'expiry';
    }

    // Note : pas de liste "Mes tickets" séparée — les tickets sont déjà
    // cliquables inline dans le détail de consommation de chaque carnet.

    // Projets actifs.
    $projects = array();
    $sqlp  = "SELECT p.rowid, p.ref, p.title, p.dateo, p.datee FROM ".MAIN_DB_PREFIX."projet p";
    $sqlp .= " WHERE p.fk_soc = ".(int)$socid." AND p.fk_statut = 1 AND p.entity IN (".getEntity('project').")";
    $sqlp .= " ORDER BY p.dateo DESC";
    $rp = $db->query($sqlp);
    if ($rp) while ($op = $db->fetch_object($rp)) { $projects[] = $op; }

    // Comptes rendus + actions ouvertes (meetingnotes).
    $meetingnotes = array();
    $mn_actions = array();
    if (isModEnabled('meetingnotes')) {
        $sqlm  = "SELECT m.rowid, m.ref, m.titre, m.date_reunion, m.statut FROM ".MAIN_DB_PREFIX."meetingnotes m";
        $sqlm .= " WHERE m.fk_soc = ".(int)$socid." AND m.statut >= 2 AND m.entity IN (".getEntity('meetingnotes').")";
        $sqlm .= " ORDER BY m.date_reunion DESC LIMIT 20";
        $rm = $db->query($sqlm);
        if ($rm) while ($om = $db->fetch_object($rm)) { $meetingnotes[] = $om; }

        $sqla  = "SELECT a.rowid, a.description, a.nom_resp_libre, a.deadline, m.ref as mn_ref FROM ".MAIN_DB_PREFIX."meetingnotes_actions a";
        $sqla .= " JOIN ".MAIN_DB_PREFIX."meetingnotes m ON m.rowid = a.fk_meeting";
        $sqla .= " WHERE m.fk_soc = ".(int)$socid." AND a.statut = 0 AND m.entity IN (".getEntity('meetingnotes').")";
        $sqla .= " ORDER BY a.deadline ASC";
        $ra = $db->query($sqla);
        if ($ra) while ($oa = $db->fetch_object($ra)) { $mn_actions[] = $oa; }
    }
}

// ── HTML output ─────────────────────────────────────────────────────────
$title = $langs->trans('SCPublicPortalTitle');
?>
<!DOCTYPE html>
<html lang="<?php echo dol_escape_htmltag(substr($langs->defaultlang, 0, 2)); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo dol_escape_htmltag($title); ?></title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif; background: #f4f5f7; color: #333; line-height: 1.6; }

        .sc-container { max-width: 900px; margin: 30px auto; padding: 0 16px; }
        .sc-card { background: #fff; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.1); overflow: hidden; margin-bottom: 24px; }

        /* Header */
        .sc-header { background: linear-gradient(135deg, #27ae60 0%, #2ecc71 100%); color: #fff; padding: 28px 28px 20px; }
        .sc-header h1 { font-size: 22px; font-weight: 600; margin-bottom: 4px; }
        .sc-header .sc-subtitle { font-size: 14px; opacity: 0.9; }
        .sc-header .sc-company { font-size: 18px; font-weight: 500; margin-top: 8px; opacity: 0.95; }

        /* KPI cards */
        .sc-kpis { display: flex; gap: 16px; margin: -30px 20px 20px; position: relative; z-index: 1; }
        .sc-kpi { flex: 1; background: #fff; border-radius: 8px; box-shadow: 0 2px 8px rgba(0,0,0,0.1); padding: 18px 16px; text-align: center; }
        .sc-kpi-value { font-size: 2.2em; font-weight: 700; line-height: 1.2; }
        .sc-kpi-label { font-size: 12px; color: #888; text-transform: uppercase; letter-spacing: 0.5px; margin-top: 4px; }
        .sc-kpi-green .sc-kpi-value { color: #27ae60; }
        .sc-kpi-blue .sc-kpi-value { color: #3498db; }
        .sc-kpi-orange .sc-kpi-value { color: #e67e22; }

        /* Body */
        .sc-body { padding: 0 24px 24px; }
        .sc-section-title { font-size: 15px; font-weight: 600; color: #555; margin: 20px 0 12px; padding-bottom: 6px; border-bottom: 2px solid #f0f0f3; }

        /* Table */
        .sc-table { width: 100%; border-collapse: collapse; font-size: 14px; }
        .sc-table th { text-align: left; padding: 10px 12px; background: #f7f8fa; border-bottom: 2px solid #e8e8ec; font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: 0.3px; color: #666; }
        .sc-table td { padding: 10px 12px; border-bottom: 1px solid #f0f0f3; }
        .sc-table tr:last-child td { border-bottom: none; }
        .sc-table .sc-inactive { opacity: 0.5; }

        /* Progress bar */
        .sc-progress-wrap { background: #eee; border-radius: 4px; height: 8px; overflow: hidden; }
        .sc-progress-bar { height: 8px; border-radius: 4px; transition: width 0.3s; }
        .sc-progress-text { font-size: 11px; color: #888; margin-top: 2px; }

        /* Status badges */
        .sc-badge { display: inline-block; padding: 2px 10px; border-radius: 12px; font-size: 11px; font-weight: 600; }
        .sc-badge-active { background: #d4edda; color: #155724; }
        .sc-badge-exhausted { background: #f8d7da; color: #721c24; }
        .sc-badge-expired { background: #fff3cd; color: #856404; }

        /* Collapsible detail */
        .sc-detail-toggle { cursor: pointer; user-select: none; color: #3498db; font-size: 12px; }
        .sc-detail-toggle:hover { text-decoration: underline; }
        .sc-detail-content { display: none; padding: 10px 12px 6px 24px; background: #fafafa; }
        .sc-detail-content.sc-open { display: block; }
        .sc-detail-table { width: 100%; border-collapse: collapse; font-size: 13px; }
        .sc-detail-table th { text-align: left; padding: 6px 8px; background: #f0f0f3; font-weight: 600; font-size: 11px; color: #666; }
        .sc-detail-table td { padding: 6px 8px; border-bottom: 1px solid #f0f0f3; }
        .sc-detail-table tr:last-child td { border-bottom: none; }

        /* Error page */
        .sc-error { text-align: center; padding: 60px 20px; }
        .sc-error h1 { font-size: 20px; color: #c0392b; margin-bottom: 10px; }
        .sc-error p { color: #666; font-size: 15px; }

        /* Footer */
        .sc-footer { text-align: center; padding: 16px; font-size: 12px; color: #999; }

        /* Responsive */
        @media (max-width: 768px) {
            .sc-container { margin: 10px auto; padding: 0 8px; }
            .sc-kpis { flex-direction: column; gap: 10px; margin: -20px 12px 16px; }
            .sc-kpi { padding: 14px 12px; }
            .sc-kpi-value { font-size: 1.8em; }
            .sc-header { padding: 20px 16px 16px; }
            .sc-header h1 { font-size: 18px; }
            .sc-body { padding: 0 12px 16px; }
            .sc-table { font-size: 13px; }
            .sc-table th, .sc-table td { padding: 8px 6px; }

            /* Mobile: responsive table */
            .sc-table-responsive { display: block; }
            .sc-table-responsive thead { display: none; }
            .sc-table-responsive tbody { display: block; }
            .sc-table-responsive tr { display: block; padding: 12px 0; border-bottom: 1px solid #e8e8ec; }
            .sc-table-responsive td { display: block; padding: 3px 0; border: none; }
            .sc-table-responsive td::before { content: attr(data-label); font-weight: 600; font-size: 11px; color: #888; text-transform: uppercase; display: block; }
        }
        @media (max-width: 400px) {
            .sc-header h1 { font-size: 15px; }
            .sc-card { border-radius: 4px; }
        }
    </style>
</head>
<body>
<div class="sc-container">
<?php

if ($rateLimited) {
    print '<div class="sc-card sc-error">';
    print '<h1>'.$langs->trans('SCPublicRateLimited').'</h1>';
    print '<p>'.$langs->trans('SCPublicRateLimitedDesc').'</p>';
    print '</div>';
} elseif (!$portalEnabled) {
    print '<div class="sc-card sc-error">';
    print '<h1>'.$langs->trans('SCPublicPortalDisabled').'</h1>';
    print '<p>'.$langs->trans('SCPublicPortalDisabledDesc').'</p>';
    print '</div>';
} elseif (!$accessOk) {
    print '<div class="sc-card sc-error">';
    print '<h1>'.$langs->trans('SCPublicAccessDenied').'</h1>';
    print '<p>'.$langs->trans('SCPublicAccessDeniedDesc').'</p>';
    print '</div>';
} else {
    // ── Cibles partagées (CTA commande + lien tickets natifs) ───────────
    // Cible commande : URL dédiée si configurée (formulaire / Cal.com / page
    // de confirmation par token — incrément 2), sinon e-mail support.
    // Priorité : URL explicite configurée > page de confirmation par token (workflow
    // « commande → brouillon à valider ») > mailto de repli.
    $order_url = getDolGlobalString('SUPPORTCREDITS_ORDER_URL', '');
    if (empty($order_url)) {
        $order_url = dol_buildpath('/supportcredits/order_carnet.php', 1).'?socid='.(int)$socid.'&token='.urlencode($token);
    }
    // Base de l'interface publique native de tickets (saisie e-mail requise côté Dolibarr).
    $ticket_view_base = DOL_MAIN_URL_ROOT.'/public/ticket/view.php';
    $ticket_public_enabled = getDolGlobalString('TICKET_ENABLE_PUBLIC_INTERFACE', '0') ? true : false;

    // ── Header ──────────────────────────────────────────────────────────
    print '<div class="sc-card">';
    print '<div class="sc-header">';
    print '<h1>'.$langs->trans('SCPublicPortalTitle').'</h1>';
    print '<div class="sc-subtitle">'.$langs->trans('SCPublicSubtitle').'</div>';
    print '<div class="sc-company">'.dol_escape_htmltag($soc->nom).'</div>';
    print '</div>';
    print '</div>';

    // ── KPI cards ───────────────────────────────────────────────────────
    $expiry_display = $next_expiry ? dol_print_date(dol_stringtotime($next_expiry), 'day') : '--';
    if ($next_expiry_days !== null && $next_expiry_days <= 30) {
        $expiry_display .= ' <span style="font-size:0.5em;color:#e74c3c">('.$next_expiry_days.'j)</span>';
    } elseif ($next_expiry_days !== null && $next_expiry_days <= 60) {
        $expiry_display .= ' <span style="font-size:0.5em;color:#e67e22">('.$next_expiry_days.'j)</span>';
    }

    print '<div class="sc-kpis">';
    print '<div class="sc-kpi sc-kpi-green">';
    print '<div class="sc-kpi-value">'.$total_remaining.'</div>';
    print '<div class="sc-kpi-label">'.$langs->trans('TicketsRemaining').'</div>';
    print '</div>';
    print '<div class="sc-kpi sc-kpi-blue">';
    print '<div class="sc-kpi-value">'.$nb_actifs.'</div>';
    print '<div class="sc-kpi-label">'.$langs->trans('SCPublicActiveCarnets').'</div>';
    print '</div>';
    print '<div class="sc-kpi sc-kpi-orange">';
    print '<div class="sc-kpi-value" style="font-size:1.4em">'.$expiry_display.'</div>';
    print '<div class="sc-kpi-label">'.$langs->trans('SCPublicNextExpiry').'</div>';
    print '</div>';
    print '</div>';

    // ── Bandeau d'alerte "carnet bientôt fini / expiré" + bouton commander ──
    if ($portal_alert !== null) {
        if ($portal_alert === 'empty') {
            $alert_bg = '#fdecea'; $alert_border = '#e74c3c'; $alert_icon = '⚠';
            $alert_msg = $langs->trans('SCPublicAlertEmpty');
        } elseif ($portal_alert === 'both') {
            $alert_bg = '#fdecea'; $alert_border = '#e74c3c'; $alert_icon = '⚠';
            $alert_msg = $langs->trans('SCPublicAlertLow').' '.$langs->trans('SCPublicAlertExpiry', (int)$next_expiry_days);
        } elseif ($portal_alert === 'low') {
            $alert_bg = '#fff4e5'; $alert_border = '#e67e22'; $alert_icon = '⚠';
            $alert_msg = $langs->trans('SCPublicAlertLow');
        } else { // expiry
            $alert_bg = '#fff4e5'; $alert_border = '#e67e22'; $alert_icon = '⏳';
            $alert_msg = $langs->trans('SCPublicAlertExpiry', (int)$next_expiry_days);
        }
        print '<div class="sc-card" style="background:'.$alert_bg.';border-left:4px solid '.$alert_border.';display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;padding:16px 20px">';
        print '<div style="font-size:14px;color:#444;font-weight:500">'.$alert_icon.' '.dol_escape_htmltag($alert_msg).'</div>';
        print '<a href="'.dol_escape_htmltag($order_url).'" style="display:inline-block;background:#27ae60;color:#fff;font-weight:600;font-size:13px;padding:10px 22px;border-radius:6px;text-decoration:none;white-space:nowrap">'.$langs->trans('SCPublicOrderButton').'</a>';
        print '</div>';
    }

    // ── Carnets table ───────────────────────────────────────────────────
    print '<div class="sc-card">';
    print '<div class="sc-body">';
    print '<div class="sc-section-title">'.$langs->trans('SCPublicCarnetsTitle').'</div>';

    if (empty($carnets)) {
        print '<p style="color:#888;font-style:italic;padding:16px 0">'.$langs->trans('SCPublicNoCarnets').'</p>';
    } else {
        print '<table class="sc-table sc-table-responsive">';
        print '<thead><tr>';
        print '<th>'.$langs->trans('Ref').'</th>';
        print '<th>'.$langs->trans('SCPublicPeriod').'</th>';
        print '<th>'.$langs->trans('SCPublicTotalRemaining').'</th>';
        print '<th>'.$langs->trans('SCPublicProgress').'</th>';
        print '<th>'.$langs->trans('Status').'</th>';
        print '<th></th>';
        print '</tr></thead>';
        print '<tbody>';

        foreach ($carnets as $idx => $obj) {
            $rem = max(0, $obj->tickets_total - $obj->tickets_used);
            // Borné à 100 % : un carnet sur-consommé (ex 22/20) ne doit pas afficher 110 % au client
            $pct = $obj->tickets_total > 0 ? min(100, round($obj->tickets_used * 100 / $obj->tickets_total)) : 0;

            if ($pct < 75) {
                $bar_color = '#27ae60';
            } elseif ($pct < 90) {
                $bar_color = '#e67e22';
            } else {
                $bar_color = '#e74c3c';
            }

            $row_class = ($obj->status != SupportCarnet::STATUS_ACTIVE) ? ' class="sc-inactive"' : '';

            // Status badge
            if ($obj->status == SupportCarnet::STATUS_ACTIVE) {
                $badge = '<span class="sc-badge sc-badge-active">'.$langs->trans('StatusActive').'</span>';
            } elseif ($obj->status == SupportCarnet::STATUS_EXHAUSTED) {
                $badge = '<span class="sc-badge sc-badge-exhausted">'.$langs->trans('StatusExhausted').'</span>';
            } elseif ($obj->status == SupportCarnet::STATUS_EXPIRED) {
                $badge = '<span class="sc-badge sc-badge-expired">'.$langs->trans('StatusExpired').'</span>';
            } else {
                $badge = '<span class="sc-badge">'.$langs->trans('StatusDraft').'</span>';
            }

            // Expiry style
            $exp_style = '';
            if ($obj->days_left <= 30 && $obj->days_left >= 0) {
                $exp_style = 'color:#e74c3c;font-weight:bold';
            } elseif ($obj->days_left <= 60) {
                $exp_style = 'color:#e67e22';
            }

            print '<tr'.$row_class.'>';
            print '<td data-label="'.$langs->trans('Ref').'"><strong>'.dol_escape_htmltag($obj->ref).'</strong></td>';
            print '<td data-label="'.$langs->trans('SCPublicPeriod').'">';
            print '<small>'.dol_print_date(dol_stringtotime($obj->date_start), 'day').' &rarr; ';
            print '<span style="'.$exp_style.'">'.dol_print_date(dol_stringtotime($obj->date_end), 'day');
            if ($obj->days_left >= 0 && $obj->days_left <= 60) {
                print ' ('.$obj->days_left.'j)';
            } elseif ($obj->days_left < 0) {
                print ' <em>'.$langs->trans('StatusExpired').'</em>';
            }
            print '</span></small></td>';

            print '<td data-label="'.$langs->trans('SCPublicTotalRemaining').'">';
            $rem_color = $rem > 5 ? '#27ae60' : ($rem > 0 ? '#e67e22' : '#e74c3c');
            print $obj->tickets_total.' / <strong style="color:'.$rem_color.'">'.$rem.'</strong>';
            print '</td>';

            print '<td data-label="'.$langs->trans('SCPublicProgress').'" style="min-width:100px">';
            print '<div class="sc-progress-wrap">';
            print '<div class="sc-progress-bar" style="background:'.$bar_color.';width:'.$pct.'%"></div>';
            print '</div>';
            print '<div class="sc-progress-text">'.$pct.'% '.$langs->trans('SCPublicUsed').'</div>';
            print '</td>';

            print '<td data-label="'.$langs->trans('Status').'">'.$badge.'</td>';

            // Collapsible detail link
            if ($obj->status == SupportCarnet::STATUS_ACTIVE || $obj->status == SupportCarnet::STATUS_EXHAUSTED) {
                print '<td><span class="sc-detail-toggle" data-toggle-target="sc-detail-'.$idx.'">'.$langs->trans('SCPublicShowDetail').'</span></td>';
            } else {
                print '<td></td>';
            }

            print '</tr>';

            // Collapsible consumption detail row
            if ($obj->status == SupportCarnet::STATUS_ACTIVE || $obj->status == SupportCarnet::STATUS_EXHAUSTED) {
                print '<tr><td colspan="6" style="padding:0">';
                print '<div class="sc-detail-content" id="sc-detail-'.$idx.'">';

                // Load recent consumptions for this carnet
                $sql_conso = "SELECT con.date_qualify, con.tickets_cost, con.complexity,
                                     t.ref as ticket_ref, t.subject as ticket_subject, t.track_id as ticket_track
                              FROM ".MAIN_DB_PREFIX."supportcredits_consumption con
                              LEFT JOIN ".MAIN_DB_PREFIX."ticket t ON t.rowid = con.fk_ticket
                              WHERE con.fk_carnet = ".(int)$obj->rowid."
                              ORDER BY con.date_qualify DESC
                              LIMIT 10";
                $rc = $db->query($sql_conso);
                if ($rc && $db->num_rows($rc) > 0) {
                    print '<table class="sc-detail-table">';
                    print '<tr><th>'.$langs->trans('Date').'</th><th>'.$langs->trans('SCPublicTicket').'</th><th>'.$langs->trans('SCPublicCost').'</th></tr>';
                    while ($oc = $db->fetch_object($rc)) {
                        $compl_label = SupportCarnet::getComplexityLabel($oc->complexity);
                        print '<tr>';
                        print '<td>'.dol_print_date(dol_stringtotime($oc->date_qualify), 'day').'</td>';
                        print '<td>';
                        if ($oc->ticket_ref) {
                            if ($ticket_public_enabled && !empty($oc->ticket_track)) {
                                $turl = $ticket_view_base.'?track_id='.urlencode($oc->ticket_track);
                                print '<a href="'.dol_escape_htmltag($turl).'" style="color:#3498db;text-decoration:none" title="'.dol_escape_htmltag($langs->trans('SCPublicViewTicket')).'">'.dol_escape_htmltag($oc->ticket_ref).' &#8599;</a>';
                            } else {
                                print dol_escape_htmltag($oc->ticket_ref);
                            }
                            if ($oc->ticket_subject) {
                                print ' &mdash; <small>'.dol_escape_htmltag(dol_trunc($oc->ticket_subject, 60)).'</small>';
                            }
                        } else {
                            print '<em style="color:#aaa">'.$langs->trans('SCPublicTicketDeleted').'</em>';
                        }
                        print '</td>';
                        print '<td><strong style="color:#e67e22">-'.(int)$oc->tickets_cost.'</strong> <small>('.dol_escape_htmltag($compl_label).')</small></td>';
                        print '</tr>';
                    }
                    print '</table>';
                } else {
                    print '<p style="color:#aaa;font-size:13px;padding:8px 0">'.$langs->trans('SCPublicNoConsumptions').'</p>';
                }

                print '</div>';
                print '</td></tr>';
            }
        }

        print '</tbody></table>';
    }

    print '</div>'; // sc-body
    print '</div>'; // sc-card

    // Pas de section "Mes tickets" séparée : les tickets consommés sont déjà
    // listés et cliquables dans le détail de chaque carnet ci-dessus.

    // ── Projets actifs ──────────────────────────────────────────────────
    if (!empty($projects)) {
        print '<div class="sc-card"><div class="sc-body">';
        print '<div class="sc-section-title">'.$langs->trans('SCPublicProjects').'</div>';
        print '<table class="sc-table sc-table-responsive"><thead><tr>';
        print '<th>'.$langs->trans('Ref').'</th><th>'.$langs->trans('Label').'</th><th>'.$langs->trans('SCPublicPeriod').'</th>';
        print '</tr></thead><tbody>';
        foreach ($projects as $op) {
            print '<tr>';
            print '<td data-label="'.$langs->trans('Ref').'"><strong>'.dol_escape_htmltag($op->ref).'</strong></td>';
            print '<td data-label="'.$langs->trans('Label').'">'.dol_escape_htmltag($op->title).'</td>';
            print '<td data-label="'.$langs->trans('SCPublicPeriod').'"><small>';
            print $op->dateo ? dol_print_date($db->jdate($op->dateo), 'day') : '--';
            if ($op->datee) print ' &rarr; '.dol_print_date($db->jdate($op->datee), 'day');
            print '</small></td>';
            print '</tr>';
        }
        print '</tbody></table>';
        print '</div></div>';
    }

    // ── Actions ouvertes ────────────────────────────────────────────────
    if (!empty($mn_actions)) {
        print '<div class="sc-card"><div class="sc-body">';
        print '<div class="sc-section-title">'.$langs->trans('SCPublicOpenActions').'</div>';
        print '<table class="sc-table sc-table-responsive"><thead><tr>';
        print '<th>'.$langs->trans('Description').'</th><th>'.$langs->trans('SCAlertExpiry').'</th>';
        print '</tr></thead><tbody>';
        foreach ($mn_actions as $oa) {
            print '<tr>';
            print '<td data-label="'.$langs->trans('Description').'">'.dol_escape_htmltag(dol_trunc($oa->description, 120));
            if (!empty($oa->nom_resp_libre)) print ' <small style="color:#888">('.dol_escape_htmltag($oa->nom_resp_libre).')</small>';
            print '</td>';
            print '<td data-label="'.$langs->trans('SCAlertExpiry').'"><small>'.($oa->deadline ? dol_print_date($db->jdate($oa->deadline), 'day') : '--').'</small></td>';
            print '</tr>';
        }
        print '</tbody></table>';
        print '</div></div>';
    }

    // ── Comptes rendus ──────────────────────────────────────────────────
    if (!empty($meetingnotes)) {
        print '<div class="sc-card"><div class="sc-body">';
        print '<div class="sc-section-title">'.$langs->trans('SCPublicReports').'</div>';
        print '<table class="sc-table sc-table-responsive"><thead><tr>';
        print '<th>'.$langs->trans('Ref').'</th><th>'.$langs->trans('Title').'</th><th>'.$langs->trans('Date').'</th>';
        print '</tr></thead><tbody>';
        foreach ($meetingnotes as $om) {
            print '<tr>';
            print '<td data-label="'.$langs->trans('Ref').'"><strong>'.dol_escape_htmltag($om->ref).'</strong></td>';
            print '<td data-label="'.$langs->trans('Title').'">'.dol_escape_htmltag(dol_trunc($om->titre, 80)).'</td>';
            print '<td data-label="'.$langs->trans('Date').'"><small>'.($om->date_reunion ? dol_print_date($db->jdate($om->date_reunion), 'day') : '--').'</small></td>';
            print '</tr>';
        }
        print '</tbody></table>';
        print '</div></div>';
    }

    // ── CTA : commander un nouveau carnet ───────────────────────────────
    // $order_url calculé en tête du bloc (partagé avec le bandeau d'alerte).
    print '<div class="sc-card" style="text-align:center;padding:24px">';
    print '<div style="font-size:15px;font-weight:600;color:#555;margin-bottom:6px">'.$langs->trans('SCPublicOrderTitle').'</div>';
    print '<div style="font-size:13px;color:#888;margin-bottom:16px">'.$langs->trans('SCPublicOrderDesc').'</div>';
    print '<a href="'.dol_escape_htmltag($order_url).'" style="display:inline-block;background:#27ae60;color:#fff;font-weight:600;font-size:14px;padding:12px 28px;border-radius:6px;text-decoration:none">'.$langs->trans('SCPublicOrderButton').'</a>';
    print '</div>';
}

?>
</div><!-- sc-container -->

<div class="sc-footer">
    <?php echo $langs->trans('SCPublicFooter'); ?>
</div>

<script src="<?php echo dol_buildpath('/supportcredits/js/supportcredits_public.js', 1); ?>"></script>
</body>
</html>
<?php
$db->close();
