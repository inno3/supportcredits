<?php
/**
 * SupportCredits — Redirection vers admin/setup.php
 *
 * Ce fichier est conservé pour compatibilité ascendante avec les liens existants
 * (signets, menu Dolibarr configuré manuellement, etc.).
 * La page de configuration a été déplacée dans admin/setup.php (v1.16.1).
 *
 * @package SupportCredits
 * @author  inno³
 * @version 1.16.1
 */

// Redirection via include plutôt que header() pour éviter les problèmes
// si DOL_URL_ROOT n'est pas encore défini (bootstrap non chargé).
require_once __DIR__.'/admin/setup.php';
