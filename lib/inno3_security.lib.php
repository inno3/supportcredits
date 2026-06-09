<?php
/* Copyright (C) 2026 inno³ <hello@inno3.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Helpers de sécurité partagés entre les modules inno³ pour Dolibarr
 *
 * Ce fichier est la SOURCE CANONIQUE de inno3_validate_url_scheme(),
 * inno3_no_private_ip() et inno3_mask_secret().
 *
 * Il est copié automatiquement dans chaque module par deploy.sh avant
 * la construction du ZIP. Les modules embarquent la copie pour fonctionner
 * en mode standalone (DoliStore / installation manuelle).
 *
 * NE PAS modifier les copies dans les lib/ de chaque module :
 * modifier CE fichier, puis lancer deploy.sh.
 *
 * @package    inno3-modules
 * @copyright  2026 inno³ <hello@inno3.fr>
 * @license    GPL-3.0-or-later
 */

// Anti-direct-access
if (!defined('DOL_DOCUMENT_ROOT') && !defined('SYSPATH')) {
    die('This file cannot be included directly');
}

/**
 * Validate that a URL uses the http:// or https:// scheme.
 *
 * Prevents SSRF attacks via non-HTTP schemes (file://, gopher://, dict://,
 * ldap://, ftp://, data:, etc.). Returns true if the URL is empty (not
 * required) or uses a safe scheme.
 *
 * Call before any curl_init() or WebDAV operation on user-supplied URLs.
 *
 * @param  string $url  URL to validate (may be empty)
 * @return bool  true if safe (empty or http/https), false if dangerous scheme
 */
if (!function_exists('inno3_validate_url_scheme')) {
    function inno3_validate_url_scheme($url)
    {
        return empty($url) || (bool) preg_match('#^https?://#i', $url);
    }
}


/**
 * Validate that a URL host is not a loopback or link-local address.
 *
 * Domain names always pass (no DNS resolution is performed, to avoid hangs).
 * RFC-1918 private ranges (10.x, 172.16-31.x, 192.168.x) are intentionally
 * allowed because internal services (Kanboard, Nextcloud, HedgeDoc…) often
 * run on a LAN.
 *
 * Blocked literal IPs:
 *  - 127.0.0.0/8      IPv4 loopback
 *  - 0.0.0.0          all-zeros
 *  - 169.254.0.0/16   link-local / cloud metadata (AWS, GCP, Azure IMDS)
 *  - ::1              IPv6 loopback
 *  - fe80::/10        IPv6 link-local
 *
 * Combine with inno3_validate_url_scheme() for full layered SSRF defence.
 *
 * @param  string $url  URL to validate (may be empty)
 * @return bool  true if safe, false if loopback/link-local IP or malformed URL
 */
if (!function_exists('inno3_no_private_ip')) {
    function inno3_no_private_ip($url)
    {
        if (empty($url)) {
            return true;
        }
        $host = parse_url($url, PHP_URL_HOST);
        if ($host === false || $host === null || $host === "") {
            return false; // Malformed URL
        }
        // Strip IPv6 brackets: [::1] → ::1
        if (isset($host[0]) && $host[0] === "[") {
            $host = trim($host, "[]");
        }
        // Not a literal IP (i.e. a hostname) — pass through without DNS lookup
        if (!filter_var($host, FILTER_VALIDATE_IP)) {
            return true;
        }
        // IPv4 checks
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            if ($host === "0.0.0.0") {
                return false; // all-zeros
            }
            if (strncmp($host, "127.", 4) === 0) {
                return false; // loopback 127.0.0.0/8
            }
            if (strncmp($host, "169.254.", 8) === 0) {
                return false; // link-local / cloud IMDS
            }
        }
        // IPv6 checks
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $lower = strtolower($host);
            if ($lower === "::1") {
                return false; // loopback
            }
            if (strncmp($lower, "fe80:", 5) === 0) {
                return false; // link-local fe80::/10
            }
        }
        return true;
    }
}


/**
 * Return a masked display of a stored secret for admin UI forms.
 *
 * Shows 8 bullet characters followed by the last 4 characters of the secret.
 * The last 4 chars let the admin confirm which value is configured without
 * exposing the full secret (same UX pattern as GitHub tokens / Stripe keys).
 *
 * Returns an empty string when $value is empty (no secret stored).
 *
 * @param  string $value  The stored secret (token, password, API key)
 * @return string         Masked string e.g. "••••••••a1b2", or "" if empty
 */
if (!function_exists('inno3_mask_secret')) {
    function inno3_mask_secret($value)
    {
        if (empty($value)) {
            return "";
        }
        return str_repeat("\xe2\x80\xa2", 8) . mb_substr($value, -4);
    }
}
