<?php
/* Copyright (C) 2026 inno³ <hello@inno3.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Librairie commune aux modules inno³ pour Dolibarr
 *
 * Fournit des helpers partagés pour : bootstrap, AJAX JSON, CSRF, data bridge PHP→JS, log.
 *
 * Chaque fonction est protégée par un garde if (!function_exists()) afin que
 * deux copies de cette lib puissent être incluses dans la même requête sans
 * fatal "Cannot redeclare function" (cas cross-module inno3dashboard↔meetingnotes).
 * Un garde de fichier (defined()/return) ne suffit PAS : les déclarations de
 * fonctions de premier niveau sont liées à la compilation, avant l'exécution du
 * return. Voir inno3_security.lib.php qui suit le même schéma.
 *
 * @package    inno3-modules
 * @copyright  2024-2026 inno³ <https://inno3.fr>
 * @license    GPLv3
 */

defined('SYSPATH') or define('SYSPATH', '1'); // Anti-direct-access

if (!defined('DOL_DOCUMENT_ROOT')) {
    die('This file cannot be included directly');
}

/**
 * Génère un attribut HTML data-* depuis un tableau de variables PHP.
 *
 * Exemple :
 *   echo inno3_data_bridge('mymodule-data', ['url' => $url, 'id' => $id]);
 *   // → <div id="mymodule-data" data-url="..." data-id="..." style="display:none"></div>
 *
 * @param string $elementId  ID de l'élément HTML conteneur
 * @param array  $vars       Tableau associatif clé→valeur
 * @return string            HTML div avec data-* attributes
 */
if (!function_exists('inno3_data_bridge')) {
    function inno3_data_bridge(string $id, array $vars): string
    {
        $attrs = ' id="' . dol_escape_htmltag($id) . '"';
        foreach ($vars as $key => $value) {
            $dataKey = 'data-' . preg_replace('/[^a-z0-9-]/', '-', strtolower((string) $key));
            // JSON-encode arrays/objects, scalar values as-is
            $encoded = (is_array($value) || is_object($value))
                ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : (string) $value;
            $attrs .= ' ' . $dataKey . '="' . dol_escape_htmltag($encoded) . '"';
        }
        return '<div' . $attrs . ' style="display:none"></div>' . "\n";
    }
}

/**
 * Envoie une réponse JSON pour les endpoints AJAX inno³.
 *
 * Gère automatiquement le Content-Type, le code HTTP, et termine l'exécution.
 * Si $success = true et que $data est un tableau, ajoute automatiquement la clé 'success'.
 *
 * @param mixed $data      Données à encoder en JSON (array ou objet)
 * @param int   $httpCode  Code HTTP (200, 400, 403, 404, 500)
 * @param bool  $success   Si true et $data tableau, ajoute la clé 'success' => true/false (selon code)
 * @return void            (die() après envoi)
 */
if (!function_exists('inno3_ajax_response')) {
    function inno3_ajax_response($data, int $httpCode = 200, bool $success = false): void
    {
        http_response_code($httpCode);
        header('Content-Type: application/json; charset=utf-8');
        // Disable caching for AJAX responses
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');

        if ($success && is_array($data)) {
            $data['success'] = ($httpCode >= 200 && $httpCode < 300);
        }

        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

/**
 * Vérifie le token CSRF pour les requêtes AJAX POST.
 *
 * En cas d'échec, renvoie une réponse JSON 403 et termine l'exécution.
 *
 * @param bool $dieOnFail  Si true (défaut), envoie 403 et die(). Si false, retourne bool.
 * @return bool            true si token valide, false sinon (si $dieOnFail = false)
 */
if (!function_exists('inno3_check_csrf')) {
    function inno3_check_csrf($dieOnFail = true)
    {
        $token = GETPOST('token', 'alpha');
        if (empty($token) || !verifCsrfToken($token)) {
            if ($dieOnFail) {
                inno3_ajax_response(array('error' => 'Invalid CSRF token'), 403);
            }
            return false;
        }
        return true;
    }
}

/**
 * Vérifie le token CSRF passé en argument pour les requêtes AJAX POST.
 *
 * Variante de inno3_check_csrf() qui accepte le token directement en paramètre
 * (utile quand le token vient d'un header HTTP ou d'une source autre que POST).
 * En cas d'échec, renvoie une réponse JSON 403 et termine l'exécution.
 *
 * @param string $token  Token à valider
 * @return void          (die() sur échec)
 */
if (!function_exists('inno3_csrf_check')) {
    function inno3_csrf_check(string $token): void
    {
        if (empty($token) || !verifCsrfToken($token)) {
            inno3_ajax_response(array('error' => 'Invalid CSRF token', 'success' => false), 403);
        }
    }
}

/**
 * Log structuré pour les modules inno³.
 *
 * Préfixe automatiquement le message avec le nom du module.
 * Exemple : inno3_log('meetingnotes', LOG_WARNING, 'Import failed', ['pad' => $padUrl]);
 *
 * @param string $module   Nom du module (ex: 'meetingnotes', 'kanboardlink')
 * @param int    $level    Niveau de log (LOG_DEBUG, LOG_INFO, LOG_WARNING, LOG_ERR)
 * @param string $message  Message de log
 * @param array  $context  Contexte additionnel (clé→valeur, ajouté en fin de message)
 * @return void
 */
if (!function_exists('inno3_log')) {
    function inno3_log(string $module, int $level, string $message, array $context = []): void
    {
        $prefix = strtolower($module) . ': ';
        $msg = $prefix . $message;
        if (!empty($context)) {
            $parts = array();
            foreach ($context as $k => $v) {
                $parts[] = $k . '=' . (is_scalar($v) ? (string) $v : json_encode($v));
            }
            $msg .= ' [' . implode(', ', $parts) . ']';
        }
        dol_syslog($msg, $level);
    }
}

/**
 * Retourne la valeur d'une constante Dolibarr avec fallback.
 *
 * Alias de getDolGlobalString() avec log si la constante est vide et requise.
 *
 * @param string $constName   Nom de la constante Dolibarr
 * @param string $default     Valeur par défaut si constante vide
 * @param string $module      Nom du module (pour le log)
 * @param bool   $required    Si true, log un warning si la constante est vide
 * @return string             Valeur de la constante ou $default
 */
if (!function_exists('inno3_get_config')) {
    function inno3_get_config($constName, $default = '', $module = '', $required = false)
    {
        $value = getDolGlobalString($constName, $default);
        if ($required && empty($value)) {
            $mod = $module ?: 'inno3';
            inno3_log($mod, LOG_WARNING, "Configuration manquante : $constName non défini");
        }
        return $value;
    }
}

/**
 * Vérifie que l'utilisateur a le droit requis, sinon renvoie 403 (AJAX) ou redirige.
 *
 * @param object $user       Objet utilisateur Dolibarr
 * @param string $module     Nom du module (ex: 'meetingnotes')
 * @param string $right      Droit requis (ex: 'read', 'write', 'delete')
 * @param bool   $isAjax     Si true, renvoie JSON 403. Si false, accessforbidden().
 * @return void
 */
if (!function_exists('inno3_check_right')) {
    function inno3_check_right($user, $module, $right, $isAjax = false)
    {
        if (!$user->hasRight($module, $right)) {
            if ($isAjax) {
                inno3_ajax_response(array('error' => 'Access denied'), 403);
            } else {
                accessforbidden();
            }
        }
    }
}
