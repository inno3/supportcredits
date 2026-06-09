<?php
/**
 * SupportCredits — Classe métier SupportCarnet
 *
 * Représente un carnet de tickets de support prépayé.
 * Un carnet est créé manuellement ou automatiquement via trigger ORDER_VALIDATE
 * quand une commande contient un produit SUPPORT-XX.
 *
 * Cycle de vie :
 *   STATUS_DRAFT (0) → STATUS_ACTIVE (1) → STATUS_EXHAUSTED (2) ou STATUS_EXPIRED (3)
 *   STATUS_ACTIVE → STATUS_CANCELLED (4) à tout moment par un admin
 *
 * Logique de sélection multi-carnet (consumeForTicket) :
 *   Le carnet actif le plus ancien ayant un solde ≥ coût du ticket est sélectionné.
 *   Si aucun carnet n'a un solde suffisant, la consommation est refusée (-3).
 *   Un carnet avec 2 tickets restants ne sera JAMAIS sélectionné pour un ticket
 *   complexe (coût 5) — il reste ouvert jusqu'à un ticket simple (coût 1).
 *
 * @package SupportCredits
 * @author  inno³
 * @version 1.7.0
 * @see     consumeForTicket()  Sélection automatique du carnet
 * @see     consumeOnCarnet()   Débit sur un carnet spécifique (choix agent)
 * @see     cancelConsumption() Annulation et recrédit
 */

require_once DOL_DOCUMENT_ROOT.'/core/class/commonobject.class.php';

class SupportCarnet extends CommonObject
{
    public $element        = 'supportcredits_carnet';
    public $table_element  = 'supportcredits_carnet';
    public $picto          = 'ticket';

    // Statuts
    const STATUS_DRAFT    = 0;
    const STATUS_ACTIVE   = 1;
    const STATUS_EXHAUSTED = 2;
    const STATUS_EXPIRED  = 3;
    const STATUS_CANCELLED = 4;

    // Complexité des tickets
    const COMPLEXITY_SIMPLE  = 'simple';    // coût 1
    const COMPLEXITY_MEDIUM  = 'medium';    // coût 3
    const COMPLEXITY_COMPLEX = 'complex';   // coût 5
    const COMPLEXITY_CUSTOM  = 'custom';    // coût libre saisi à la qualification

    public static $COMPLEXITY_COST = array(
        'simple'  => 1,
        'medium'  => 3,
        'complex' => 5,
    );

    /**
     * Résout le coût en tickets d'une complexité.
     * Pour la complexité 'custom', le coût provient du nombre saisi librement
     * ($custom_cost) ; sinon il vient du barème fixe $COMPLEXITY_COST.
     * Retourne 0 si la complexité est inconnue ou le coût libre invalide (< 1).
     */
    public static function resolveCost(string $complexity, ?int $custom_cost = null): int
    {
        if ($complexity === self::COMPLEXITY_CUSTOM) {
            return ($custom_cost !== null && $custom_cost >= 1) ? $custom_cost : 0;
        }
        return self::$COMPLEXITY_COST[$complexity] ?? 0;
    }

    /**
     * Mapping sévérité Dolibarr → complexité SupportCredits
     * Clés = valeurs possibles de llx_ticket.severity_code
     * À synchroniser avec le dictionnaire Ticket > Sévérités
     */
    public static $SEVERITY_MAP = array(
        // Codes tels que définis dans le dictionnaire inno³
        'SIMPLE'   => 'simple',
        'Moyen'    => 'medium',
        'Complexe' => 'complex',
        // Variantes minuscules pour robustesse
        'simple'   => 'simple',
        'moyen'    => 'medium',
        'complexe' => 'complex',
        // Codes anglais courants
        'low'      => 'simple',
        'medium'   => 'medium',
        'high'     => 'complex',
        'critical' => 'complex',
    );

    /**
     * Retourne la complexité SupportCredits à partir du severity_code d'un ticket.
     * Retourne '' si non mappé (ex: "Hors carnet").
     */
    public static function complexityFromSeverity($severity_code)
    {
        if (!$severity_code) return '';
        // Direct lookup first
        if (isset(self::$SEVERITY_MAP[$severity_code])) {
            return self::$SEVERITY_MAP[$severity_code];
        }
        // Case-insensitive fallback (handles MOYEN, moyen, Moyen, etc.)
        $lower = strtolower(trim($severity_code));
        foreach (self::$SEVERITY_MAP as $key => $val) {
            if (strtolower($key) === $lower) return $val;
        }
        return '';
    }

    // Propriétés
    public $ref;
    public $fk_soc;
    public $fk_contrat;
    public $fk_commande;
    public $fk_product;
    public $tickets_total;
    public $tickets_used;
    public $date_creation;
    public $date_start;
    public $date_end;
    public $status;
    public $alert_low_sent;
    public $alert_expiry_sent;
    public $fk_facture;
    public $note_public;
    public $note_private;
    public $fk_user_creat;
    public $fk_user_modif;

    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Tickets restants dans ce carnet
     */
    public function getTicketsRemaining()
    {
        return max(0, $this->tickets_total - $this->tickets_used);
    }

    /**
     * Pourcentage de tickets restants
     */
    public function getPercentRemaining()
    {
        if ($this->tickets_total == 0) return 0;
        return round(($this->getTicketsRemaining() / $this->tickets_total) * 100);
    }

    /**
     * Est-ce que ce carnet est valide (actif, pas périmé, pas épuisé)
     */
    public function isUsable()
    {
        if ($this->status != self::STATUS_ACTIVE) return false;
        if ($this->getTicketsRemaining() <= 0) return false;
        $today = date('Y-m-d');
        if ($this->date_end < $today) return false;
        return true;
    }

    /**
     * Nombre de jours avant péremption
     */
    public function getDaysBeforeExpiry()
    {
        $today = new DateTime(date('Y-m-d'));
        $end   = new DateTime($this->date_end);
        $diff  = $today->diff($end);
        if ($end < $today) return -$diff->days;
        return $diff->days;
    }

    /**
     * Crée un carnet en base
     */
    public function create($user, $notrigger = false)
    {
        $now = dol_now();
        if (empty($this->ref)) {
            $this->ref = $this->getNextRef();
        }
        if (empty($this->date_start)) {
            $this->date_start = date('Y-m-d');
        }
        if (empty($this->date_end)) {
            $months = (int) getDolGlobalString('SUPPORTCREDITS_DEFAULT_VALIDITY_MONTHS', 12);
            $this->date_end = date('Y-m-d', strtotime("+{$months} months", strtotime($this->date_start)));
        }
        if (empty($this->tickets_total)) {
            $this->tickets_total = (int) getDolGlobalString('SUPPORTCREDITS_DEFAULT_TICKETS', 20);
        }
        $this->tickets_used  = 0;
        $this->status        = self::STATUS_DRAFT;
        $this->date_creation = $this->db->idate($now);
        $this->fk_user_creat = $user->id;

        $sql = "INSERT INTO ".MAIN_DB_PREFIX."supportcredits_carnet
                (ref, fk_soc, fk_contrat, fk_commande, fk_product,
                 tickets_total, tickets_used, date_creation, date_start, date_end,
                 status, note_public, note_private, fk_user_creat)
                VALUES (
                '".$this->db->escape($this->ref)."',
                ".(int)$this->fk_soc.",
                ".($this->fk_contrat ? (int)$this->fk_contrat : 'NULL').",
                ".($this->fk_commande ? (int)$this->fk_commande : 'NULL').",
                ".($this->fk_product ? (int)$this->fk_product : 'NULL').",
                ".(int)$this->tickets_total.",
                0,
                '".$this->db->escape($this->date_creation)."',
                '".$this->db->escape($this->date_start)."',
                '".$this->db->escape($this->date_end)."',
                ".(int)$this->status.",
                ".($this->note_public ? "'".$this->db->escape($this->note_public)."'" : 'NULL').",
                ".($this->note_private ? "'".$this->db->escape($this->note_private)."'" : 'NULL').",
                ".(int)$this->fk_user_creat."
                )";

        $this->db->begin();
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->db->rollback();
            $this->error = $this->db->lasterror();
            return -1;
        }
        $this->id = $this->db->last_insert_id(MAIN_DB_PREFIX.'supportcredits_carnet');
        $this->db->commit();

        dol_syslog(get_class($this).'::create id='.$this->id, LOG_DEBUG);
        return $this->id;
    }

    /**
     * Charge un carnet depuis la base de données.
     *
     * @param  int|null    $id   rowid du carnet (prioritaire sur $ref)
     * @param  string|null $ref  référence du carnet (ex: CARNET-2025-00001)
     * @return int  1=chargé, 0=non trouvé, -1=erreur SQL
     */
    public function fetch($id, $ref = null)
    {
        $sql = "SELECT rowid, ref, fk_soc, fk_contrat, fk_commande, fk_product,"
             ." tickets_total, tickets_used, date_start, date_end, date_creation,"
             ." status, alert_low_sent, alert_expiry_sent, fk_facture,"
             ." note_public, note_private, fk_user_creat"
             ." FROM ".MAIN_DB_PREFIX."supportcredits_carnet WHERE ";
        if ($id > 0) {
            $sql .= "rowid = ".(int)$id;
        } else {
            $sql .= "ref = '".$this->db->escape($ref)."'";
        }

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->error = $this->db->lasterror();
            return -1;
        }
        if ($this->db->num_rows($resql) == 0) return 0;

        $obj = $this->db->fetch_object($resql);
        $this->id              = $obj->rowid;
        $this->ref             = $obj->ref;
        $this->fk_soc          = $obj->fk_soc;
        $this->fk_contrat      = $obj->fk_contrat;
        $this->fk_commande     = $obj->fk_commande;
        $this->fk_product      = $obj->fk_product;
        $this->tickets_total   = $obj->tickets_total;
        $this->tickets_used    = $obj->tickets_used;
        $this->date_start      = $obj->date_start;
        $this->date_end        = $obj->date_end;
        $this->date_creation   = $this->db->jdate($obj->date_creation);
        $this->status          = $obj->status;
        $this->alert_low_sent  = $obj->alert_low_sent;
        $this->alert_expiry_sent = $obj->alert_expiry_sent;
        $this->fk_facture      = isset($obj->fk_facture) ? $obj->fk_facture : null;
        $this->note_public     = $obj->note_public;
        $this->note_private    = $obj->note_private;
        $this->fk_user_creat   = $obj->fk_user_creat;
        return 1;
    }

    /**
     * Met à jour le statut
     */
    public function setStatus($user, $status)
    {
        $sql = "UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                SET status = ".(int)$status.", fk_user_modif = ".(int)$user->id."
                WHERE rowid = ".(int)$this->id;
        if (!$this->db->query($sql)) {
            $this->error = $this->db->lasterror();
            return -1;
        }
        $this->status = $status;
        return 1;
    }

    /**
     * Valider le carnet (passer de brouillon à actif)
     */
    public function validate($user)
    {
        return $this->setStatus($user, self::STATUS_ACTIVE);
    }

    /**
     * Réactiver un carnet périmé ou épuisé.
     * Seuls les carnets en STATUS_EXPIRED ou STATUS_EXHAUSTED peuvent être réactivés.
     *
     * @param  object $user  Utilisateur Dolibarr courant
     * @return int           1=succès, -1=erreur
     */
    public function reactivate($user)
    {
        if ($this->status != self::STATUS_EXPIRED && $this->status != self::STATUS_EXHAUSTED) {
            $this->error = 'Cannot reactivate: carnet is not expired or exhausted';
            return -1;
        }
        return $this->setStatus($user, self::STATUS_ACTIVE);
    }

    /**
     * Renouvelle ce carnet : crée un nouveau carnet avec les mêmes paramètres.
     * Le nouveau carnet commence le lendemain de la date de fin du carnet actuel.
     *
     * @param  object $user  Utilisateur Dolibarr courant
     * @return int           ID du nouveau carnet, ou -1 en cas d'erreur
     */
    public function renewCarnet($user)
    {
        $newCarnet = new SupportCarnet($this->db);
        $newCarnet->fk_soc        = $this->fk_soc;
        $newCarnet->tickets_total = $this->tickets_total;
        $newCarnet->fk_contrat    = $this->fk_contrat;
        $newCarnet->fk_product    = $this->fk_product;

        // Date de début = lendemain de la date de fin du carnet actuel
        $newCarnet->date_start = date('Y-m-d', strtotime($this->date_end . ' +1 day'));

        // Date de fin = date de début + même durée que le carnet d'origine
        $start_ts = strtotime($this->date_start);
        $end_ts   = strtotime($this->date_end);
        $diff_days = (int) round(($end_ts - $start_ts) / 86400);
        $newCarnet->date_end = date('Y-m-d', strtotime($newCarnet->date_start . ' +' . $diff_days . ' days'));

        $newCarnet->note_private = 'Renouvelé depuis ' . $this->ref;

        $result = $newCarnet->create($user);
        if ($result > 0) {
            // Activer immédiatement le nouveau carnet
            $newCarnet->validate($user);

            // Si le carnet original avait une facture liée, proposer la création
            // automatique d'une facture pour le nouveau carnet
            if (!empty($this->fk_facture)) {
                $invoice_id = $newCarnet->createInvoiceFromCarnet($user);
                if ($invoice_id <= 0) {
                    dol_syslog(get_class($this).'::renewCarnet invoice auto-creation failed for new carnet '.$newCarnet->ref, LOG_WARNING);
                }
            }
        }

        return $result;
    }

    /**
     * Consomme N tickets sur un carnet spécifique (choix explicite de l'agent).
     * Diffère de consumeForTicket() qui sélectionne automatiquement le bon carnet.
     *
     * Codes retour négatifs :
     *  -1 : erreur SQL
     *  -2 : complexité inconnue
     *  -3 : carnet inutilisable ou solde insuffisant
     *
     * @param  DoliDB       $db                      Instance base de données
     * @param  int          $fk_ticket               ID du ticket Dolibarr
     * @param  string       $complexity              simple|medium|complex
     * @param  int          $fk_user_qualify         ID utilisateur qui qualifie
     * @param  SupportCarnet $carnet                 Carnet déjà chargé (fetch() effectué)
     * @param  bool         $require_client_validation  Envoi d'un lien de validation
     * @return array|int    array sur succès, entier négatif sur échec
     */
    public static function consumeOnCarnet(
        $db,
        int $fk_ticket,
        string $complexity,
        int $fk_user_qualify,
        self $carnet,
        bool $require_client_validation = false,
        ?int $custom_cost = null
    ) {
        $cost = self::resolveCost($complexity, $custom_cost);
        if ($cost < 1) {
            return -2;
        }

        if (!$carnet->isUsable() || $carnet->getTicketsRemaining() < $cost) {
            return -3;
        }

        $db->begin();
        $token = $require_client_validation ? bin2hex(random_bytes(32)) : null;
        $now   = dol_now();

        $sql = "INSERT INTO ".MAIN_DB_PREFIX."supportcredits_consumption
                (fk_carnet, fk_ticket, tickets_cost, complexity,
                 fk_user_qualify, date_qualify, client_validated, validation_token,
                 fk_user_creat, date_creation)
                VALUES (
                ".(int)$carnet->id.", ".(int)$fk_ticket.", ".(int)$cost.",
                '".$db->escape($complexity)."',
                ".(int)$fk_user_qualify.", '".$db->idate($now)."',
                ".($require_client_validation ? 0 : 1).",
                ".($token ? "'".$db->escape($token)."'" : 'NULL').",
                ".(int)$fk_user_qualify.", '".$db->idate($now)."'
                )";

        if (!$db->query($sql)) {
            $db->rollback();
            return -1;
        }
        $consumption_id = $db->last_insert_id(MAIN_DB_PREFIX.'supportcredits_consumption');

        if (!$require_client_validation) {
            if (!$db->query("UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                             SET tickets_used = tickets_used + ".(int)$cost."
                             WHERE rowid = ".(int)$carnet->id)) {
                $db->rollback();
                return -1;
            }
            $carnet->tickets_used += $cost;

            if ($carnet->getTicketsRemaining() <= 0) {
                $db->query("UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                            SET status = ".self::STATUS_EXHAUSTED."
                            WHERE rowid = ".(int)$carnet->id);
            }
        }

        $db->commit();

        dol_syslog(
            'SupportCarnet::consumeOnCarnet carnet='.$carnet->ref
            .' ticket='.$fk_ticket.' cost='.$cost.' complexity='.$complexity,
            LOG_INFO
        );

        return array(
            'consumption_id' => $consumption_id,
            'carnet'         => $carnet,
            'cost'           => $cost,
            'complexity'     => $complexity,
            'token'          => $token,
        );
    }

    /**
     * Consomme N tickets pour un ticket donné — sélection automatique du carnet.
     * Cherche le carnet actif le plus ancien ayant un solde ≥ coût du ticket.
     *
     * Codes de retour négatifs :
     *  -1 : erreur SQL (consulter les logs Dolibarr)
     *  -2 : complexité inconnue (valeur hors simple|medium|complex)
     *  -3 : aucun carnet actif avec solde suffisant pour ce coût
     *
     * En cas de succès, retourne un array :
     *  - consumption_id : rowid inséré dans llx_supportcredits_consumption
     *  - carnet         : objet SupportCarnet mis à jour (tickets_used incrémenté)
     *  - cost           : nombre de tickets débités
     *  - token          : token de validation si require_client_validation=true, sinon null
     *
     * @param  DoliDB $db                      Instance base de données
     * @param  int    $fk_ticket               ID ticket Dolibarr (llx_ticket.rowid)
     * @param  string $complexity              simple|medium|complex
     * @param  int    $fk_user_qualify         ID utilisateur qualificateur
     * @param  int    $fk_soc                  ID tiers (llx_societe.rowid)
     * @param  bool   $require_client_validation  Si true, débit suspendu jusqu'à validation client
     * @return array|int  array sur succès, entier négatif sur échec
     */
    public static function consumeForTicket($db, $fk_ticket, $complexity, $fk_user_qualify, $fk_soc, $require_client_validation = false, $custom_cost = null)
    {
        $cost = self::resolveCost($complexity, $custom_cost === null ? null : (int) $custom_cost);
        if ($cost < 1) {
            return -2; // complexité inconnue ou coût libre invalide
        }

        // Trouver le carnet actif le plus ancien avec assez de tickets
        $sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."supportcredits_carnet
                WHERE fk_soc = ".(int)$fk_soc."
                AND status = ".self::STATUS_ACTIVE."
                AND date_end >= '".date('Y-m-d')."'
                AND (tickets_total - tickets_used) >= ".(int)$cost."
                ORDER BY date_end ASC
                LIMIT 1";

        $resql = $db->query($sql);
        if (!$resql) return -1;
        if ($db->num_rows($resql) == 0) return -3; // aucun carnet disponible

        $obj = $db->fetch_object($resql);
        $carnet = new SupportCarnet($db);
        $carnet->fetch($obj->rowid);

        $db->begin();

        // Insertion de la consommation
        $token = $require_client_validation ? bin2hex(random_bytes(32)) : null;
        $now = dol_now();
        $sql2 = "INSERT INTO ".MAIN_DB_PREFIX."supportcredits_consumption
                 (fk_carnet, fk_ticket, tickets_cost, complexity,
                  fk_user_qualify, date_qualify,
                  client_validated, validation_token,
                  fk_user_creat, date_creation)
                 VALUES (
                 ".(int)$carnet->id.",
                 ".(int)$fk_ticket.",
                 ".(int)$cost.",
                 '".$db->escape($complexity)."',
                 ".(int)$fk_user_qualify.",
                 '".$db->idate($now)."',
                 ".($require_client_validation ? 0 : 1).",
                 ".($token ? "'".$db->escape($token)."'" : 'NULL').",
                 ".(int)$fk_user_qualify.",
                 '".$db->idate($now)."'
                 )";

        if (!$db->query($sql2)) {
            $db->rollback();
            return -1;
        }
        $consumption_id = $db->last_insert_id(MAIN_DB_PREFIX.'supportcredits_consumption');

        // Mise à jour du compteur sur le carnet (seulement si pas de validation client requise)
        if (!$require_client_validation) {
            $sql3 = "UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                     SET tickets_used = tickets_used + ".(int)$cost."
                     WHERE rowid = ".(int)$carnet->id;
            if (!$db->query($sql3)) {
                $db->rollback();
                return -1;
            }
            $carnet->tickets_used += $cost;

            // Vérifier si épuisé
            if ($carnet->getTicketsRemaining() <= 0) {
                $sql4 = "UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                         SET status = ".self::STATUS_EXHAUSTED."
                         WHERE rowid = ".(int)$carnet->id;
                $db->query($sql4);
            }
        }

        $db->commit();

        dol_syslog(
            'SupportCarnet::consumeForTicket carnet='.$carnet->ref
            .' ticket='.$fk_ticket.' cost='.$cost.' complexity='.$complexity,
            LOG_INFO
        );

        return array(
            'consumption_id' => $consumption_id,
            'carnet'         => $carnet,
            'cost'           => $cost,
            'complexity'     => $complexity,
            'token'          => $token,
        );
    }

    /**
     * Valide une consommation suite à confirmation client (via token).
     *
     * Codes de retour (clé 'status' du tableau) :
     *   1  = validation acceptée, débit effectué
     *   2  = déjà validé (idempotent)
     *  -1  = token introuvable ou erreur SQL
     *  -4  = token expiré (consommation annulée automatiquement)
     *  -5  = carnet inaccessible (expiré ou annulé) au moment de la validation
     *
     * En cas de succès (status 1 ou 2), le tableau contient aussi :
     *   'con_id'       rowid de la consommation
     *   'fk_ticket'    rowid du ticket
     *   'track_id'     identifiant public du ticket
     *   'subject'      sujet du ticket
     *   'complexity'   complexité (simple|medium|complex)
     *   'tickets_cost' coût en crédits
     *   'carnet_ref'   référence du carnet
     *   'remaining'    crédits restants après débit
     *
     * @param  DoliDB $db
     * @param  string $token  Token de validation (64 hex chars)
     * @return array{status:int, ...}  Tableau avec clé 'status' et données de la consommation
     */
    public static function validateConsumptionByToken($db, string $token): array
    {
        $err = static function(int $code): array { return array('status' => $code); };

        if (empty($token)) return $err(-1);

        // Charger la consommation + données associées en une seule requête
        $sql = "SELECT con.rowid, con.fk_carnet, con.fk_ticket,
                       con.tickets_cost, con.complexity,
                       con.client_validated, con.date_token_expires,
                       t.track_id, t.subject,
                       c.ref as carnet_ref, c.status as carnet_status,
                       c.tickets_total, c.tickets_used
                FROM ".MAIN_DB_PREFIX."supportcredits_consumption con
                JOIN ".MAIN_DB_PREFIX."ticket t ON t.rowid = con.fk_ticket
                JOIN ".MAIN_DB_PREFIX."supportcredits_carnet c ON c.rowid = con.fk_carnet
                WHERE con.validation_token = '".$db->escape($token)."'
                LIMIT 1";
        $resql = $db->query($sql);
        if (!$resql || $db->num_rows($resql) == 0) return $err(-1);

        $obj = $db->fetch_object($resql);

        // Données communes retournées dans tous les cas succès
        $data = array(
            'con_id'       => (int)$obj->rowid,
            'fk_ticket'    => (int)$obj->fk_ticket,
            'track_id'     => (string)$obj->track_id,
            'subject'      => (string)$obj->subject,
            'complexity'   => (string)$obj->complexity,
            'tickets_cost' => (int)$obj->tickets_cost,
            'carnet_ref'   => (string)$obj->carnet_ref,
            'remaining'    => max(0, (int)$obj->tickets_total - (int)$obj->tickets_used),
        );

        if ((int)$obj->client_validated === 1) {
            return array_merge($data, array('status' => 2)); // déjà validé — idempotent
        }

        // Vérifier l'expiration du token
        if (!empty($obj->date_token_expires)) {
            $expires_ts = (int)$db->jdate($obj->date_token_expires);
            if ($expires_ts > 0 && dol_now() > $expires_ts) {
                $db->query(
                    "DELETE FROM ".MAIN_DB_PREFIX."supportcredits_consumption
                     WHERE rowid = ".(int)$obj->rowid
                );
                dol_syslog('SupportCarnet::validateConsumptionByToken token expiré — consommation '.$obj->rowid.' annulée', LOG_WARNING);
                return $err(-4);
            }
        }

        // Carnet annulé ou périmé → impossible de valider
        if (in_array((int)$obj->carnet_status, array(self::STATUS_CANCELLED, self::STATUS_EXPIRED), true)) return $err(-5);

        $db->begin();

        // Marquer la consommation comme validée par le client
        $sql2 = "UPDATE ".MAIN_DB_PREFIX."supportcredits_consumption
                 SET client_validated = 1,
                     date_client_valid = '".$db->idate(dol_now())."',
                     validation_token = NULL
                 WHERE rowid = ".(int)$obj->rowid;
        if (!$db->query($sql2)) { $db->rollback(); return $err(-1); }

        // Débiter le carnet
        $sql3 = "UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                 SET tickets_used = tickets_used + ".(int)$obj->tickets_cost."
                 WHERE rowid = ".(int)$obj->fk_carnet;
        if (!$db->query($sql3)) { $db->rollback(); return $err(-1); }

        // Marquer comme épuisé si nécessaire
        $new_used = (int)$obj->tickets_used + (int)$obj->tickets_cost;
        $remaining_after = max(0, (int)$obj->tickets_total - $new_used);
        if ($new_used >= (int)$obj->tickets_total) {
            $db->query("UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                        SET status = ".self::STATUS_EXHAUSTED."
                        WHERE rowid = ".(int)$obj->fk_carnet);
        }

        $db->commit();

        dol_syslog(
            'SupportCarnet::validateConsumptionByToken con_id='.$obj->rowid
            .' carnet='.$obj->carnet_ref.' cost='.$obj->tickets_cost,
            LOG_INFO
        );

        $data['remaining'] = $remaining_after;
        return array_merge($data, array('status' => 1));
    }

    /**
     * Annule une consommation existante et recrédite le carnet.
     *
     * Une annulation est possible si :
     *  - La consommation existe (rowid valide)
     *  - Le carnet source est toujours accessible (non annulé)
     *
     * Le carnet passe de STATUS_EXHAUSTED à STATUS_ACTIVE si des tickets
     * sont recrédités alors qu'il était épuisé.
     *
     * @param  DoliDB $db        Instance base de données
     * @param  int    $con_id    rowid de la consommation à annuler
     * @param  int    $fk_user   ID de l'utilisateur qui annule
     * @return int    1=succès, -1=erreur SQL, -2=consommation introuvable, -3=carnet inaccessible
     */
    public static function cancelConsumption($db, int $con_id, int $fk_user): int
    {
        // Charger la consommation
        $sql = "SELECT c.rowid as con_id, c.fk_carnet, c.tickets_cost, c.client_validated
                FROM ".MAIN_DB_PREFIX."supportcredits_consumption c
                WHERE c.rowid = ".(int)$con_id;
        $resql = $db->query($sql);
        if (!$resql || $db->num_rows($resql) == 0) return -2;
        $con = $db->fetch_object($resql);

        // Charger le carnet
        $carnet = new SupportCarnet($db);
        if ($carnet->fetch((int)$con->fk_carnet) <= 0) return -3;
        if ($carnet->status == self::STATUS_CANCELLED) return -3;

        $db->begin();

        // Supprimer la ligne de consommation
        if (!$db->query("DELETE FROM ".MAIN_DB_PREFIX."supportcredits_consumption WHERE rowid = ".(int)$con_id)) {
            $db->rollback();
            return -1;
        }

        // Recréditer le carnet (seulement si la consommation avait bien été appliquée)
        if ($con->client_validated) {
            $new_used = max(0, (int)$carnet->tickets_used - (int)$con->tickets_cost);
            if (!$db->query("UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                             SET tickets_used = ".$new_used.", fk_user_modif = ".(int)$fk_user."
                             WHERE rowid = ".(int)$carnet->id)) {
                $db->rollback();
                return -1;
            }
            // Réactiver si le carnet était épuisé et qu'il a de nouveau des tickets
            if ($carnet->status == self::STATUS_EXHAUSTED && $new_used < $carnet->tickets_total) {
                $db->query("UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                            SET status = ".self::STATUS_ACTIVE."
                            WHERE rowid = ".(int)$carnet->id);
            }
        }

        $db->commit();

        dol_syslog(
            'SupportCarnet::cancelConsumption con_id='.$con_id
            .' carnet='.$carnet->ref.' user='.$fk_user,
            LOG_INFO
        );

        return 1;
    }

    /**
     * Retourne le résumé crédit d'un tiers (tous carnets actifs)
     */
    public static function getSummaryForSoc($db, $fk_soc)
    {
        $sql = "SELECT
                    COUNT(*) as nb_carnets,
                    SUM(tickets_total) as total_all,
                    SUM(tickets_used) as used_all,
                    SUM(tickets_total - tickets_used) as remaining_all,
                    MIN(date_end) as next_expiry
                FROM ".MAIN_DB_PREFIX."supportcredits_carnet
                WHERE fk_soc = ".(int)$fk_soc."
                AND status = ".self::STATUS_ACTIVE."
                AND date_end >= '".date('Y-m-d')."'";
        $resql = $db->query($sql);
        if (!$resql) return array();
        return $db->fetch_object($resql);
    }

    /**
     * Génère l'URL publique pour le portail client d'un tiers.
     *
     * Le token est calculé à partir du socid, de la clé de sécurité Dolibarr
     * et d'un sel fixe 'supportcredits'.
     *
     * @param  int    $fk_soc  ID du tiers (llx_societe.rowid)
     * @return string          URL complète du portail public
     */
    public static function getPublicUrl(int $fk_soc): string
    {
        $token = hash('sha256', $fk_soc . getDolGlobalString('MAIN_SECURITY_HASH') . 'supportcredits');
        $baseUrl = dol_buildpath('/supportcredits/supportcredits_public.php', 2);
        return $baseUrl . '?socid=' . $fk_soc . '&token=' . $token;
    }

    /**
     * Génère la prochaine référence séquentielle pour l'année en cours.
     * Extrait le numéro depuis le champ ref (pas depuis rowid) pour garantir
     * la continuité même après suppressions ou imports.
     *
     * @return string  Ex: CARNET-2025-00042
     */
    public function getNextRef(): string
    {
        $year = date('Y');
        // Extraire le numéro séquentiel maximal depuis les refs existantes
        $sql = "SELECT MAX(CAST(SUBSTRING_INDEX(ref, '-', -1) AS UNSIGNED)) AS maxnum
                FROM ".MAIN_DB_PREFIX."supportcredits_carnet
                WHERE ref LIKE 'CARNET-{$year}-%'";
        $resql = $this->db->query($sql);
        $num = 1;
        if ($resql) {
            $obj = $this->db->fetch_object($resql);
            if ($obj && $obj->maxnum) {
                $num = (int)$obj->maxnum + 1;
            }
        }
        return 'CARNET-' . $year . '-' . str_pad($num, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Retourne le libellé du statut
     */
    public function getLibStatut($mode = 0)
    {
        global $langs;
        $labels = array(
            self::STATUS_DRAFT     => array('label' => 'Brouillon', 'color' => 'status0'),
            self::STATUS_ACTIVE    => array('label' => 'Actif',      'color' => 'status4'),
            self::STATUS_EXHAUSTED => array('label' => 'Épuisé',     'color' => 'status8'),
            self::STATUS_EXPIRED   => array('label' => 'Périmé',     'color' => 'status1'),
            self::STATUS_CANCELLED => array('label' => 'Annulé',     'color' => 'status9'),
        );
        $s = isset($labels[$this->status]) ? $labels[$this->status] : $labels[0];
        if ($mode == 0) return $s['label'];
        if ($this->status == self::STATUS_EXPIRED) {
            return '<span class="badge badge-status1 badge-status" style="background-color:#e67e22;color:#fff" title="Carnet expiré">Périmé</span>';
        }
        return '<span class="badge '.$s['color'].'">'.$s['label'].'</span>';
    }

    /**
     * Retourne le libellé de complexité
     */
    public static function getComplexityLabel($complexity)
    {
        $labels = array(
            'simple'  => 'Simple (1 ticket)',
            'medium'  => 'Moyen (3 tickets)',
            'complex' => 'Complexe (5 tickets)',
            'custom'  => 'Évaluation libre',
        );
        return isset($labels[$complexity]) ? $labels[$complexity] : $complexity;
    }

    /**
     * Point d'entrée pour le scheduler Dolibarr (Configuration → Tâches planifiées).
     * Équivalent fonctionnel du script scripts/cron_alerts.php,
     * exécuté en contexte Dolibarr (session déjà ouverte, $db disponible).
     *
     * Enchaîne :
     *  1. Péremption des carnets expirés
     *  2. Alertes seuil bas (< N% restants sur dernier carnet)
     *  3. Alertes expiration proche (< N jours)
     *
     * @return int  0 = succès, 1 = erreur partielle (voir logs), -1 = erreur critique
     */
    public static function runCronAlerts(): int
    {
        global $db, $conf, $langs;

        if (!defined('DOL_DOCUMENT_ROOT')) return -1;

        // Inclure le script cron en réutilisant sa logique
        // Le script est conçu pour être inclus depuis différents contextes
        $script = dol_buildpath('/supportcredits/scripts/cron_alerts.php', 0);
        if (!file_exists($script)) {
            dol_syslog('SupportCredits::runCronAlerts — script cron introuvable : ' . $script, LOG_ERR);
            return -1;
        }

        // Le script cron détecte si DOL_DOCUMENT_ROOT est déjà défini
        // et skip le bootstrap dans ce cas
        ob_start();
        try {
            include $script;
        } catch (Exception $e) {
            ob_end_clean();
            dol_syslog('SupportCredits::runCronAlerts — exception : ' . $e->getMessage(), LOG_ERR);
            return -1;
        }
        $output = ob_get_clean();

        dol_syslog('SupportCredits::runCronAlerts — ' . trim($output), LOG_INFO);
        return 0;
    }

    /**
     * Crée un brouillon de facture à partir du carnet.
     *
     * Utilise le produit configuré via SUPPORTCREDITS_INVOICE_PRODUCT_ID
     * ou crée une ligne libre avec la description "Carnet de support - N tickets".
     * Le prix unitaire est pris depuis SUPPORTCREDITS_TICKET_PRICE.
     * La facture est liée au carnet via fk_facture.
     *
     * @param  object $user  Utilisateur Dolibarr courant
     * @return int           ID de la facture créée, ou -1 en cas d'erreur
     */
    public function createInvoiceFromCarnet($user)
    {
        global $conf, $langs;

        require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';

        $langs->load('supportcredits@supportcredits');

        // Paramètres de facturation
        $product_id  = getDolGlobalInt('SUPPORTCREDITS_INVOICE_PRODUCT_ID', 0);
        $ticket_price = (float) getDolGlobalString('SUPPORTCREDITS_TICKET_PRICE', '0');

        // Créer le brouillon de facture
        $facture = new Facture($this->db);
        $facture->socid       = $this->fk_soc;
        $facture->type        = Facture::TYPE_STANDARD;
        $facture->date        = dol_now();
        $facture->note_private = $langs->trans('SCInvoiceFromCarnet', $this->ref);
        $facture->fk_user_author = $user->id;

        $this->db->begin();

        $facture_id = $facture->create($user);
        if ($facture_id <= 0) {
            $this->error = $facture->error;
            $this->errors = $facture->errors;
            $this->db->rollback();
            return -1;
        }

        // Ajouter la ligne de facture
        $qty = (int) $this->tickets_total;
        $desc = $langs->trans('SCInvoiceLineDesc', $qty);

        if ($product_id > 0) {
            // Ligne avec produit/service
            $result = $facture->addline(
                $desc,              // desc
                $ticket_price,      // pu_ht
                $qty,               // qty
                0,                  // txtva (TVA auto depuis le produit)
                0,                  // txlocaltax1
                0,                  // txlocaltax2
                $product_id,        // fk_product
                0,                  // remise_percent
                '',                 // date_start
                '',                 // date_end
                0,                  // ventil
                0,                  // info_bits
                0,                  // fk_remise_except
                'HT',              // price_base_type
                $ticket_price,      // pu_ht (repeat)
                1                   // type (1=service)
            );
        } else {
            // Ligne libre sans produit
            $result = $facture->addline(
                $desc,              // desc
                $ticket_price,      // pu_ht
                $qty,               // qty
                0,                  // txtva
                0,                  // txlocaltax1
                0,                  // txlocaltax2
                0,                  // fk_product (0 = pas de produit)
                0,                  // remise_percent
                '',                 // date_start
                '',                 // date_end
                0,                  // ventil
                0,                  // info_bits
                0,                  // fk_remise_except
                'HT',              // price_base_type
                $ticket_price,      // pu_ht
                1                   // type (1=service)
            );
        }

        if ($result < 0) {
            $this->error = $facture->error;
            $this->errors = $facture->errors;
            $this->db->rollback();
            return -1;
        }

        // Lier la facture au carnet
        $sql = "UPDATE ".MAIN_DB_PREFIX."supportcredits_carnet
                SET fk_facture = ".(int)$facture_id.", fk_user_modif = ".(int)$user->id."
                WHERE rowid = ".(int)$this->id;
        if (!$this->db->query($sql)) {
            $this->error = $this->db->lasterror();
            $this->db->rollback();
            return -1;
        }
        $this->fk_facture = $facture_id;

        $this->db->commit();

        dol_syslog(get_class($this).'::createInvoiceFromCarnet carnet='.$this->ref.' facture_id='.$facture_id, LOG_INFO);
        return $facture_id;
    }

    // ============ PROACTIVE ALERT CRON (S2-3) ============

    /**
     * Cron: Send proactive email alerts for low-credit or expiring carnets.
     *
     * Groups all alertable carnets per thirdparty, sends one email per client
     * to the commercial contact. Skips clients already alerted within the
     * configured interval (SUPPORTCREDITS_ALERT_INTERVAL_DAYS).
     *
     * @return int  0 on success, -1 on error
     */
    public function cronAlertLowCredits()
    {
        global $conf, $langs, $user;

        $langs->load('supportcredits@supportcredits');

        if (empty(getDolGlobalString('SUPPORTCREDITS_ALERT_ENABLED'))) {
            $this->output = 'Proactive alerts disabled';
            return 0;
        }

        $thresholdPct = getDolGlobalInt('SUPPORTCREDITS_ALERT_THRESHOLD_PCT', 25);
        $expiryDays   = getDolGlobalInt('SUPPORTCREDITS_ALERT_EXPIRY_DAYS', 60);
        $intervalDays = getDolGlobalInt('SUPPORTCREDITS_ALERT_INTERVAL_DAYS', 7);

        $now = dol_now();
        $expiryLimit = dol_time_plus_duree($now, $expiryDays, 'd');
        $expiryLimitSql = $this->db->idate($expiryLimit);
        $nowSql = $this->db->idate($now);

        // Find active carnets that are low on credits or expiring soon
        $sql  = "SELECT c.rowid, c.ref, c.tickets_total, c.tickets_consumed,";
        $sql .= " c.date_start, c.date_end, c.fk_soc,";
        $sql .= " s.nom as soc_name,";
        $sql .= " COALESCE(sc.fk_user, 0) as commercial_id,";
        $sql .= " COALESCE(u.email, '') as commercial_email,";
        $sql .= " CONCAT(COALESCE(u.firstname,''),' ',COALESCE(u.lastname,'')) as commercial_name";
        $sql .= " FROM ".MAIN_DB_PREFIX."supportcredits_carnet c";
        $sql .= " JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c.fk_soc";
        $sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe_commerciaux sc ON sc.fk_soc = c.fk_soc";
        $sql .= " LEFT JOIN ".MAIN_DB_PREFIX."user u ON u.rowid = sc.fk_user";
        $sql .= " WHERE c.status = ".self::STATUS_ACTIVE;
        $sql .= " AND (";
        // Low credits condition
        $sql .= "   (c.tickets_total > 0 AND ((c.tickets_total - c.tickets_consumed) * 100 / c.tickets_total) <= ".(int) $thresholdPct.")";
        $sql .= "   OR ";
        // Expiring soon condition
        $sql .= "   (c.date_end IS NOT NULL AND c.date_end <= '".$this->db->escape($expiryLimitSql)."' AND c.date_end >= '".$this->db->escape($nowSql)."')";
        $sql .= " )";
        $sql .= " ORDER BY c.fk_soc, c.date_end ASC";

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->error = $this->db->lasterror();
            return -1;
        }

        // Group by thirdparty
        $bySoc = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $socId = (int) $obj->fk_soc;
            if (!isset($bySoc[$socId])) {
                $bySoc[$socId] = array(
                    'name' => $obj->soc_name,
                    'email' => $obj->commercial_email,
                    'commercial_name' => trim($obj->commercial_name),
                    'carnets' => array(),
                );
            }

            // Determine alert reasons
            $remaining = (int) $obj->tickets_total - (int) $obj->tickets_consumed;
            $pctRemaining = ((int) $obj->tickets_total > 0) ? round($remaining / (int) $obj->tickets_total * 100) : 0;
            $reasons = array();
            if ($pctRemaining <= $thresholdPct) {
                $reasons[] = 'low_credits';
            }
            $dateEndTs = $this->db->jdate($obj->date_end);
            $daysToExpiry = ($dateEndTs > 0) ? round(($dateEndTs - $now) / 86400) : 999;
            if ($daysToExpiry <= $expiryDays && $daysToExpiry >= 0) {
                $reasons[] = 'expiring';
            }

            $bySoc[$socId]['carnets'][] = array(
                'id' => (int) $obj->rowid,
                'ref' => $obj->ref,
                'remaining' => $remaining,
                'total' => (int) $obj->tickets_total,
                'pct_remaining' => $pctRemaining,
                'date_end' => $obj->date_end,
                'days_to_expiry' => $daysToExpiry,
                'reasons' => $reasons,
            );
        }
        $this->db->free($resql);

        if (empty($bySoc)) {
            $this->output = 'No carnets to alert';
            return 0;
        }

        // Check interval: skip clients alerted recently
        require_once DOL_DOCUMENT_ROOT.'/core/class/CMailFile.class.php';

        $from = getDolGlobalString('MAIN_MAIL_EMAIL_FROM', 'noreply@example.com');
        $sentCount = 0;

        foreach ($bySoc as $socId => $socData) {
            // Check last alert via actioncomm
            if ($intervalDays > 0) {
                $intervalTs = dol_time_plus_duree($now, -$intervalDays, 'd');
                $intervalSql = $this->db->idate($intervalTs);
                $sqlCheck = "SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."actioncomm";
                $sqlCheck .= " WHERE fk_soc = ".$socId;
                $sqlCheck .= " AND code = 'SUPPORTCREDITS_ALERT'";
                $sqlCheck .= " AND datep >= '".$this->db->escape($intervalSql)."'";
                $rCheck = $this->db->query($sqlCheck);
                if ($rCheck && ($oCheck = $this->db->fetch_object($rCheck))) {
                    if ((int) $oCheck->nb > 0) continue; // Already alerted recently
                }
            }

            $to = !empty($socData['email']) ? $socData['email'] : $from;
            $companyName = getDolGlobalString('MAIN_INFO_SOCIETE_NOM', 'Dolibarr');
            $subject = $langs->trans('SCAlertSubject', $companyName, $socData['name']);

            // Build HTML email
            $body = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>';
            $body .= '<p>'.$langs->trans('SCAlertGreeting', dol_escape_htmltag($socData['commercial_name'])).'</p>';
            $body .= '<p>'.$langs->trans('SCAlertIntro', dol_escape_htmltag($socData['name'])).'</p>';

            $body .= '<table border="1" cellpadding="6" cellspacing="0" style="border-collapse:collapse;font-size:13px">';
            $body .= '<tr style="background:#f0f0f0">';
            $body .= '<th>Carnet</th>';
            $body .= '<th>'.$langs->trans('SCAlertRemaining').'</th>';
            $body .= '<th>'.$langs->trans('SCAlertExpiry').'</th>';
            $body .= '<th>'.$langs->trans('Reason').'</th>';
            $body .= '</tr>';

            foreach ($socData['carnets'] as $c) {
                $reasonLabels = array();
                if (in_array('low_credits', $c['reasons'])) {
                    $reasonLabels[] = '<span style="color:#e74c3c">'.$langs->trans('SCAlertLowBody').'</span>';
                }
                if (in_array('expiring', $c['reasons'])) {
                    $reasonLabels[] = '<span style="color:#e67e22">'.$langs->trans('SCAlertExpiryBody').'</span>';
                }
                $cardUrl = dol_buildpath('/supportcredits/card.php', 2).'?id='.(int) $c['id'];

                $body .= '<tr>';
                $body .= '<td><a href="'.$cardUrl.'">'.dol_escape_htmltag($c['ref']).'</a></td>';
                $body .= '<td class="center">'.(int) $c['remaining'].' / '.(int) $c['total'].' ('.$c['pct_remaining'].'%)</td>';
                $body .= '<td class="center">'.($c['date_end'] ? dol_print_date($this->db->jdate($c['date_end']), 'day') : '-');
                if ($c['days_to_expiry'] <= $expiryDays) {
                    $body .= ' <strong>('.(int) $c['days_to_expiry'].'j)</strong>';
                }
                $body .= '</td>';
                $body .= '<td>'.implode('<br>', $reasonLabels).'</td>';
                $body .= '</tr>';
            }
            $body .= '</table>';
            $body .= '</body></html>';

            $mail = new CMailFile($subject, $to, $from, $body, array(), array(), array(), '', '', 0, 1);
            if ($mail->sendfile()) {
                $sentCount++;

                // Log in actioncomm to track alert interval
                $sqlInsert = "INSERT INTO ".MAIN_DB_PREFIX."actioncomm";
                $sqlInsert .= " (datec, datep, fk_soc, code, label, percent, fk_user_action, entity)";
                $sqlInsert .= " VALUES ('".$this->db->idate($now)."', '".$this->db->idate($now)."',";
                $sqlInsert .= " ".$socId.", 'SUPPORTCREDITS_ALERT',";
                $sqlInsert .= " '".$this->db->escape('Alerte carnet support: '.$socData['name'])."',";
                $sqlInsert .= " -1, ".(int) $user->id.", ".(int) $conf->entity.")";
                $this->db->query($sqlInsert);
            }
        }

        $this->output = $sentCount.' alert email(s) sent for '.count($bySoc).' client(s)';
        return 0;
    }
}
