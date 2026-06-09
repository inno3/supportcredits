<?php
/**
 * SupportCredits — Validation client d'une consommation par token
 *
 * Page publique (NOLOGIN) accessible via un lien tokenisé envoyé par email.
 * Permet au client de confirmer la qualification d'un ticket.
 * Le débit sur le carnet n'est effectué qu'après confirmation.
 *
 * validateConsumptionByToken() retourne un array avec clé 'status' :
 *   array['status'] = 1  → validation acceptée, débit effectué
 *   array['status'] = 2  → déjà validé (idempotent — page de succès)
 *   array['status'] = -1 → token introuvable ou erreur SQL
 *   array['status'] = -4 → token expiré (consommation annulée)
 *   array['status'] = -5 → carnet inaccessible au moment de la validation
 *
 * URL : /custom/supportcredits/validate_token.php?token=<hex64>
 *
 * @package SupportCredits
 * @author  inno³
 * @version 1.6.2
 */

define('NOCSRFCHECK',   1);
define('NOTOKENRENEWAL', 1);
define('NOLOGIN',        1);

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

// ── Paramètre token ───────────────────────────────────────────────────────────
// Validation stricte du format : 64 caractères hexadécimaux
$raw_token        = GETPOST('token', 'alphanohtml');
$token_valid_fmt  = (bool)preg_match('/^[0-9a-f]{64}$/', (string)$raw_token);

// ── Traitement ────────────────────────────────────────────────────────────────
// validateConsumptionByToken() retourne un array avec 'status' + données de la consommation.
// Les données sont chargées dans la même transaction SQL — pas de requête secondaire fragile.
$validate_result = array('status' => null);
$result_code     = null;

if ($token_valid_fmt) {
    $validate_result = SupportCarnet::validateConsumptionByToken($db, (string)$raw_token);
    $result_code     = (int)$validate_result['status'];
}

// ── Contact support ───────────────────────────────────────────────────────────
$support_email = getDolGlobalString('SUPPORTCREDITS_SUPPORT_EMAIL', getDolGlobalString('MAIN_MAIL_EMAIL_FROM'));

// ── Complexités ───────────────────────────────────────────────────────────────
$complexity_labels = array(
    'simple'  => 'Simple (1 crédit)',
    'medium'  => 'Moyen (3 crédits)',
    'complex' => 'Complexe (5 crédits)',
);

header('Content-Type: text/html; charset=UTF-8');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Validation de ticket &mdash; inno³ Support</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body {
            font-family: 'Helvetica Neue', Arial, sans-serif;
            background: #f0f2f5;
            margin: 0;
            padding: 40px 20px;
            color: #2c3e50;
            min-height: 100vh;
        }
        .container { max-width: 560px; margin: 0 auto; }
        .logo {
            text-align: center;
            margin-bottom: 28px;
            font-size: 1.4em;
            font-weight: bold;
            color: #2c3e50;
        }
        .logo span { color: #3498db; }
        .card {
            background: white;
            border-radius: 10px;
            padding: 32px;
            box-shadow: 0 2px 16px rgba(0,0,0,.10);
        }
        .card-success { border-top: 5px solid #27ae60; }
        .card-info    { border-top: 5px solid #3498db; }
        .card-warning { border-top: 5px solid #e67e22; }
        .card-error   { border-top: 5px solid #e74c3c; }
        .icon { font-size: 2.5em; margin-bottom: 12px; }
        h2 { margin: 0 0 16px; font-size: 1.25em; }
        .details-table {
            width: 100%;
            border-collapse: collapse;
            margin: 16px 0;
            font-size: .92em;
            background: #f8f9fa;
            border-radius: 6px;
            overflow: hidden;
        }
        .details-table td { padding: 8px 14px; border-bottom: 1px solid #eee; }
        .details-table td:first-child { color: #7f8c8d; width: 45%; }
        .details-table tr:last-child td { border-bottom: none; }
        .solde-badge {
            display: inline-block;
            padding: 3px 10px;
            border-radius: 10px;
            font-weight: bold;
        }
        .footer { text-align: center; margin-top: 24px; font-size: .8em; color: #aaa; }
        a { color: #3498db; }
    </style>
</head>
<body>
<div class="container">
    <div class="logo">inno<span>³</span> &mdash; Support</div>

    <div class="card <?php
        if (!$token_valid_fmt)       echo 'card-error';
        elseif ($result_code ===  1) echo 'card-success';
        elseif ($result_code ===  2) echo 'card-info';
        elseif ($result_code === -4) echo 'card-warning';
        else                         echo 'card-error';
    ?>">

<?php if (!$token_valid_fmt): ?>
        <div class="icon">&#x274C;</div>
        <h2>Lien invalide</h2>
        <p>Ce lien de validation est invalide ou incomplet.</p>
        <p>Si vous pensez qu'il s'agit d'une erreur, contactez-nous :
           <a href="mailto:<?php echo htmlspecialchars($support_email, ENT_QUOTES); ?>"><?php echo htmlspecialchars($support_email, ENT_QUOTES); ?></a>
        </p>

<?php elseif ($result_code === 1): ?>
        <div class="icon">&#x2705;</div>
        <h2>Qualification valid&eacute;e</h2>
        <p>Merci ! Votre confirmation a bien &eacute;t&eacute; enregistr&eacute;e.</p>

        <?php if (!empty($validate_result['track_id'])): ?>
        <table class="details-table">
            <tr><td>Ticket</td>
                <td><strong>#<?php echo htmlspecialchars((string)$validate_result['track_id'], ENT_QUOTES); ?></strong></td></tr>
            <tr><td>Sujet</td>
                <td><?php echo htmlspecialchars((string)$validate_result['subject'], ENT_QUOTES); ?></td></tr>
            <tr><td>Complexit&eacute;</td>
                <td><strong><?php echo htmlspecialchars(
                    $complexity_labels[$validate_result['complexity']] ?? (string)$validate_result['complexity'],
                    ENT_QUOTES
                ); ?></strong></td></tr>
            <tr><td>Carnet</td>
                <td><code><?php echo htmlspecialchars((string)$validate_result['carnet_ref'], ENT_QUOTES); ?></code></td></tr>
            <tr><td>Cr&eacute;dits consomm&eacute;s</td>
                <td><strong style="color:#e67e22">&minus;<?php echo (int)$validate_result['tickets_cost']; ?></strong></td></tr>
            <tr><td>Solde restant</td>
                <td><?php
                    $rem = max(0, (int)$validate_result['remaining']);
                    $clr = $rem > 5 ? '#27ae60' : ($rem > 0 ? '#e67e22' : '#e74c3c');
                    echo '<span class="solde-badge" style="background:'.$clr.'20;color:'.$clr.'">'.$rem.' cr&eacute;dit(s)</span>';
                ?></td></tr>
        </table>
        <?php endif; ?>

        <p style="color:#7f8c8d;font-size:.9em">
            Notre &eacute;quipe prendra en charge votre demande dans les meilleurs d&eacute;lais.
        </p>

<?php elseif ($result_code === 2): ?>
        <div class="icon">&#x2139;&#xFE0F;</div>
        <h2>D&eacute;j&agrave; valid&eacute;</h2>
        <p>Cette qualification a d&eacute;j&agrave; &eacute;t&eacute; confirm&eacute;e pr&eacute;c&eacute;demment. Merci !</p>
        <?php if (!empty($validate_result['track_id'])): ?>
        <p style="font-size:.9em;color:#7f8c8d">
            Ticket <strong>#<?php echo htmlspecialchars((string)$validate_result['track_id'], ENT_QUOTES); ?></strong>
            &mdash; <?php echo htmlspecialchars((string)$validate_result['subject'], ENT_QUOTES); ?>
        </p>
        <?php endif; ?>

<?php elseif ($result_code === -4): ?>
        <div class="icon">&#x26A0;&#xFE0F;</div>
        <h2>Lien expir&eacute;</h2>
        <p>Ce lien de validation a expir&eacute;. La demande de qualification associ&eacute;e a &eacute;t&eacute; annul&eacute;e.</p>
        <p>Si votre demande est toujours en cours, notre &eacute;quipe vous contactera.
           Pour toute question : <a href="mailto:<?php echo htmlspecialchars($support_email, ENT_QUOTES); ?>"><?php echo htmlspecialchars($support_email, ENT_QUOTES); ?></a>
        </p>

<?php elseif ($result_code === -5): ?>
        <div class="icon">&#x26A0;&#xFE0F;</div>
        <h2>Carnet non disponible</h2>
        <p>Le carnet de support associ&eacute; n'est plus disponible (expir&eacute; ou annul&eacute;).</p>
        <p>Contactez-nous : <a href="mailto:<?php echo htmlspecialchars($support_email, ENT_QUOTES); ?>"><?php echo htmlspecialchars($support_email, ENT_QUOTES); ?></a></p>

<?php else: ?>
        <div class="icon">&#x274C;</div>
        <h2>Lien invalide ou expir&eacute;</h2>
        <p>Ce lien de validation n'existe pas, a d&eacute;j&agrave; &eacute;t&eacute; utilis&eacute; ou est expir&eacute;.</p>
        <p>En cas de doute : <a href="mailto:<?php echo htmlspecialchars($support_email, ENT_QUOTES); ?>"><?php echo htmlspecialchars($support_email, ENT_QUOTES); ?></a></p>

<?php endif; ?>

    </div><!-- .card -->

    <div class="footer">
        inno&sup3; &mdash; Solutions open source &amp; communs num&eacute;riques
    </div>
</div>
</body>
</html>
<?php
$db->close();
