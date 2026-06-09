<?php
/**
 * SupportCredits — Commande d'un nouveau carnet par le client (NOLOGIN)
 *
 * Page publique sécurisée par token (même schéma que supportcredits_public.php).
 * Flux en 2 temps :
 *   1. GET  → page de confirmation « Êtes-vous sûr de vouloir commander un
 *             nouveau carnet aux conditions habituelles ? » (récap conditions).
 *   2. POST (confirm=1) → création d'un carnet BROUILLON aux conditions par
 *             défaut + notification interne. Le carnet reste à valider côté
 *             staff (la validation déclenche la facturation, méthode existante
 *             createInvoiceFromCarnet()).
 *
 * Aucune écriture financière n'est faite ici : seul un brouillon est créé.
 *
 * URL : /custom/supportcredits/order_carnet.php?socid=XX&token=<hex64>
 *
 * @package SupportCredits
 * @author  inno³
 * @version 1.0.0
 */

define('NOLOGIN',        1);
define('NOCSRFCHECK',    1);
define('NOTOKENRENEWAL', 1);
define('NOBROWSERNOTIF', 1);
define('NOIPCHECK',      1);

// ── Bootstrap Dolibarr (compatible Cloudron / installs non standard) ────────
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

dol_include_once('/supportcredits/class/supportcarnet.class.php');
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php'; // dol_time_plus_duree() non chargé sur les pages NOLOGIN

$langs->loadLangs(array('supportcredits@supportcredits', 'main'));

// ── Paramètres ──────────────────────────────────────────────────────────────
$socid    = GETPOST('socid', 'int');
$token    = GETPOST('token', 'alphanohtml');
$confirm  = GETPOST('confirm', 'alphanohtml'); // 'yes' sur POST de validation
$action   = GETPOST('action', 'aZ09');

// ── Contrôle d'accès (token = sha256(socid + HASH + 'supportcredits')) ──────
$accessOk = false;
$soc = null;
$portalEnabled = getDolGlobalString('SUPPORTCREDITS_PUBLIC_PORTAL_ENABLED', '1');
if ($portalEnabled && !empty($socid) && !empty($token)) {
    $expectedToken = hash('sha256', $socid . getDolGlobalString('MAIN_SECURITY_HASH') . 'supportcredits');
    if (hash_equals($expectedToken, (string)$token)) {
        $soc = new Societe($db);
        if ($soc->fetch($socid) > 0) {
            $accessOk = true;
        }
    }
}

// ── Conditions habituelles (config) ─────────────────────────────────────────
$def_tickets  = (int) getDolGlobalString('SUPPORTCREDITS_DEFAULT_TICKETS', 20);
$def_months   = (int) getDolGlobalString('SUPPORTCREDITS_DEFAULT_VALIDITY_MONTHS', 12);
$ticket_price = (float) getDolGlobalString('SUPPORTCREDITS_TICKET_PRICE', 0);
$support_email = getDolGlobalString('SUPPORTCREDITS_SUPPORT_EMAIL', getDolGlobalString('MAIN_MAIL_EMAIL_FROM'));

// ── Traitement de la confirmation ───────────────────────────────────────────
$state = $accessOk ? 'confirm' : 'denied'; // confirm | done | duplicate | error | denied
$created_ref = null;

if ($accessOk && $action === 'order' && $confirm === 'yes') {
    // Garde anti-double-soumission : une commande portail brouillon récente (<24h) bloque.
    $guard_sql = "SELECT rowid, ref FROM ".MAIN_DB_PREFIX."supportcredits_carnet";
    $guard_sql .= " WHERE fk_soc = ".(int)$socid;
    $guard_sql .= " AND status = ".SupportCarnet::STATUS_DRAFT;
    $guard_sql .= " AND note_private LIKE '%[PORTAIL]%'";
    $guard_sql .= " AND date_creation >= '".$db->escape($db->idate(dol_time_plus_duree(dol_now(), -1, 'd')))."'";
    $guard_sql .= " ORDER BY rowid DESC LIMIT 1";
    $rg = $db->query($guard_sql);
    if ($rg && $db->num_rows($rg) > 0) {
        $og = $db->fetch_object($rg);
        $state = 'duplicate';
        $created_ref = $og->ref;
    } else {
        // Utilisateur de traçabilité : config SUPPORTCREDITS_PORTAL_ORDER_USER,
        // sinon premier admin actif (pour attribuer le carnet + l'événement agenda).
        $orderUser = new User($db);
        $ouid = (int) getDolGlobalString('SUPPORTCREDITS_PORTAL_ORDER_USER', 0);
        if ($ouid <= 0) {
            $ru = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."user WHERE admin = 1 AND statut = 1 AND entity IN (0, ".(int)$conf->entity.") ORDER BY rowid ASC LIMIT 1");
            if ($ru && ($ou = $db->fetch_object($ru))) $ouid = (int)$ou->rowid;
        }
        if ($ouid > 0) {
            $orderUser->fetch($ouid);
        }

        $carnet = new SupportCarnet($db);
        $carnet->fk_soc = (int)$socid;
        // tickets_total / date_end / status(DRAFT) sont remplis par create() depuis la config.
        $carnet->note_private = '[PORTAIL] Commande passée par le client via le portail public le '
            .dol_print_date(dol_now(), 'dayhour').'. À valider pour déclencher la facturation.';
        $carnet->note_public = $langs->trans('SCOrderClientNote');

        $newid = $carnet->create($orderUser);
        if ($newid > 0) {
            $state = 'done';
            $created_ref = $carnet->ref;

            // Journalisation actioncomm (suivi commercial). INSERT brut : ActionComm::create()
            // ne fonctionne pas en contexte NOLOGIN. ref est NOT NULL sans défaut → on insère
            // un placeholder puis on aligne ref = id (convention Dolibarr).
            $nowd = $db->idate(dol_now());
            $lbl  = 'Commande carnet via portail client: '.$soc->nom.' ('.$carnet->ref.')';
            $sqlA = "INSERT INTO ".MAIN_DB_PREFIX."actioncomm (ref, datec, datep, fk_soc, code, label, percent, fk_user_author, entity)";
            $sqlA .= " VALUES ('(PROV)', '".$nowd."', '".$nowd."', ".(int)$socid.", 'SUPPORTCREDITS_ORDER',";
            $sqlA .= " '".$db->escape($lbl)."', -1, ".(int)$ouid.", ".(int)$conf->entity.")";
            if ($db->query($sqlA)) {
                $aid = $db->last_insert_id(MAIN_DB_PREFIX.'actioncomm');
                if ($aid > 0) $db->query("UPDATE ".MAIN_DB_PREFIX."actioncomm SET ref = '".(int)$aid."' WHERE id = ".(int)$aid);
            }

            // Notification interne (orders@example.com).
            require_once DOL_DOCUMENT_ROOT.'/core/class/CMailFile.class.php';
            $from = getDolGlobalString('MAIN_MAIL_EMAIL_FROM', 'noreply@example.com');
            $to   = $support_email;
            $subject = '[SupportCredits] Nouvelle commande de carnet — '.$soc->nom;
            $bodyAmount = $ticket_price > 0 ? price($ticket_price * $def_tickets).' '.$langs->trans('HT') : '—';
            $cardUrl = dol_buildpath('/supportcredits/card.php', 2).'?id='.(int)$newid;
            $body  = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body style="font-family:Arial,sans-serif;font-size:14px;color:#333">';
            $body .= '<p>Un client vient de commander un nouveau carnet de support via le portail public.</p>';
            $body .= '<table border="1" cellpadding="8" cellspacing="0" style="border-collapse:collapse">';
            $body .= '<tr><td style="color:#777">Client</td><td><strong>'.dol_escape_htmltag($soc->nom).'</strong></td></tr>';
            $body .= '<tr><td style="color:#777">Carnet (brouillon)</td><td><strong>'.dol_escape_htmltag($carnet->ref).'</strong></td></tr>';
            $body .= '<tr><td style="color:#777">Tickets</td><td>'.$def_tickets.'</td></tr>';
            $body .= '<tr><td style="color:#777">Validité</td><td>'.$def_months.' mois</td></tr>';
            $body .= '<tr><td style="color:#777">Montant estimé</td><td>'.$bodyAmount.'</td></tr>';
            $body .= '</table>';
            $body .= '<p style="margin-top:16px"><a href="'.$cardUrl.'" style="background:#27ae60;color:#fff;padding:10px 18px;border-radius:5px;text-decoration:none">Ouvrir le carnet à valider</a></p>';
            $body .= '<p style="color:#999;font-size:12px">Le carnet est en <strong>brouillon</strong> : sa validation déclenchera la facturation.</p>';
            $body .= '</body></html>';
            $mail = new CMailFile($subject, $to, $from, $body, array(), array(), array(), '', '', 0, 1);
            $mail->sendfile(); // best-effort : l'échec d'envoi ne doit pas masquer le succès de la commande
        } else {
            $state = 'error';
        }
    }
}

header('Content-Type: text/html; charset=UTF-8');
$amount_display = $ticket_price > 0 ? price($ticket_price * $def_tickets).' '.$langs->trans('HT') : null;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo dol_escape_htmltag($langs->trans('SCOrderPageTitle')); ?></title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body { font-family: 'Helvetica Neue', Arial, sans-serif; background: #f0f2f5; margin: 0; padding: 40px 20px; color: #2c3e50; min-height: 100vh; }
        .container { max-width: 560px; margin: 0 auto; }
        .logo { text-align: center; margin-bottom: 28px; font-size: 1.4em; font-weight: bold; color: #2c3e50; }
        .logo span { color: #27ae60; }
        .card { background: #fff; border-radius: 10px; padding: 32px; box-shadow: 0 2px 16px rgba(0,0,0,.10); }
        .card-success { border-top: 5px solid #27ae60; }
        .card-info    { border-top: 5px solid #3498db; }
        .card-error   { border-top: 5px solid #e74c3c; }
        .icon { font-size: 2.5em; margin-bottom: 12px; text-align: center; }
        h2 { margin: 0 0 16px; font-size: 1.25em; }
        .details-table { width: 100%; border-collapse: collapse; margin: 18px 0; font-size: .95em; background: #f8f9fa; border-radius: 6px; overflow: hidden; }
        .details-table td { padding: 10px 14px; border-bottom: 1px solid #eee; }
        .details-table td:first-child { color: #7f8c8d; width: 50%; }
        .details-table tr:last-child td { border-bottom: none; }
        .btn { display: inline-block; border: none; cursor: pointer; font-size: 15px; font-weight: 600; padding: 13px 28px; border-radius: 6px; text-decoration: none; }
        .btn-primary { background: #27ae60; color: #fff; }
        .btn-secondary { background: #ecf0f1; color: #555; margin-left: 8px; }
        .actions { margin-top: 22px; text-align: center; }
        .footer { text-align: center; margin-top: 24px; font-size: .8em; color: #aaa; }
        a { color: #3498db; }
    </style>
</head>
<body>
<div class="container">
    <div class="logo">inno<span>³</span> &mdash; Support</div>

<?php if ($state === 'denied'): ?>
    <div class="card card-error">
        <div class="icon">&#x274C;</div>
        <h2><?php echo $langs->trans('SCPublicAccessDenied'); ?></h2>
        <p><?php echo $langs->trans('SCPublicAccessDeniedDesc'); ?></p>
    </div>

<?php elseif ($state === 'confirm'): ?>
    <div class="card card-info">
        <div class="icon">&#x1F4D8;</div>
        <h2><?php echo $langs->trans('SCOrderConfirmTitle'); ?></h2>
        <p><?php echo $langs->trans('SCOrderConfirmIntro', dol_escape_htmltag($soc->nom)); ?></p>
        <table class="details-table">
            <tr><td><?php echo $langs->trans('TicketsTotal'); ?></td><td><strong><?php echo $def_tickets; ?></strong></td></tr>
            <tr><td><?php echo $langs->trans('ValidityMonths'); ?></td><td><strong><?php echo $def_months; ?></strong></td></tr>
            <?php if ($amount_display !== null): ?>
            <tr><td><?php echo $langs->trans('SCOrderEstimatedAmount'); ?></td><td><strong><?php echo $amount_display; ?></strong></td></tr>
            <?php endif; ?>
        </table>
        <p style="font-weight:600;text-align:center"><?php echo $langs->trans('SCOrderConfirmQuestion'); ?></p>
        <form method="POST" action="<?php echo dol_escape_htmltag($_SERVER['PHP_SELF']); ?>" class="actions">
            <input type="hidden" name="socid" value="<?php echo (int)$socid; ?>">
            <input type="hidden" name="token" value="<?php echo dol_escape_htmltag($token); ?>">
            <input type="hidden" name="action" value="order">
            <input type="hidden" name="confirm" value="yes">
            <button type="submit" class="btn btn-primary"><?php echo $langs->trans('SCOrderConfirmButton'); ?></button>
            <a href="<?php echo dol_buildpath('/supportcredits/supportcredits_public.php', 1).'?socid='.(int)$socid.'&token='.urlencode($token); ?>" class="btn btn-secondary"><?php echo $langs->trans('Cancel'); ?></a>
        </form>
    </div>

<?php elseif ($state === 'done'): ?>
    <div class="card card-success">
        <div class="icon">&#x2705;</div>
        <h2><?php echo $langs->trans('SCOrderDoneTitle'); ?></h2>
        <p><?php echo $langs->trans('SCOrderDoneBody'); ?></p>
        <?php if ($created_ref): ?>
        <p style="color:#7f8c8d;font-size:.9em"><?php echo $langs->trans('Ref'); ?> : <code><?php echo dol_escape_htmltag($created_ref); ?></code></p>
        <?php endif; ?>
        <div class="actions">
            <a href="<?php echo dol_buildpath('/supportcredits/supportcredits_public.php', 1).'?socid='.(int)$socid.'&token='.urlencode($token); ?>" class="btn btn-primary"><?php echo $langs->trans('SCOrderBackToPortal'); ?></a>
        </div>
    </div>

<?php elseif ($state === 'duplicate'): ?>
    <div class="card card-info">
        <div class="icon">&#x2139;&#xFE0F;</div>
        <h2><?php echo $langs->trans('SCOrderDuplicateTitle'); ?></h2>
        <p><?php echo $langs->trans('SCOrderDuplicateBody'); ?></p>
        <div class="actions">
            <a href="<?php echo dol_buildpath('/supportcredits/supportcredits_public.php', 1).'?socid='.(int)$socid.'&token='.urlencode($token); ?>" class="btn btn-primary"><?php echo $langs->trans('SCOrderBackToPortal'); ?></a>
        </div>
    </div>

<?php else: // error ?>
    <div class="card card-error">
        <div class="icon">&#x26A0;&#xFE0F;</div>
        <h2><?php echo $langs->trans('SCOrderErrorTitle'); ?></h2>
        <p><?php echo $langs->trans('SCOrderErrorBody'); ?>
           <a href="mailto:<?php echo htmlspecialchars($support_email, ENT_QUOTES); ?>"><?php echo htmlspecialchars($support_email, ENT_QUOTES); ?></a>
        </p>
    </div>
<?php endif; ?>

    <div class="footer">
        <?php echo $langs->trans('SCPublicFooter'); ?>
    </div>
</div>
</body>
</html>
<?php
$db->close();
