<?php
/**
 * SupportCredits — Triggers Dolibarr
 *
 * Réagit aux événements natifs Dolibarr :
 *  - ORDER_VALIDATE  : crée les carnets pour les lignes produit SUPPORT-XX
 *                      et notifie le client si l'option est activée
 *  - TICKET_CREATE   : auto-rattachement au carnet actif + création tâche Kanboard
 *  - TICKET_MODIFY   : réservé à la qualification via API/extrafields
 *
 * @package SupportCredits
 * @author  inno³
 * @version 1.7.0
 */

require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';

class InterfaceSupportcreditsTriggers extends DolibarrTriggers
{
    public $family       = 'supportcredits';
    public $description  = 'Triggers SupportCredits';
    public $version      = self::VERSION_DOLIBARR;
    public $picto        = 'ticket';

    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Fonction appelée par Dolibarr sur chaque événement
     */
    public function runTrigger($action, $object, User $user, Translate $langs, Conf $conf)
    {
        if (empty($conf->supportcredits->enabled)) return 0;

        switch ($action) {

            // ─────────────────────────────────────────────────────
            // Commande client validée → créer les carnets si produit support
            // ─────────────────────────────────────────────────────
            case 'ORDER_VALIDATE':
                return $this->onOrderValidate($object, $user, $langs, $conf);

            // ─────────────────────────────────────────────────────
            // Ticket créé → créer tâche Kanboard si activé
            // ─────────────────────────────────────────────────────
            case 'TICKET_CREATE':
                return $this->onTicketCreate($object, $user, $langs, $conf);

            // ─────────────────────────────────────────────────────
            // Ticket modifié → si complexité définie, déclencher décompte
            // ─────────────────────────────────────────────────────
            case 'TICKET_MODIFY':
                return $this->onTicketModify($object, $user, $langs, $conf);
        }

        return 0;
    }

    /**
     * Quand une commande est validée :
     * chercher les lignes correspondant au produit support et créer les carnets
     */
    private function onOrderValidate($order, $user, $langs, $conf)
    {
        dol_include_once('/supportcredits/class/supportcarnet.class.php');

        $product_ref = getDolGlobalString('SUPPORTCREDITS_PRODUCT_REF', 'SUPPORT-20');
        $validity_months = (int) getDolGlobalString('SUPPORTCREDITS_DEFAULT_VALIDITY_MONTHS', 12);
        $created = 0;

        // On regarde les lignes de commande
        if (!empty($order->lines)) {
            foreach ($order->lines as $line) {
                // Vérifier si c'est un produit support
                if (!$this->isProductSupport($line, $product_ref)) continue;

                // La quantité dans la ligne = nombre de carnets à créer
                $nb_carnets = max(1, (int) $line->qty);

                for ($i = 0; $i < $nb_carnets; $i++) {
                    $carnet = new SupportCarnet($this->db);
                    $carnet->fk_soc        = $order->socid;
                    $carnet->fk_commande   = $order->id;
                    $carnet->fk_product    = $line->fk_product;
                    $carnet->date_start    = date('Y-m-d');
                    $carnet->date_end      = date('Y-m-d', strtotime("+{$validity_months} months"));

                    // Extraire le nb de tickets de la référence produit (ex: SUPPORT-20 → 20)
                    $tickets = $this->extractTicketsFromProductRef($line->product_ref ?? $product_ref);
                    $carnet->tickets_total = $tickets;

                    $id = $carnet->create($user);
                    if ($id > 0) {
                        // Activer directement
                        $carnet->validate($user);
                        $created++;
                        dol_syslog("SupportCredits: carnet {$carnet->ref} créé pour commande {$order->ref}", LOG_INFO);
                        // Notification client si option activée
                        dol_include_once('/supportcredits/lib/supportcredits.lib.php');
                        sc_send_carnet_notification($this->db, $carnet);
                    } else {
                        dol_syslog("SupportCredits: erreur création carnet pour commande {$order->ref}: ".$carnet->error, LOG_WARNING);
                    }
                }
            }
        }

        if ($created > 0) {
            // Log dans l'historique de la commande
            require_once DOL_DOCUMENT_ROOT.'/core/class/events.class.php';
            $this->logToOrder($order, $user, "SupportCredits : {$created} carnet(s) de support créé(s) automatiquement.");
        }

        return 0;
    }

    /**
     * Quand un ticket est créé
     * Quand un ticket est créé en back-office par un agent :
     *   1. Tenter le rattachement automatique au carnet actif du client
     *   2. Créer tâche Kanboard si activé
     *
     * PAS de rattachement auto si ticket créé depuis le portail public
     * (le client n'a pas qualifié le ticket, pas de complexité définie).
     */
    private function onTicketCreate($ticket, $user, $langs, $conf)
    {
        // Intégration Kanboard
        if (getDolGlobalString('SUPPORTCREDITS_KANBOARD_ENABLED') == '1') {
            $this->createKanboardTaskForTicket($ticket, $user);
        }

        // Auto-rattachement uniquement si :
        // 1. Le ticket a un client rattaché
        // 2. L'utilisateur connecté est un agent Dolibarr (user->id > 0, not external)
        // 3. La fonctionnalité est activée
        if (!getDolGlobalString('SUPPORTCREDITS_AUTO_CONSUME', '1')) {
            return 0;
        }
        if (empty($ticket->fk_soc)) {
            dol_syslog('SupportCredits: pas de fk_soc sur ticket '.$ticket->id.', skip auto-consommation', LOG_DEBUG);
            return 0;
        }
        // Portail public : user->socid > 0 ou user->id = 0 → on ne consomme pas
        if (!$user->id || $user->socid > 0) {
            dol_syslog('SupportCredits: ticket créé depuis portail public, skip auto-consommation', LOG_DEBUG);
            return 0;
        }

        dol_include_once('/supportcredits/class/supportcarnet.class.php');

        // Évaluation libre saisie sur le formulaire de création (champ injecté
        // par ActionsSupportcredits::printCommonFooter). Si renseignée (>0),
        // elle REMPLACE le barème de sévérité.
        $override_cost = (int) GETPOST('sc_override_cost', 'int');

        $custom_cost = null;
        if ($override_cost > 0) {
            $complexity  = SupportCarnet::COMPLEXITY_CUSTOM;
            $custom_cost = $override_cost;
        } else {
            // Déterminer la complexité à partir de la sévérité du ticket
            // Utilise le mapping centralisé de SupportCarnet (gère tous les codes
            // dictionnaire : SIMPLE, Moyen, Complexe, low, high, critical, etc.)
            $severity_code = $ticket->severity_code
                ?? $ticket->array_options['options_severity']
                ?? '';
            // Si une complexité est déjà définie dans les extrafields → l'utiliser
            $existing = $ticket->array_options['options_support_complexity'] ?? '';
            if (in_array($existing, array('simple', 'medium', 'complex'), true)) {
                $complexity = $existing;
            } else {
                $complexity = SupportCarnet::complexityFromSeverity($severity_code);
                if (empty($complexity)) {
                    $complexity = 'simple'; // Fallback sécuritaire
                    dol_syslog(
                        'SupportCredits: severity_code "'.$severity_code.'" non mappé pour ticket '
                        .$ticket->id.' — fallback simple',
                        LOG_WARNING
                    );
                }
            }
        }

        $require_validation = getDolGlobalString('SUPPORTCREDITS_REQUIRE_CLIENT_VALIDATION') == '1';

        $result = SupportCarnet::consumeForTicket(
            $this->db,
            (int)$ticket->id,
            $complexity,
            (int)$user->id,
            (int)$ticket->fk_soc,
            $require_validation,
            $custom_cost
        );

        if (is_array($result) && isset($result['consumption_id'])) {
            dol_syslog(
                'SupportCredits: consommation auto sur ticket '.$ticket->track_id
                .' — '.$complexity.' ('.$result['cost'].' ticket(s)), carnet '.$result['carnet']->ref,
                LOG_INFO
            );
        } elseif ($result === -3) {
            // Pas de carnet disponible — OK, ticket sans carnet
            dol_syslog('SupportCredits: aucun carnet disponible pour fk_soc='.$ticket->fk_soc.', ticket non rattaché', LOG_DEBUG);
        } else {
            dol_syslog('SupportCredits: erreur auto-consommation ticket '.$ticket->id.' résultat='.(is_int($result)?$result:'array'), LOG_WARNING);
        }

        return 0;
    }

    /**
     * Quand un ticket est modifié
     * Si la complexité vient d'être définie et n'était pas définie avant → déclencher décompte
     */
    private function onTicketModify($ticket, $user, $langs, $conf)
    {
        // Le décompte est déclenché explicitement depuis l'interface (ticket_qualify.php)
        // Ce trigger gère les cas où la qualification est faite via l'API/extrafields
        $complexity = empty($ticket->array_options['options_support_complexity']) ? '' : $ticket->array_options['options_support_complexity'];
        $is_qualified = !empty($ticket->array_options['options_support_qualified']) ? (int) $ticket->array_options['options_support_qualified'] : 0;

        // On ne déclenche ici que si qualifié=1 et complexity définie
        // La logique principale de décompte est dans ticket_qualify.php
        return 0;
    }

    /**
     * Crée une tâche Kanboard pour un ticket (si kanboardlink est installé)
     */
    private function createKanboardTaskForTicket($ticket, $user)
    {
        if (!file_exists(dol_buildpath('/kanboardlink/class/kanboardapi.class.php', 0))) {
            dol_syslog("SupportCredits: kanboardlink non installé, skip création tâche Kanboard", LOG_DEBUG);
            return;
        }

        dol_include_once('/kanboardlink/class/kanboardapi.class.php');

        // Récupérer le projet Dolibarr lié au tiers (premier projet actif trouvé)
        $fk_soc = $ticket->fk_soc;
        if (!$fk_soc) return;

        $sql = "SELECT p.rowid FROM ".MAIN_DB_PREFIX."projet p
                WHERE p.fk_soc = ".(int)$fk_soc." AND p.fk_statut = 1
                ORDER BY p.rowid DESC LIMIT 1";
        $resql = $this->db->query($sql);
        if (!$resql || $this->db->num_rows($resql) == 0) return;
        $obj = $this->db->fetch_object($resql);

        // Chercher si ce projet a un board Kanboard lié (table kanboardlink)
        $sql2 = "SELECT kb_project_id FROM ".MAIN_DB_PREFIX."kanboardlink
                 WHERE fk_projet = ".(int)$obj->rowid." LIMIT 1";
        $resql2 = $this->db->query($sql2);
        if (!$resql2 || $this->db->num_rows($resql2) == 0) return;
        $lnk = $this->db->fetch_object($resql2);

        $api = new KanboardApi($this->db);
        $title = '[TICKET-'.$ticket->track_id.'] '.$ticket->subject;
        $description = "**Ticket Dolibarr :** ".DOL_MAIN_URL_ROOT.'/ticket/card.php?id='.$ticket->id."\n\n".$ticket->message;

        $task_id = $api->createTask($lnk->kb_project_id, $title, $description, null);
        if ($task_id > 0) {
            // Stocker la relation ticket ↔ tâche KB dans les extrafields du ticket
            require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
            $ef = new ExtraFields($this->db);
            $ef->update_extrafields_value($ticket->id, 'ticket', array('kanboard_task_id' => $task_id));
            dol_syslog("SupportCredits: tâche Kanboard {$task_id} créée pour ticket {$ticket->track_id}", LOG_INFO);
        }
    }

    /**
     * Vérifie si une ligne de commande correspond à un produit support
     */
    private function isProductSupport($line, $product_ref)
    {
        // Vérifier par référence produit (préfixe SUPPORT-)
        if (!empty($line->product_ref) && strpos($line->product_ref, 'SUPPORT-') === 0) {
            return true;
        }
        // Ou correspondance exacte avec la ref configurée
        if (!empty($line->product_ref) && $line->product_ref == $product_ref) {
            return true;
        }
        return false;
    }

    /**
     * Extrait le nombre de tickets d'une référence produit
     * Ex: SUPPORT-20 → 20 / SUPPORT-50 → 50
     */
    private function extractTicketsFromProductRef($ref)
    {
        if (preg_match('/SUPPORT-(\d+)/i', $ref, $m)) {
            return (int)$m[1];
        }
        return (int) getDolGlobalString('SUPPORTCREDITS_DEFAULT_TICKETS', 20);
    }

    /**
     * Ajoute une note dans l'historique d'une commande
     * Note: la classe Commande n'a pas de methode addEvent() - on utilise dol_syslog.
     */
    private function logToOrder($order, $user, $message)
    {
        dol_syslog('SupportCredits logToOrder ref=' . $order->ref . ': ' . $message, LOG_INFO);
    }
}
