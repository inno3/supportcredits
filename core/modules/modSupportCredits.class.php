<?php
/**
 * Déclaration du module SupportCredits pour inno³
 *
 * @package SupportCredits
 * @author  inno³
 * @version 1.23.0
 */

include_once DOL_DOCUMENT_ROOT . '/core/modules/DolibarrModules.class.php';

class modSupportCredits extends DolibarrModules
{
    public function __construct($db)
    {
        global $langs, $conf;
        $this->db = $db;

        // ── Identité
        $this->numero          = 231010;
        $this->rights_class    = 'supportcredits';
        $this->family          = 'technic';
        $this->module_position = 500;
        $this->name            = preg_replace('/^mod/i', '', get_class($this));
        $this->description     = 'Carnets de tickets prépayés : décompte automatique, alertes, portail client';
        $this->version         = '1.23.0';
        $this->const_name      = 'MAIN_MODULE_' . strtoupper($this->name);
        $this->picto           = 'ticket';
        $this->editor_name     = 'inno3';
        $this->editor_url      = 'https://inno3.fr';

        // ── Dépendances
        $this->depends      = array('modTicket', 'modContrat');
        $this->requiredby   = array();
        $this->conflictwith = array();
        $this->langfiles    = array('supportcredits@supportcredits');
        $this->phpmin       = array(7, 4);
        $this->need_dolibarr_version = array(17, 0);

        // ── Configuration
        $this->config_page_url = array('setup.php@supportcredits');

        // ── Constantes
        $this->const = array(
            array('SUPPORTCREDITS_DEFAULT_TICKETS',         'chaine', '20',         "Nombre de tickets par carnet (défaut)",                   0, 'current', 1),
            array('SUPPORTCREDITS_DEFAULT_VALIDITY_MONTHS', 'chaine', '12',         "Durée de validité d'un carnet en mois (défaut)",           0, 'current', 1),
            array('SUPPORTCREDITS_ALERT_THRESHOLD_PCT',     'chaine', '25',         "Seuil d'alerte tickets restants (% du dernier carnet)",    0, 'current', 1),
            array('SUPPORTCREDITS_ALERT_EXPIRY_DAYS',       'chaine', '60',         "Alerte expiration carnet (jours avant)",                  0, 'current', 1),
            array('SUPPORTCREDITS_PRODUCT_REF',             'chaine', 'SUPPORT-20', "Préfixe produit déclenchant la création automatique",     0, 'current', 1),
            array('SUPPORTCREDITS_KANBOARD_ENABLED',        'chaine', '0',          "Activer la création de tâche Kanboard à chaque ticket",    0, 'current', 1),
            array('SUPPORTCREDITS_DEBUG',                   'chaine', '0',          "Activer le mode debug SQL (admins uniquement)",            0, 'current', 1),
            array('SUPPORTCREDITS_ALERT_ENABLED',            'chaine', '0',          "Activer les alertes proactives (email commercial)",        0, 'current', 1),
            array('SUPPORTCREDITS_ALERT_INTERVAL_DAYS',      'chaine', '7',          "Intervalle minimum entre alertes pour un même client (j)", 0, 'current', 1),
            array('SUPPORTCREDITS_PUBLIC_PORTAL_ENABLED',    'chaine', '1',          "Activer le portail public client (lien sans connexion)",   0, 'current', 1),
        );

        // ── Onglets sur fiches Dolibarr (back-office uniquement)
        $this->tabs = array();
        $this->tabs[] = array(
            'data' => 'thirdparty:+supportcredits_tab:SupportCredits:supportcredits@supportcredits'
                    . ':$user->hasRight(\"supportcredits\",\"read\")'
                    . ':/supportcredits/tab_thirdparty.php?socid=__ID__',
        );
        $this->tabs[] = array(
            'data' => 'ticket:+supportcredits_cost:Support Crédits:supportcredits@supportcredits'
                    . ':$user->hasRight(\"supportcredits\",\"read\")'
                    . ':/supportcredits/tab_ticket.php?id=__ID__',
        );

        // ── Droits
        $this->rights = array();
        $r = 0;
        $this->rights[$r][0] = 231011; $this->rights[$r][1] = 'Lire les carnets de support';         $this->rights[$r][3] = 1; $this->rights[$r][4] = 'read';   $r++;
        $this->rights[$r][0] = 231012; $this->rights[$r][1] = 'Créer/modifier un carnet de support';  $this->rights[$r][3] = 0; $this->rights[$r][4] = 'write';  $r++;
        $this->rights[$r][0] = 231013; $this->rights[$r][1] = 'Supprimer un carnet de support';       $this->rights[$r][3] = 0; $this->rights[$r][4] = 'delete';

        // ── Menu
        $this->menu = array();
        $r = 0;

        // ── Entrée principale dans le menu Ticket (utilisateurs internes + externes)
        $this->menu[$r++] = array(
            'fk_menu'  => 'fk_mainmenu=ticket',
            'type'     => 'left',
            'titre'    => 'Carnets support',
            'mainmenu' => 'ticket',
            'leftmenu' => 'supportcredits',
            'url'      => '/supportcredits/list.php',
            'langs'    => 'supportcredits@supportcredits',
            'position' => 500,
            'enabled'  => '$conf->supportcredits->enabled',
            'perms'    => '1',
            'target'   => '',
            'user'     => 2, // 0=internes seulement, 1=externes seulement, 2=tous
        );

        // ── Sous-menus back-office (utilisateurs internes avec droits)
        $base = array(
            'fk_menu'  => 'fk_mainmenu=ticket,fk_leftmenu=supportcredits',
            'type'     => 'left',
            'mainmenu' => 'ticket',
            'langs'    => 'supportcredits@supportcredits',
            'enabled'  => '$conf->supportcredits->enabled',
            'perms'    => '1',
            'target'   => '',
            'user'     => 0, // internes uniquement
        );

        $e = $base;
        $e['titre']    = 'Tous les carnets';
        $e['leftmenu'] = 'supportcredits_list';
        $e['url']      = '/supportcredits/list.php';
        $e['position'] = 501;
        $this->menu[$r++] = $e;

        $e = $base;
        $e['titre']    = 'Vue par client';
        $e['leftmenu'] = 'supportcredits_clients';
        $e['url']      = '/supportcredits/client_view.php';
        $e['position'] = 502;
        $this->menu[$r++] = $e;

        $e = $base;
        $e['titre']    = 'Calendrier';
        $e['leftmenu'] = 'supportcredits_calendrier';
        $e['url']      = '/supportcredits/calendrier.php';
        $this->menu[$r++] = $e;

        $e = $base;
        $e['titre']    = 'Rapport client';
        $e['leftmenu'] = 'supportcredits_report_client';
        $e['url']      = '/supportcredits/report_client.php';
        $e['position'] = 504;
        $this->menu[$r++] = $e;

        $e = $base;
        $e['titre']    = 'Tableau de bord';
        $e['leftmenu'] = 'supportcredits_dashboard';
        $e['url']      = '/supportcredits/dashboard_global.php';
        $e['position'] = 505;
        $this->menu[$r++] = $e;

        $e = $base;
        $e['titre']    = 'Configuration';
        $e['leftmenu'] = 'supportcredits_setup';
        $e['url']      = '/supportcredits/admin/setup.php';
        $e['position'] = 510;
        $e['perms']    = '$user->admin';
        $this->menu[$r++] = $e;


        // ── Module parts
        $this->module_parts = array(
            'triggers' => 1,
            'hooks'    => array(
                'thirdpartycard',  // Fiche tiers : onglet + bloc carnets
                'ticketcard',      // Fiche ticket : onglet + alerte solde + bouton
                'ticketlist',      // Liste tickets : bannière solde + colonne qualification
                'ordercard',       // Fiche commande : bloc carnets créés depuis cette commande
                'globalcard',      // Contexte universel back-office
                'globallist',      // Contexte universel listes back-office
            ),
            // OBLIGATOIRE pour que les menus et pages soient accessibles aux external users
            'moduleforexternal' => 1,
            // API REST (Restler) — fichier class/api_supportcredits.class.php
            'api'           => 1,
            'login'         => 0,
            'substitutions' => 0,
            'menus'         => 0,
            'tpl'           => 0,
            'barcode'       => 0,
            'models'        => 0,
        );

        // ── Tâches planifiées (module Agenda/CRON de Dolibarr)
        // Apparaissent dans Configuration → Tâches planifiées si le module Agenda est activé
        $this->cronjobs = array(
            array(
                'label'      => 'SupportCredits — Alertes quotidiennes',
                'jobtype'    => 'method',
                'class' => '/supportcredits/class/supportcarnet.class.php',
                'objectname' => 'SupportCarnet',
                'method' => 'runCronAlerts',
                'parameters' => '',
                'comment'    => 'Marque les carnets périmés, envoie les alertes seuil bas et expiration proche.',
                'frequency'  => 1,
                'unitfrequency' => 3600 * 24,
                'priority'   => 50,
                'status'     => 0,
                'test'       => true,
            ),
            array(
                'label'      => 'SupportCredits — Alertes proactives crédits bas / expiration',
                'jobtype'    => 'method',
                'class' => '/supportcredits/class/supportcarnet.class.php',
                'objectname' => 'SupportCarnet',
                'method' => 'cronAlertLowCredits',
                'parameters' => '',
                'comment'    => 'Envoie un email au commercial quand un carnet atteint le seuil bas ou expire bientôt.',
                'frequency'  => 1,
                'unitfrequency' => 3600 * 24,
                'priority'   => 50,
                'status'     => 0,
                'test'       => 'isModEnabled("supportcredits")',
            ),
            array(
                'label'      => 'SCCronCheckAlerts',
                'jobtype'    => 'method',
                'class' => '/supportcredits/class/supportcredits_cron.class.php',
                'objectname' => 'SupportCreditsCron',
                'method' => 'cronCheckAlerts',
                'parameters' => '',
                'comment'    => 'Check support credit alerts (low credits, expiring)',
                'frequency'  => 1,
                'unitfrequency' => 86400,
                'status'     => 1,
                'test'       => 'isModEnabled("supportcredits")',
                'priority'   => 50,
            ),
        );

        $this->_load_tables('/supportcredits/sql/');
    }

    /**
     * Activation du module.
     * Crée les tables SQL et installe la page publique dans htdocs/public/.
     */
    public function init($options = ''): int
    {
        global $conf;

        // Créer les tables SQL
        $result = $this->_load_tables('/supportcredits/sql/');
        if ($result < 0) return -1;

        // v1.7.1: Remove hard FK constraints (Dolibarr convention: no hard FKs)
        // These prevent ticket/carnet deletion. Errors silently ignored if FKs already removed.
        $this->db->query("ALTER TABLE ".MAIN_DB_PREFIX."supportcredits_consumption DROP FOREIGN KEY fk_cons_ticket");
        $this->db->query("ALTER TABLE ".MAIN_DB_PREFIX."supportcredits_consumption DROP FOREIGN KEY fk_cons_carnet");

        return $this->_init(array(), $options);
    }

    /**
     * Désactivation du module.
     */
    public function remove($options = ''): int
    {
        // On ne supprime PAS le répertoire public lors de la désactivation
        // pour éviter de casser les liens déjà envoyés aux clients.
        // Suppression manuelle si nécessaire.
        return $this->_remove(array(), $options);
    }

}
