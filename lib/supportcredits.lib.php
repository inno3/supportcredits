<?php
/**
 * SupportCredits — Bibliothèque de fonctions partagées
 *
 * Fonctions utilitaires disponibles dans toutes les pages et scripts du module.
 * Toutes les fonctions publiques sont préfixées sc_ pour éviter les collisions
 * avec d'autres modules ou le cœur Dolibarr.
 *
 * Fonctions principales :
 *  sc_bootstrap()                Bootstrap Dolibarr multi-chemin (Cloudron compatible)
 *  sc_require_read()             Vérifie le droit read + accessforbidden si absent
 *  sc_query()                    Exécute une requête SQL avec die() sécurisé
 *  sc_query_soft()               Variante silencieuse de sc_query()
 *  sc_badge_status()             Badge HTML coloré selon le statut d'un carnet
 *  sc_badge_complexity()         Badge HTML pour simple|medium|complex
 *  sc_send_carnet_notification()  Email d'activation de carnet au client
 *  sc_build_carnets_recap_html()  Tableau HTML récapitulatif des carnets actifs
 *
 * @package SupportCredits
 * @author  inno³
 * @version 1.7.0
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    die('Direct access forbidden');
}

/**
 * Bootstrap Cloudron-compatible.
 * Remonte l'arborescence depuis $start_dir puis tente le chemin fixe Cloudron.
 * Doit être appelé AVANT tout require de Dolibarr.
 *
 * Usage (depuis n'importe quelle page du module) :
 *   define('SC_BOOTSTRAP', 1);
 *   require_once __DIR__.'/../lib/supportcredits.lib.php';
 *   sc_bootstrap(__DIR__);
 *
 * @param  string $start_dir  __DIR__ de la page appelante
 * @return void               die() si le bootstrap échoue
 */
function sc_bootstrap(string $start_dir): void
{
    // Déjà bootstrapé (ex: inclus depuis un contexte Dolibarr existant)
    if (defined('NOREQUIREDB') || function_exists('llxHeader')) {
        return;
    }

    $res = 0;
    $dir = $start_dir;
    for ($i = 0; $i < 8; $i++) {
        $candidate = $dir . '/main.inc.php';
        if (file_exists($candidate)) {
            $res = @include_once $candidate;
            break;
        }
        $parent = dirname($dir);
        if ($parent === $dir) break; // racine atteinte
        $dir = $parent;
    }

    // Fallback chemin fixe Cloudron
    if (!$res && file_exists('/app/code/htdocs/main.inc.php')) {
        $res = @include_once '/app/code/htdocs/main.inc.php';
    }

    if (!$res) {
        http_response_code(500);
        die('SupportCredits: impossible de charger main.inc.php — vérifiez votre installation.');
    }
}

/**
 * Construit le tableau de navigation (head) standard pour les pages carnet.
 * Retourne un tableau compatible avec dol_get_fiche_head().
 *
 * @param  int    $carnet_id  rowid du carnet (0 si nouveau)
 * @param  string $active     clé de l'onglet actif : 'card'|'consumptions'|'link'
 * @return array
 */
function sc_carnet_head(int $carnet_id, string $active = 'card'): array
{
    $head    = array();
    $id_qs   = $carnet_id ? '?id=' . $carnet_id : '';

    $head[0][0] = dol_buildpath('/supportcredits/card.php', 1) . $id_qs;
    $head[0][1] = 'Fiche carnet';
    $head[0][2] = 'card';

    $head[1][0] = dol_buildpath('/supportcredits/consumptions.php', 1) . $id_qs;
    $head[1][1] = 'Consommations';
    $head[1][2] = 'consumptions';

    $head[2][0] = dol_buildpath('/supportcredits/link_ticket.php', 1) . $id_qs;
    $head[2][1] = 'Lier un ticket';
    $head[2][2] = 'link';

    return $head;
}

/**
 * Vérifie que l'utilisateur a le droit d'écriture SupportCredits.
 * Appelle accessforbidden() si non.
 *
 * @return void
 */
function sc_require_write(): void
{
    global $user;
    if (empty($user->hasRight('supportcredits', 'write'))) {
        accessforbidden();
    }
}

/**
 * Vérifie que l'utilisateur a le droit de lecture SupportCredits.
 * Appelle accessforbidden() si non.
 *
 * @return void
 */
function sc_require_read(): void
{
    global $user;
    if (empty($user->hasRight('supportcredits', 'read'))) {
        accessforbidden();
    }
}

/**
 * Exécute une requête SQL et die() proprement en cas d'erreur.
 * Remplace le pattern $db->query() sans vérification.
 *
 * @param  object $db   Objet base de données Dolibarr
 * @param  string $sql  Requête SQL
 * @param  string $ctx  Contexte pour le log (nom de la fonction appelante)
 * @return resource     Résultat de la requête
 */
function sc_query(object $db, string $sql, string $ctx = ''): mixed
{
    $resql = $db->query($sql);
    if (!$resql) {
        $errmsg = 'SupportCredits SQL error' . ($ctx ? " [$ctx]" : '') . ': ' . $db->lasterror();
        dol_syslog($errmsg, LOG_ERR);

        // En mode debug admin : afficher l'erreur
        global $user, $conf;
        if (!empty($user->admin) && getDolGlobalString('SUPPORTCREDITS_DEBUG')) {
            setEventMessages('Erreur SQL SupportCredits : ' . $db->lasterror(), null, 'errors');
        }

        dol_print_error($db);
        exit;
    }
    return $resql;
}

/**
 * Version silencieuse : retourne false en cas d'erreur SQL au lieu de die().
 * Utile dans les hooks et contextes où on ne contrôle pas la sortie.
 *
 * @param  object      $db   Objet base de données Dolibarr
 * @param  string      $sql  Requête SQL
 * @param  string      $ctx  Contexte pour le log
 * @return mixed             Résultat ou false
 */
function sc_query_soft(object $db, string $sql, string $ctx = ''): mixed
{
    $resql = $db->query($sql);
    if (!$resql) {
        $errmsg = 'SupportCredits SQL error' . ($ctx ? " [$ctx]" : '') . ': ' . $db->lasterror();
        dol_syslog($errmsg, LOG_ERR);
        return false;
    }
    return $resql;
}

/**
 * Retourne le HTML d'un badge de statut carnet.
 *
 * @param  int  $status  Constante SupportCarnet::STATUS_*
 * @return string HTML
 */
function sc_badge_status(int $status): string
{
    $map = array(
        0 => array('Brouillon', '#95a5a6'),
        1 => array('Actif',     '#27ae60'),
        2 => array('Épuisé',    '#e74c3c'),
        3 => array('Périmé',    '#e67e22'),
        4 => array('Annulé',    '#7f8c8d'),
    );
    list($label, $color) = $map[$status] ?? array('?', '#ccc');
    return '<span style="background:' . $color . ';color:white;padding:2px 8px;border-radius:3px;font-size:0.82em">'
        . dol_escape_htmltag($label) . '</span>';
}

/**
 * Retourne le HTML d'un badge de complexité.
 *
 * @param  string $complexity  simple|medium|complex
 * @return string HTML
 */
function sc_badge_complexity(string $complexity): string
{
    $map = array(
        'simple'  => array('Simple (1)',   '#27ae60'),
        'medium'  => array('Moyen (3)',    '#e67e22'),
        'complex' => array('Complexe (5)', '#e74c3c'),
    );
    list($label, $color) = $map[$complexity] ?? array($complexity, '#999');
    return '<span style="background:' . $color . ';color:white;padding:2px 8px;border-radius:3px;font-size:0.82em">'
        . dol_escape_htmltag($label) . '</span>';
}

/**
 * Retourne le HTML d'une info-bulle documentant le mapping sévérité → complexité.
 * À placer à côté du champ sévérité ou du formulaire de qualification.
 *
 * @return string HTML du tooltip
 */
function sc_severity_tooltip_html(): string
{
    dol_include_once('/supportcredits/class/supportcarnet.class.php');

    $tooltip_text = "Correspondance s&eacute;v&eacute;rit&eacute; &rarr; complexit&eacute; :\n"
        . "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n"
        . "SIMPLE / low / normal &rarr; Simple (1 cr&eacute;dit)\n"
        . "Moyen / medium / high &rarr; Moyen (3 cr&eacute;dits)\n"
        . "Complexe / critical / blocking &rarr; Complexe (5 cr&eacute;dits)";

    return '<span class="fas fa-info-circle" '
        . 'style="color:#3498db;cursor:help;margin-left:6px;font-size:0.9em" '
        . 'title="'.dol_escape_htmltag($tooltip_text).'"></span>';
}

/**
 * Retourne le HTML d'une barre de progression tickets.
 *
 * @param  int  $used   Tickets consommés
 * @param  int  $total  Tickets total
 * @param  int  $width  Largeur CSS en px (0 = 100%)
 * @return string HTML
 */
function sc_progress_bar(int $used, int $total, int $width = 0): string
{
    if ($total <= 0) return '';
    $pct   = min(100, round($used * 100 / $total));
    $color = $pct < 75 ? '#27ae60' : ($pct < 90 ? '#e67e22' : '#e74c3c');
    $style = $width > 0 ? "width:{$width}px;" : 'width:100%;';

    return '<div style="' . $style . 'background:#eee;border-radius:4px;height:10px">'
        . '<div style="background:' . $color . ';width:' . $pct . '%;height:10px;border-radius:4px"></div>'
        . '</div>'
        . '<small style="color:#888">' . $pct . '% (' . $used . '/' . $total . ')</small>';
}

/**
 * Vérifie le token CSRF Dolibarr pour une action POST.
 * Redirige avec message d'erreur si invalide.
 *
 * @param  string $backurl  URL de redirection en cas d'échec
 * @return void
 */
function sc_check_token(string $backurl = ''): void
{
    // checkToken() vérifie le token CSRF Dolibarr (_token dans POST ou GET).
    // newToken() *génère* un nouveau token — c'est l'opposé de ce qu'on veut ici.
    if (!checkToken()) {
        setEventMessages('Jeton de sécurité invalide. Veuillez réessayer.', null, 'errors');
        $url = $backurl ?: dol_buildpath('/supportcredits/list.php', 1);
        header('Location: ' . $url);
        exit;
    }
}

/**
 * Envoie une notification email au client lors de l'activation d'un carnet.
 * Envoi au(x) contact(s) principal(aux) du tiers + email du tiers en fallback.
 * Silencieux si l'option SUPPORTCREDITS_NOTIFY_CARNET_CREATED n'est pas activée.
 *
 * @param  object $db      Objet base de données Dolibarr
 * @param  object $carnet  Objet SupportCarnet chargé (avec id, ref, fk_soc, etc.)
 * @return bool            true si envoi OK ou désactivé, false si erreur
 */
function sc_send_carnet_notification(object $db, object $carnet): bool
{
    global $conf;

    if (!getDolGlobalString('SUPPORTCREDITS_NOTIFY_CARNET_CREATED', '0')) {
        return true; // Notification désactivée — OK silencieux
    }

    require_once DOL_DOCUMENT_ROOT.'/core/class/CMailFile.class.php';

    $fk_soc = (int)$carnet->fk_soc;

    // Récupérer les destinataires (contacts actifs + email tiers)
    $recipients = array();
    $sql = "SELECT c.email, c.firstname, c.lastname
            FROM ".MAIN_DB_PREFIX."socpeople c
            JOIN ".MAIN_DB_PREFIX."societe_contacts sc ON sc.fk_socpeople = c.rowid
            WHERE sc.fk_soc = ".$fk_soc."
              AND c.email != ''
              AND c.statut = 1
            LIMIT 3";
    $resql = $db->query($sql);
    while ($resql && $obj = $db->fetch_object($resql)) {
        $recipients[$obj->email] = trim($obj->firstname.' '.$obj->lastname);
    }
    if (empty($recipients)) {
        $sql2 = "SELECT email, nom FROM ".MAIN_DB_PREFIX."societe WHERE rowid = ".$fk_soc;
        $r2 = $db->query($sql2);
        $o2 = $db->fetch_object($r2);
        if (!empty($o2->email)) {
            $recipients[$o2->email] = $o2->nom;
        }
    }

    if (empty($recipients)) {
        dol_syslog("SupportCredits: notification carnet {$carnet->ref} — aucun destinataire pour soc {$fk_soc}", LOG_WARNING);
        return false;
    }

    // Récap de tous les carnets actifs du tiers
    $recap_html = sc_build_carnets_recap_html($db, $fk_soc);

    $expiry = dol_print_date(dol_stringtotime((string)$carnet->date_end), 'day');
    $nom_contact = reset($recipients);

    $subject = "[inno\u00b3 Support] Votre carnet de support {$carnet->ref} est activ\u00e9";
    $body = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>';
    $body .= "<div style='font-family:Arial,sans-serif;max-width:620px;margin:auto;padding:20px'>
        <h2 style='color:#27ae60;margin:0 0 16px'><span class=\"fas fa-check-circle\" style=\"color:#27ae60\"></span> Votre carnet de support est activ\u00e9</h2>
        <p>Bonjour,</p>
        <p>Un nouveau carnet de support <strong>" . htmlspecialchars((string)$carnet->ref, ENT_QUOTES) . "</strong>
           vient d'&ecirc;tre activ&eacute; pour votre compte.</p>
        <table style='width:100%;border-collapse:collapse;margin:16px 0;font-size:.95em'>
            <tr><td style='padding:6px 0;color:#6c757d;width:160px'>Tickets disponibles</td>
                <td><strong style='font-size:1.2em;color:#155724'>" . (int)$carnet->tickets_total . "</strong></td></tr>
            <tr><td style='padding:6px 0;color:#6c757d'>Valide jusqu'au</td>
                <td><strong>" . htmlspecialchars($expiry, ENT_QUOTES) . "</strong></td></tr>
        </table>
        <p>Ces tickets peuvent &ecirc;tre utilis&eacute;s pour toute demande de support adress&eacute;e &agrave; inno&sup3;.
           Chaque ticket ouvert sera d&eacute;duit de votre solde selon sa complexit&eacute; :
           1 ticket (simple), 3 tickets (moyen), 5 tickets (complexe).</p>
        {$recap_html}
        <hr style='margin-top:28px'>
        <p style='font-size:12px;color:#888'>inno&sup3; &mdash; Solutions open source &amp; communs num&eacute;riques</p>
    </div>";
    $body .= '</body></html>';

    $to = implode(',', array_keys($recipients));
    $from = getDolGlobalString('MAIN_MAIL_EMAIL_FROM');
    if (empty($from)) {
        dol_syslog('SupportCredits: MAIN_MAIL_EMAIL_FROM not configured — notification carnet skipped', LOG_WARNING);
        return false;
    }

    $mail = new CMailFile($subject, $to, $from, $body,
        array(), array(), array(), '', '', 0, 1);
    $result = $mail->sendfile();

    dol_syslog("SupportCredits: notification carnet {$carnet->ref} -> {$to} " . ($result ? 'OK' : 'ERREUR'), LOG_INFO);
    return (bool)$result;
}

/**
 * Envoie le mail de demande de validation client pour une consommation en attente.
 *
 * Le mail contient un lien tokenisé unique vers validate_token.php.
 * Le token expire dans 30 jours par défaut (configurable via SUPPORTCREDITS_TOKEN_TTL_DAYS).
 *
 * Destinataires : contacts actifs du tiers (llx_socpeople) en priorité,
 * sinon email principal du tiers (llx_societe.email).
 * Maximum 3 destinataires pour éviter le spam.
 *
 * @param  object $db          Instance base de données Dolibarr
 * @param  object $ticket      Objet ticket Dolibarr (propriétés : rowid, track_id, subject, fk_soc)
 * @param  array  $consume_result  Tableau retourné par SupportCarnet::consume*()
 *                                 Clés : carnet (SupportCarnet), cost (int), token (string)
 * @return bool                true si au moins un mail envoyé, false sinon
 */
function sc_send_validation_email(object $db, object $ticket, array $consume_result): bool
{
    global $conf;

    $token      = (string)($consume_result['token'] ?? '');
    $carnet     = $consume_result['carnet'];
    $cost       = (int)($consume_result['cost'] ?? 1);
    // Complexité : lire depuis le résultat de consommation si disponible,
    // sinon depuis GET/POST (compatibilité contexte HTTP direct depuis tab_ticket.php)
    $complexity = (string)($consume_result['complexity'] ?? GETPOST('complexity', 'alpha'));
    $fk_soc     = (int)$ticket->fk_soc;

    if (empty($token) || !$fk_soc) {
        dol_syslog('SupportCredits: sc_send_validation_email — token ou fk_soc manquant', LOG_WARNING);
        return false;
    }

    require_once DOL_DOCUMENT_ROOT.'/core/class/CMailFile.class.php';

    // ── TTL du token ─────────────────────────────────────────────────────────
    $ttl_days = (int)getDolGlobalString('SUPPORTCREDITS_TOKEN_TTL_DAYS', '30');
    if ($ttl_days < 1 || $ttl_days > 365) $ttl_days = 30;
    $expires_ts  = dol_now() + ($ttl_days * 86400);
    $expires_str = dol_print_date($expires_ts, 'daytext');

    // Persister la date d'expiration en base
    $db->query(
        "UPDATE ".MAIN_DB_PREFIX."supportcredits_consumption
         SET date_token_expires = '".$db->idate($expires_ts)."'
         WHERE validation_token = '".$db->escape($token)."'"
    );

    // ── Destinataires ─────────────────────────────────────────────────────────
    $recipients = array();
    $sql = "SELECT c.email, TRIM(CONCAT(c.firstname, ' ', c.lastname)) AS display_name
            FROM ".MAIN_DB_PREFIX."socpeople c
            JOIN ".MAIN_DB_PREFIX."societe_contacts sc ON sc.fk_socpeople = c.rowid
            WHERE sc.fk_soc = ".$fk_soc."
              AND c.email != ''
              AND c.statut = 1
            ORDER BY sc.rowid ASC
            LIMIT 3";
    $resql = $db->query($sql);
    while ($resql && $obj = $db->fetch_object($resql)) {
        $recipients[trim($obj->email)] = trim($obj->display_name);
    }

    // Fallback : email principal du tiers
    if (empty($recipients)) {
        $r2 = $db->query("SELECT email, nom FROM ".MAIN_DB_PREFIX."societe WHERE rowid = ".$fk_soc);
        if ($r2) {
            $o2 = $db->fetch_object($r2);
            if (!empty($o2->email)) {
                $recipients[trim($o2->email)] = trim($o2->nom);
            }
        }
    }

    if (empty($recipients)) {
        dol_syslog("SupportCredits: sc_send_validation_email — aucun destinataire pour soc {$fk_soc}", LOG_WARNING);
        return false;
    }

    // ── Contenu du mail ───────────────────────────────────────────────────────
    $complexity_labels = array('simple' => 'Simple (1 crédit)', 'medium' => 'Moyen (3 crédits)', 'complex' => 'Complexe (5 crédits)');
    $cplx_label = isset($complexity_labels[$complexity]) ? $complexity_labels[$complexity] : htmlspecialchars((string)$complexity, ENT_QUOTES);

    $subject_prefix = getDolGlobalString('SUPPORTCREDITS_MAIL_PREFIX', '[inno³ Support]');
    $subject = $subject_prefix.' Validation qualification — Ticket #'.htmlspecialchars((string)$ticket->track_id, ENT_QUOTES);

    $validation_url = dol_buildpath('/supportcredits/validate_token.php', 2).'?token='.urlencode($token);

    $display_name = reset($recipients);
    $greeting     = !empty($display_name) ? 'Bonjour '.htmlspecialchars($display_name, ENT_QUOTES).',' : 'Bonjour,';

    $body = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>';
    $body .= "<div style='font-family:Arial,sans-serif;max-width:620px;margin:auto;padding:20px;color:#2c3e50'>
        <h2 style='color:#2c3e50;margin:0 0 20px'>Validation qualification de votre demande de support</h2>
        <p>{$greeting}</p>
        <p>Votre demande de support a été qualifiée par notre équipe. Voici le récapitulatif :</p>
        <table style='width:100%;border-collapse:collapse;margin:16px 0;font-size:.95em;background:#f8f9fa;border-radius:6px'>
            <tr><td style='padding:8px 14px;color:#6c757d;width:50%'>Référence</td>
                <td style='padding:8px 14px'><strong>#".htmlspecialchars((string)$ticket->track_id, ENT_QUOTES)."</strong></td></tr>
            <tr><td style='padding:8px 14px;color:#6c757d'>Sujet</td>
                <td style='padding:8px 14px'>".htmlspecialchars((string)$ticket->subject, ENT_QUOTES)."</td></tr>
            <tr><td style='padding:8px 14px;color:#6c757d'>Complexité</td>
                <td style='padding:8px 14px'><strong>".htmlspecialchars($cplx_label, ENT_QUOTES)."</strong></td></tr>
            <tr><td style='padding:8px 14px;color:#6c757d'>Carnet débité</td>
                <td style='padding:8px 14px'><code>".htmlspecialchars((string)$carnet->ref, ENT_QUOTES)."</code></td></tr>
            <tr><td style='padding:8px 14px;color:#6c757d'>Crédits consommés</td>
                <td style='padding:8px 14px'><strong style='color:#e67e22'>{$cost}</strong></td></tr>
        </table>
        <p>Pour confirmer cette qualification, cliquez sur le bouton ci-dessous :</p>
        <p style='margin:24px 0'>
            <a href='".htmlspecialchars($validation_url, ENT_QUOTES)."'
               style='background:#27ae60;color:white;padding:14px 28px;text-decoration:none;border-radius:4px;display:inline-block;font-size:1.05em'>
               Je valide la qualification
            </a>
        </p>
        <p style='font-size:.85em;color:#7f8c8d'>
            Ce lien est valable jusqu'au <strong>".htmlspecialchars($expires_str, ENT_QUOTES)."</strong>.
            Passé ce délai, la qualification sera considérée comme acceptée.
        </p>
        <hr style='margin:24px 0;border:none;border-top:1px solid #eee'>
        <p style='font-size:12px;color:#aaa'>
            inno³ — Solutions open source &amp; communs numériques<br>
            Si vous n'avez pas ouvert cette demande de support, ignorez cet email.
        </p>
    </div>";
    $body .= '</body></html>';

    $to   = implode(',', array_keys($recipients));
    $from = getDolGlobalString('MAIN_MAIL_EMAIL_FROM');
    if (empty($from)) {
        dol_syslog('SupportCredits: MAIN_MAIL_EMAIL_FROM not configured — sc_send_validation_email skipped', LOG_WARNING);
        return false;
    }

    $mail = new CMailFile($subject, $to, $from, $body, array(), array(), array(), '', '', 0, 1);
    $result = $mail->sendfile();

    dol_syslog(
        "SupportCredits: sc_send_validation_email ticket={$ticket->track_id} -> {$to} ".($result ? 'OK' : 'ERREUR'),
        LOG_INFO
    );

    return (bool)$result;
}

/**
 * Traite un POST de qualification de ticket (complexité + débit carnet).
 *
 * Lit les champs POST (complexity, custom_cost, fk_carnet,
 * require_client_validation), délègue à SupportCarnet::consume*(), envoie
 * l'éventuel mail de validation et renvoie le message à afficher.
 *
 * Chemin d'écriture unique partagé par tab_ticket.php (onglet) ET le hook
 * doActions (fiche ticket native) — ne fait PAS de redirect ni de setEventMessages,
 * c'est à l'appelant de le faire.
 *
 * @param  object $db      Instance base de données
 * @param  object $ticket  Ticket chargé (fetch() effectué, fk_soc/id renseignés)
 * @param  object $user    Utilisateur courant
 * @return array{msg:string, level:string} level = 'mesgs' (succès) ou 'errors'
 */
function sc_qualify_from_post(object $db, object $ticket, object $user): array
{
    $fk_soc               = (int) $ticket->fk_soc;
    $complexity           = GETPOST('complexity', 'alpha');
    $require_client_valid = GETPOST('require_client_validation', 'int');
    $force_carnet_id      = GETPOST('fk_carnet', 'int');
    $custom_cost          = null;

    // Whitelist : seules les valeurs connues sont acceptées
    if (!in_array($complexity, array('simple', 'medium', 'complex', 'custom'), true)) {
        return array('msg' => "Complexité invalide.", 'level' => 'errors');
    }

    // Évaluation libre : le coût provient du nombre de tickets saisi
    if ($complexity === 'custom') {
        $custom_cost = GETPOST('custom_cost', 'int');
        if ($custom_cost < 1) {
            return array('msg' => "Évaluation libre : indiquez un nombre de tickets ≥ 1.", 'level' => 'errors');
        }
    }

    if ($force_carnet_id) {
        $carnet_sel = new SupportCarnet($db);
        $carnet_sel->fetch($force_carnet_id);
        if ($carnet_sel->fk_soc != $fk_soc) {
            return array('msg' => "Ce carnet n'appartient pas à ce client.", 'level' => 'errors');
        }
        $result = SupportCarnet::consumeOnCarnet($db, $ticket->id, $complexity, $user->id, $carnet_sel, (bool) $require_client_valid, $custom_cost);
    } else {
        $result = SupportCarnet::consumeForTicket($db, $ticket->id, $complexity, $user->id, $fk_soc, (bool) $require_client_valid, $custom_cost);
    }

    if (is_array($result)) {
        $carnet = $result['carnet'];
        $msg = "Ticket qualifié : <strong>".SupportCarnet::getComplexityLabel($complexity)."</strong> — "
             . $result['cost']." ticket(s) débité(s) du carnet <strong>".$carnet->ref."</strong>. "
             . "Restant : <strong>".$carnet->getTicketsRemaining()."</strong> tickets.";
        if ($result['token']) {
            sc_send_validation_email($db, $ticket, $result);
            $msg .= " Mail de validation envoyé au client.";
        }
        return array('msg' => $msg, 'level' => 'mesgs');
    } elseif ($result == -2) {
        return array('msg' => "Complexité invalide.", 'level' => 'errors');
    } elseif ($result == -3) {
        return array('msg' => "Aucun carnet actif avec suffisamment de tickets pour ce client.", 'level' => 'errors');
    }
    return array('msg' => "Erreur lors du décompte. Vérifiez les logs Dolibarr.", 'level' => 'errors');
}

/**
 * Supprime TOUTES les consommations d'un ticket et restitue les crédits au(x)
 * carnet(s) — point d'entrée unique de la « re-qualification » (on remplace le
 * débit existant par un nouveau).
 *
 * Pour chaque consommation : si elle était réellement débitée
 * (client_validated = 1 et note ne contenant pas « sans débit »), on rend le
 * coût au carnet (GREATEST pour ne jamais passer sous 0) et on réactive le
 * carnet s'il était passé EXHAUSTED. Puis on supprime la ligne.
 *
 * NE FAIT PAS de begin()/commit() : l'appelant DOIT envelopper l'opération
 * complète (restitution + nouveau débit) dans une transaction pour garantir
 * l'atomicité (rollback si le nouveau débit échoue → l'ancien est préservé).
 *
 * @param  object $db         Instance base de données
 * @param  int    $fk_ticket  ID ticket Dolibarr
 * @return int  Nombre de consommations supprimées (-1 sur erreur SQL)
 */
function sc_restore_and_delete_consumptions(object $db, int $fk_ticket): int
{
    if ($fk_ticket <= 0) return 0;

    $sql = "SELECT rowid, fk_carnet, tickets_cost, client_validated, note
            FROM ".MAIN_DB_PREFIX."supportcredits_consumption
            WHERE fk_ticket = ".(int)$fk_ticket;
    $res = $db->query($sql);
    if (!$res) {
        dol_syslog('SupportCredits sc_restore_and_delete: SELECT failed: '.$db->lasterror(), LOG_ERR);
        return -1;
    }

    $rows = array();
    while ($o = $db->fetch_object($res)) $rows[] = $o;
    if (empty($rows)) return 0;

    foreach ($rows as $o) {
        $no_debit_note = (strpos($o->note ?? '', 'sans débit') !== false);
        if ($o->client_validated && !$no_debit_note) {
            $r_upd = $db->query("UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                        SET tickets_used = GREATEST(0, tickets_used - ".(int)$o->tickets_cost."),
                            status = CASE WHEN status = ".SupportCarnet::STATUS_EXHAUSTED."
                                         THEN ".SupportCarnet::STATUS_ACTIVE." ELSE status END
                        WHERE rowid = ".(int)$o->fk_carnet);
            if (!$r_upd) {
                dol_syslog('SupportCredits sc_restore_and_delete: UPDATE failed: '.$db->lasterror(), LOG_ERR);
                return -1;
            }
        }
    }

    $r_del = $db->query("DELETE FROM ".MAIN_DB_PREFIX."supportcredits_consumption
                         WHERE fk_ticket = ".(int)$fk_ticket);
    if (!$r_del) {
        dol_syslog('SupportCredits sc_restore_and_delete: DELETE failed: '.$db->lasterror(), LOG_ERR);
        return -1;
    }

    return count($rows);
}


/**
 * Affiche la barre de navigation secondaire SupportCredits.
 *
 * Cette barre (3 onglets) s'affiche sous la bannière native Dolibarr sur toutes
 * les pages contextuelles d'un tiers : vue d'ensemble, carnets, relevé mensuel.
 * Elle remplace les onglets ad hoc qui étaient injectés dans societe_prepare_head(),
 * permettant de garder un niveau 1 stable (onglet "SupportCredits" toujours actif).
 *
 * Parcours utilisateur :
 *   Fiche tiers → [SupportCredits] → [Vue d'ensemble | Carnets | Relevé mensuel]
 *
 * @param  int    $socid    rowid du tiers
 * @param  string $active   Onglet actif : 'overview' | 'carnets' | 'releve'
 * @param  int    $year     Année pour le lien relevé (0 = mois courant)
 * @param  int    $month    Mois pour le lien relevé (0 = mois courant)
 * @return void
 */
function sc_subnav_html(int $socid, string $active = 'overview', int $year = 0, int $month = 0): void
{
    $y = $year  ?: (int)date('Y');
    $m = $month ?: (int)date('m');

    $tabs = array(
        'overview' => array(
            'label' => '<span class="fas fa-chart-bar"></span> Vue d\'ensemble',
            'url'   => dol_buildpath('/supportcredits/tab_thirdparty.php', 1).'?socid='.$socid,
        ),
        'carnets' => array(
            'label' => '<span class="fas fa-clipboard-list"></span> Carnets',
            'url'   => dol_buildpath('/supportcredits/client_view.php', 1).'?socid='.$socid.'&tab=carnets',
        ),
        'releve' => array(
            'label' => '<span class="fas fa-chart-line"></span> Relevé mensuel',
            'url'   => dol_buildpath('/supportcredits/rapport_mensuel.php', 1).'?socid='.$socid.'&year='.$y.'&month='.$m,
        ),
    );

    print '<div style="margin:12px 0 18px;display:flex;gap:4px;border-bottom:2px solid #dee2e6;padding-bottom:0">';
    foreach ($tabs as $key => $tab) {
        $is_active = ($key === $active);
        $style_base = 'display:inline-block;padding:8px 18px;text-decoration:none;font-size:.9em;'
                    . 'border-radius:4px 4px 0 0;border:1px solid transparent;margin-bottom:-2px;';
        if ($is_active) {
            $style = $style_base
                   . 'background:#fff;border-color:#dee2e6 #dee2e6 #fff;'
                   . 'color:#2c3e50;font-weight:600;border-bottom-color:#fff;';
        } else {
            $style = $style_base
                   . 'background:#f8f9fa;border-color:transparent;'
                   . 'color:#495057;';
        }
        print '<a href="'.dol_escape_htmltag($tab['url']).'" style="'.$style.'">'.$tab['label'].'</a>';
    }
    print '</div>'."
";
}


/**
 * Génère un lien de tri pour la vue liste clients (client_view.php).
 * Produit une URL GET en préservant les paramètres existants sauf socid/tab.
 *
 * @param  string $col           Clé de colonne cible
 * @param  string $label         Libellé à afficher
 * @param  string $current_sort  Colonne actuellement triée
 * @param  string $current_order Ordre actuel (ASC|DESC)
 * @param  string $toggle        Ordre inversé pour ce lien
 * @return string HTML du lien
 */
function sc_sort_link_cv(string $col, string $label, string $current_sort, string $current_order, string $toggle): string
{
    $dir  = ($col === $current_sort) ? $toggle : 'DESC';
    $url  = dol_buildpath('/supportcredits/client_view.php', 1) . '?sortfield=' . urlencode($col) . '&sortorder=' . $dir;
    $icon = ($col === $current_sort)
          ? ' <span style="font-size:0.7em;color:#aaa">' . ($current_order === 'ASC' ? '▲' : '▼') . '</span>'
          : '';
    return '<a href="' . dol_escape_htmltag($url) . '" style="color:inherit;text-decoration:none">'
         . dol_escape_htmltag($label) . $icon . '</a>';
}

/**
 * Génère un lien de tri pour la liste des carnets d'un client (client_view.php).
 *
 * @param  int    $socid         ID du tiers
 * @param  string $col           Clé de colonne cible
 * @param  string $label         Libellé
 * @param  string $current_sort  Colonne actuellement triée
 * @param  string $current_order Ordre actuel (ASC|DESC)
 * @param  string $toggle        Ordre inversé
 * @return string HTML du lien
 */
function sc_sort_link_carnet(int $socid, string $col, string $label, string $current_sort, string $current_order, string $toggle): string
{
    $dir  = ($col === $current_sort) ? $toggle : 'ASC';
    $url  = dol_buildpath('/supportcredits/client_view.php', 1) . '?socid=' . $socid
          . '&tab=carnets&sortfield_c=' . urlencode($col) . '&sortorder_c=' . $dir;
    $icon = ($col === $current_sort)
          ? ' <span style="font-size:0.7em;color:#aaa">' . ($current_order === 'ASC' ? '▲' : '▼') . '</span>'
          : '';
    return '<a href="' . dol_escape_htmltag($url) . '" style="color:inherit;text-decoration:none">'
         . dol_escape_htmltag($label) . $icon . '</a>';
}

/**
 * Génère un lien de tri pour la liste principale (list.php).
 *
 * @param  string $col       Colonne cible
 * @param  string $label     Libellé
 * @param  string $cur_sort  Colonne actuellement triée
 * @param  string $cur_order Ordre actuel (ASC|DESC)
 * @param  array  $params    Paramètres GET supplémentaires à préserver
 * @return string HTML du lien
 */
function sc_lst_sort_link(string $col, string $label, string $cur_sort, string $cur_order, array $params): string
{
    $arrow  = ($cur_sort === $col) ? ($cur_order === 'ASC' ? ' ▲' : ' ▼') : '';
    $toggle = ($cur_sort === $col && $cur_order === 'ASC') ? 'DESC' : 'ASC';
    $url    = dol_buildpath('/supportcredits/list.php', 1).'?'
            . http_build_query(array_merge($params, array('sortfield' => $col, 'sortorder' => $toggle)));
    return '<a href="' . dol_escape_htmltag($url) . '" style="color:inherit;text-decoration:none">'
           . dol_escape_htmltag($label) . $arrow . '</a>';
}

/**
 * Affiche un bloc d'alertes tabulaire dans la liste (list.php).
 * Affiche une section avec titre, icône et tableau uniquement si des résultats existent.
 *
 * @param  object $db         Instance base de données
 * @param  string $sql        Requête SQL retournant : rowid, ref, fk_soc, soc_name, remaining, tickets_total, [days_left|tickets_used]
 * @param  string $title      Titre de la section
 * @param  string $icon       Emoji ou caractère icône
 * @param  string $col_header En-tête de la colonne métrique (ex: "Expiration", "Consommé")
 * @return void
 */
function sc_lst_alert_block(object $db, string $sql, string $title, string $icon, string $col_header): void
{
    $rs = $db->query($sql);
    if (!$rs) {
        dol_syslog('SupportCredits list alerts: ' . $db->lasterror(), LOG_ERR);
        return;
    }
    $rows = array();
    while ($o = $db->fetch_object($rs)) {
        $rows[] = $o;
    }
    if (empty($rows)) {
        return;
    }

    print '<h4 style="margin:20px 0 8px;color:#2c3e50">'
        . $icon . ' ' . dol_escape_htmltag($title)
        . ' <span style="font-size:.8em;background:#eee;padding:1px 8px;border-radius:10px">'
        . count($rows) . '</span></h4>';
    print '<table class="noborder centpercent">'
        . '<tr class="liste_titre">'
        . '<th>Client</th><th>R&eacute;f&eacute;rence</th>'
        . '<th class="center">Restants</th>'
        . '<th class="center">' . dol_escape_htmltag($col_header) . '</th>'
        . '<th class="center">Action</th></tr>';

    foreach ($rows as $row) {
        $rem = max(0, (int)$row->remaining);
        print '<tr class="oddeven">';
        print '<td><a href="' . DOL_URL_ROOT . '/societe/card.php?socid=' . (int)$row->fk_soc . '">'
            . dol_escape_htmltag((string)$row->soc_name) . '</a></td>';
        print '<td><a href="' . dol_buildpath('/supportcredits/card.php', 1).'?id=' . (int)$row->rowid . '">'
            . dol_escape_htmltag((string)$row->ref) . '</a></td>';
        print '<td class="center"><strong>' . $rem . '</strong>/' . (int)$row->tickets_total . '</td>';
        if (isset($row->days_left) && $row->days_left !== null) {
            $dl  = (int)$row->days_left;
            $clr = $dl <= 0 ? '#c0392b' : ($dl <= 30 ? '#e67e22' : '#555');
            print '<td class="center" style="color:' . $clr . ';font-weight:bold">'
                . ($dl <= 0 ? 'P&eacute;rim&eacute;' : $dl . ' j') . '</td>';
        } else {
            $pct = isset($row->tickets_total) && $row->tickets_total > 0
                 ? round((int)$row->tickets_used * 100 / (int)$row->tickets_total) : 0;
            print '<td class="center"><strong style="color:#e74c3c">' . $pct . '%</strong></td>';
        }
        print '<td class="center"><a href="' . dol_buildpath('/supportcredits/card.php', 1).'?id='
            . (int)$row->rowid . '" class="butActionSmall">Voir</a></td>';
        print '</tr>';
    }
    print '</table>';
}

/**
 * Envoie le relevé mensuel de consommation par email au client.
 *
 * Filtre sur la date de qualification (référence facturation).
 * Destinataires : contacts actifs du tiers en priorité, sinon email principal du tiers.
 *
 * @param  object $db     Instance base de données
 * @param  int    $fk_soc rowid du tiers
 * @param  int    $year   Année
 * @param  int    $month  Mois (1–12)
 * @return true|0|int    true=OK, 0=aucune consommation ce mois, -1=erreur (pas de destinataire ou envoi échoué)
 */
function sc_send_monthly_report(object $db, int $fk_soc, int $year, int $month)
{
    require_once DOL_DOCUMENT_ROOT.'/core/class/CMailFile.class.php';

    $month_names = array(
        1=>'Janvier', 2=>'Février',  3=>'Mars',      4=>'Avril',
        5=>'Mai',     6=>'Juin',     7=>'Juillet',   8=>'Août',
        9=>'Septembre',10=>'Octobre',11=>'Novembre', 12=>'Décembre',
    );
    $month_label = $month_names[$month] . ' ' . $year;
    $date_start  = sprintf('%04d-%02d-01', $year, $month);
    $date_end    = date('Y-m-t', mktime(0, 0, 0, $month, 1, $year));

    // Consommations du mois (filtre date de qualification — référence facturation)
    $sql = "SELECT con.tickets_cost, con.complexity, con.date_qualify,
                   t.track_id, t.subject,
                   c.ref as carnet_ref
            FROM ".MAIN_DB_PREFIX."supportcredits_consumption con
            JOIN ".MAIN_DB_PREFIX."supportcredits_carnet c ON c.rowid = con.fk_carnet
            JOIN ".MAIN_DB_PREFIX."ticket t ON t.rowid = con.fk_ticket
            WHERE c.fk_soc = ".$fk_soc."
              AND DATE(con.date_qualify) BETWEEN '".$db->escape($date_start)."' AND '".$db->escape($date_end)."'
            ORDER BY con.date_qualify ASC";

    $resql      = $db->query($sql);
    $rows       = array();
    $total_cost = 0;
    if ($resql) {
        while ($o = $db->fetch_object($resql)) {
            $rows[]      = $o;
            $total_cost += (int)$o->tickets_cost;
        }
    }

    if (empty($rows)) return 0;

    // Récapitulatif carnets actifs
    $recap_html = sc_build_carnets_recap_html($db, $fk_soc);

    // Construction des lignes HTML
    $complexity_labels = array('simple' => 'Simple', 'medium' => 'Moyen', 'complex' => 'Complexe');
    $rows_html = '';
    foreach ($rows as $r) {
        $date_str   = dol_print_date($db->jdate($r->date_qualify), 'day');
        $cplx       = $complexity_labels[$r->complexity] ?? htmlspecialchars((string)$r->complexity, ENT_QUOTES);
        $rows_html .= "<tr>"
            . "<td style='padding:6px 10px;border-bottom:1px solid #f0f0f0'>" . htmlspecialchars((string)$date_str, ENT_QUOTES) . "</td>"
            . "<td style='padding:6px 10px;border-bottom:1px solid #f0f0f0'><code>" . htmlspecialchars((string)$r->track_id, ENT_QUOTES) . "</code></td>"
            . "<td style='padding:6px 10px;border-bottom:1px solid #f0f0f0'>" . htmlspecialchars((string)$r->subject, ENT_QUOTES) . "</td>"
            . "<td style='padding:6px 10px;border-bottom:1px solid #f0f0f0;text-align:center'>" . htmlspecialchars($cplx, ENT_QUOTES) . "</td>"
            . "<td style='padding:6px 10px;border-bottom:1px solid #f0f0f0;text-align:center;font-weight:bold;color:#e67e22'>-" . (int)$r->tickets_cost . "</td>"
            . "</tr>";
    }

    $subject_prefix = getDolGlobalString('SUPPORTCREDITS_MAIL_PREFIX', '[inno³ Support]');
    $subject        = "{$subject_prefix} Rapport d'activité support — {$month_label}";
    $body           = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>';
    $body          .= "<div style='font-family:Arial,sans-serif;max-width:640px;margin:auto;padding:20px'>
        <h2 style='color:#2c3e50;margin:0 0 16px'>Rapport d'activit&eacute; support &mdash; {$month_label}</h2>
        <p>Bonjour,</p>
        <p>Voici le r&eacute;capitulatif de vos demandes de support pour le mois de <strong>{$month_label}</strong>.</p>
        <div style='background:#fff3cd;border-radius:6px;padding:12px 16px;margin:16px 0;display:inline-block'>
            <span style='font-size:1.5em;font-weight:bold;color:#856404'>{$total_cost}</span>
            <span style='color:#856404'> cr&eacute;dit(s) consomm&eacute;(s) ce mois</span>
        </div>
        <table style='width:100%;border-collapse:collapse;font-size:.9em;margin:16px 0'>
            <tr style='background:#f8f9fa'>
                <th style='padding:8px 10px;text-align:left;border-bottom:2px solid #dee2e6'>Date</th>
                <th style='padding:8px 10px;text-align:left;border-bottom:2px solid #dee2e6'>R&eacute;f.</th>
                <th style='padding:8px 10px;text-align:left;border-bottom:2px solid #dee2e6'>Sujet</th>
                <th style='padding:8px 10px;text-align:center;border-bottom:2px solid #dee2e6'>Complexit&eacute;</th>
                <th style='padding:8px 10px;text-align:center;border-bottom:2px solid #dee2e6'>Co&ucirc;t</th>
            </tr>
            {$rows_html}
            <tr style='background:#f8f9fa;font-weight:bold'>
                <td colspan='4' style='padding:8px 10px;text-align:right'>Total</td>
                <td style='padding:8px 10px;text-align:center;color:#e67e22'>-{$total_cost}</td>
            </tr>
        </table>
        {$recap_html}
        <p style='margin-top:20px'>Pour toute question, n'h&eacute;sitez pas &agrave; nous contacter.</p>
        <hr style='margin-top:28px'>
        <p style='font-size:12px;color:#888'>inno&sup3; &mdash; Solutions open source &amp; communs num&eacute;riques</p>
    </div>";
    $body .= '</body></html>';

    // Destinataires : contacts actifs du tiers en priorité (max 3), sinon email principal
    $recipients = array();
    $sql2 = "SELECT c.email FROM ".MAIN_DB_PREFIX."socpeople c
             JOIN ".MAIN_DB_PREFIX."societe_contacts sc ON sc.fk_socpeople = c.rowid
             WHERE sc.fk_soc = ".$fk_soc." AND c.email != '' AND c.statut = 1 LIMIT 3";
    $r2   = $db->query($sql2);
    while ($r2 && $o2 = $db->fetch_object($r2)) {
        $recipients[] = trim($o2->email);
    }
    if (empty($recipients)) {
        $r3 = $db->query("SELECT email FROM ".MAIN_DB_PREFIX."societe WHERE rowid = ".$fk_soc);
        $o3 = $r3 ? $db->fetch_object($r3) : null;
        if ($o3 && !empty(trim($o3->email))) $recipients[] = trim($o3->email);
    }
    if (empty($recipients)) {
        dol_syslog("SupportCredits: sc_send_monthly_report — aucun destinataire pour soc {$fk_soc}", LOG_WARNING);
        return -1;
    }

    $to     = implode(',', array_unique($recipients));
    $from   = getDolGlobalString('MAIN_MAIL_EMAIL_FROM');
    if (empty($from)) {
        dol_syslog('SupportCredits: MAIN_MAIL_EMAIL_FROM not configured — rapport mensuel skipped', LOG_WARNING);
        return -1;
    }
    $mail   = new CMailFile($subject, $to, $from, $body, array(), array(), array(), '', '', 0, 1);
    $result = $mail->sendfile();

    dol_syslog("SupportCredits: rapport mensuel {$month_label} -> {$to} " . ($result ? 'OK' : 'ERREUR'), LOG_INFO);
    return $result ? true : -1;
}

/**
 * Construit le HTML du tableau récapitulatif de tous les carnets actifs d'un tiers.
 * Utilisé dans les notifications email et les rapports.
 *
 * @param  object $db      Objet base de données Dolibarr
 * @param  int    $fk_soc  rowid du tiers
 * @return string HTML (vide si aucun carnet actif)
 */
function sc_build_carnets_recap_html(object $db, int $fk_soc): string
{
    dol_include_once('/supportcredits/class/supportcarnet.class.php');

    $sql = "SELECT ref, tickets_total, tickets_used,
                   (tickets_total - tickets_used) AS remaining,
                   date_end,
                   DATEDIFF(date_end, CURDATE()) AS days_left
            FROM ".MAIN_DB_PREFIX."supportcredits_carnet
            WHERE fk_soc = ".$fk_soc."
              AND status = ".SupportCarnet::STATUS_ACTIVE."
              AND date_end >= CURDATE()
            ORDER BY date_end ASC";

    $resql = $db->query($sql);
    if (!$resql) return '';

    $rows = array();
    while ($o = $db->fetch_object($resql)) $rows[] = $o;
    if (empty($rows)) return '';

    $total = 0;
    foreach ($rows as $r) $total += max(0, (int)$r->remaining);
    if (count($rows) == 1 && (int)$rows[0]->tickets_total == $total) {
        // Seul carnet, vient d'être activé → pas besoin du récap (c'est le même)
        return '';
    }

    $clr_t = $total > 5 ? '#155724' : ($total > 0 ? '#856404' : '#721c24');
    $bg_t  = $total > 5 ? '#d4edda' : ($total > 0 ? '#fff3cd' : '#f8d7da');

    $h  = "<div style='margin-top:24px;border-top:2px solid #dee2e6;padding-top:16px'>";
    $h .= "<h3 style='color:#2c3e50;margin:0 0 12px;font-size:1em'>R&eacute;capitulatif de vos carnets actifs</h3>";
    $h .= "<div style='background:{$bg_t};border-radius:6px;padding:10px 14px;margin-bottom:12px;"
        . "display:flex;align-items:center;gap:12px'>"
        . "<span style='font-size:1.6em;font-weight:bold;color:{$clr_t}'>{$total}</span>"
        . "<span style='color:{$clr_t}'>tickets disponibles au total</span></div>";
    $h .= "<table style='width:100%;border-collapse:collapse;font-size:0.9em'>";
    $h .= "<tr style='background:#f8f9fa'>"
        . "<th style='text-align:left;padding:7px 10px;border-bottom:1px solid #dee2e6'>R&eacute;f&eacute;rence</th>"
        . "<th style='text-align:center;padding:7px 10px;border-bottom:1px solid #dee2e6'>Restants</th>"
        . "<th style='text-align:center;padding:7px 10px;border-bottom:1px solid #dee2e6'>Total</th>"
        . "<th style='text-align:right;padding:7px 10px;border-bottom:1px solid #dee2e6'>Expire le</th>"
        . "</tr>";

    foreach ($rows as $r) {
        $rem    = max(0, (int)$r->remaining);
        $dl     = (int)$r->days_left;
        $expiry = dol_print_date(dol_stringtotime((string)$r->date_end), 'day');
        $r_clr  = $rem > 5 ? '#155724' : ($rem > 0 ? '#856404' : '#721c24');
        $e_clr  = $dl <= 30 ? '#721c24' : ($dl <= 60 ? '#856404' : '#495057');
        $e_suf  = ($dl >= 0 && $dl <= 90) ? " ({$dl}j)" : '';
        $pct    = $r->tickets_total > 0 ? round((int)$r->tickets_used * 100 / $r->tickets_total) : 0;
        $bclr   = $pct < 75 ? '#28a745' : ($pct < 90 ? '#fd7e14' : '#dc3545');
        $bar    = "<div style='background:#e9ecef;border-radius:3px;height:6px;margin-top:4px'>"
                . "<div style='background:{$bclr};width:{$pct}%;height:6px;border-radius:3px'></div></div>";
        $h .= "<tr style='background:#fff'>"
            . "<td style='padding:7px 10px;border-bottom:1px solid #f0f0f0'>"
            . "<strong>" . htmlspecialchars((string)$r->ref, ENT_QUOTES) . "</strong>{$bar}</td>"
            . "<td style='text-align:center;padding:7px 10px;border-bottom:1px solid #f0f0f0;"
            . "font-weight:bold;color:{$r_clr};font-size:1.1em'>{$rem}</td>"
            . "<td style='text-align:center;padding:7px 10px;border-bottom:1px solid #f0f0f0;color:#6c757d'>"
            . (int)$r->tickets_total . "</td>"
            . "<td style='text-align:right;padding:7px 10px;border-bottom:1px solid #f0f0f0;"
            . "color:{$e_clr}'>{$expiry}{$e_suf}</td>"
            . "</tr>";
    }
    $h .= "</table></div>";
    return $h;
}

/**
 * Construit le tableau de navigation (head) pour une page liée à un tiers :
 * onglets natifs Dolibarr (fiche tiers) + nos onglets SupportCredits injectés.
 *
 * Requiert que company.lib.php soit déjà chargé (via require_once avant llxHeader).
 *
 * @param  Societe $soc       Objet tiers déjà chargé (fetch() effectué)
 * @param  string  $active    Clé de l'onglet actif : 'carnets' | 'releve'
 * @param  int     $year      Année pour le lien relevé mensuel (0 = mois courant)
 * @param  int     $month     Mois pour le lien relevé mensuel (0 = mois courant)
 * @return array              Tableau compatible dol_get_fiche_head()
 */
function sc_societe_head(object $soc): array
{
    // Retourne le head natif Dolibarr pour un tiers.
    // L'onglet SupportCredits (supportcredits_tab) est déjà enregistré
    // dans modSupportCredits via $this->tabs[] — Dolibarr l'ajoute automatiquement.
    // Cette fonction expose uniquement les onglets natifs sans en ajouter d'autres
    // car la navigation interne SupportCredits est gérée par sc_subnav_html().
    return societe_prepare_head($soc);
}

/**
 * Affiche la bannière native Dolibarr d'une fiche tiers (dol_banner_tab).
 * Factorise le pattern répétitif des pages liées à un tiers.
 *
 * @param  Societe $soc     Objet tiers déjà chargé
 * @param  string  $active  Onglet actif passé à dol_get_fiche_head()
 * @param  string  $tab     Clé d'onglet SupportCredits actif
 * @param  int     $year    Année pour construction head (0 = courant)
 * @param  int     $month   Mois pour construction head (0 = courant)
 * @return void             Affiche directement le head + banner + fiche_end
 */
function sc_print_societe_banner(object $soc): void
{
    global $langs;

    $head     = sc_societe_head($soc);
    $linkback = '<a href="'.DOL_URL_ROOT.'/societe/list.php?restore_lastsearch_values=1">'
              . $langs->trans('BackToList').'</a>';

    // L'onglet actif est toujours 'supportcredits_tab' (enregistré via $this->tabs[]).
    // La navigation interne (Vue d'ensemble / Carnets / Relevé) est gérée par sc_subnav_html().
    print dol_get_fiche_head($head, 'supportcredits_tab', $langs->trans('ThirdParty'), -1, 'company');
    dol_banner_tab($soc, 'socid', $linkback, 1, 'rowid', 'nom', '');
    print dol_get_fiche_end();
}

/**
 * Prepare array of tabs for SupportCredits admin pages
 *
 * @return array Array of tabs
 */
function supportcreditsAdminPrepareHead()
{
    global $langs, $conf;

    $langs->load('supportcredits@supportcredits');

    $h = 0;
    $head = array();

    $head[$h][0] = dol_buildpath('/supportcredits/admin/setup.php', 1);
    $head[$h][1] = $langs->trans('Settings');
    $head[$h][2] = 'settings';
    $h++;

    complete_head_from_modules($conf, $langs, null, $head, $h, 'supportcreditsadmin');

    return $head;
}
