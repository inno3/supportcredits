<?php
/* Copyright (C) 2026 inno³ <hello@inno3.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Luracast\Restler\RestException;

/**
 * SupportCredits REST API
 *
 * Exposes carnet (ticket book) data for n8n workflows and external integrations.
 *
 * Restler routing: class name SupportcreditsApi → prefix /supportcreditsapi/
 *
 * @access protected
 * @class  DolibarrApiAccess {@requires user,external}
 */
class SupportcreditsApi extends DolibarrApi
{
    /** @var DoliDB */
    public $db;

    public function __construct()
    {
        global $db;
        $this->db = $db;
        // Lazy-load inside constructor to avoid Restler CommentParser OOM
        dol_include_once('/supportcredits/class/supportcarnet.class.php');
    }

    /**
     * List carnets
     *
     * Return list of support credit carnets with optional filtering.
     *
     * @param  string $sortfield   Sort field (default: date_end)
     * @param  string $sortorder   Sort order ASC or DESC
     * @param  int    $limit       Limit (default 20, max 100)
     * @param  int    $page        Page number (0-based)
     * @param  int    $socid       Filter by thirdparty ID
     * @param  int    $status      Filter by status (-1 = all)
     * @return array               List of carnet objects
     *
     * @url    GET /carnets
     */
    public function listCarnets($sortfield = 'date_end', $sortorder = 'ASC', $limit = 20, $page = 0, $socid = 0, $status = -1)
    {
        if (!DolibarrApiAccess::$user->hasRight('supportcredits', 'read')) {
            throw new RestException(403, 'Permission denied');
        }

        // Sanitize
        $limit = min(max(1, (int) $limit), 100);
        $page = max(0, (int) $page);
        $allowedSort = array('date_end', 'date_start', 'ref', 'status', 'tickets_total', 'rowid');
        if (!in_array($sortfield, $allowedSort)) {
            $sortfield = 'date_end';
        }
        $sortorder = strtoupper($sortorder) === 'DESC' ? 'DESC' : 'ASC';

        $sql = "SELECT c.rowid, c.ref, c.fk_soc, c.tickets_total, c.tickets_used,";
        $sql .= " (c.tickets_total - c.tickets_used) AS tickets_remaining,";
        $sql .= " c.status, c.date_start, c.date_end, c.date_creation,";
        $sql .= " c.fk_contrat, c.fk_commande, c.fk_product,";
        $sql .= " c.note_public,";
        $sql .= " s.nom AS thirdparty_name";
        $sql .= " FROM ".MAIN_DB_PREFIX."supportcredits_carnet c";
        $sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c.fk_soc";
        $sql .= " WHERE c.fk_soc IN (SELECT rowid FROM ".MAIN_DB_PREFIX."societe WHERE entity IN (".getEntity('societe')."))";

        if ((int) $socid > 0) {
            $sql .= " AND c.fk_soc = ".(int) $socid;
        }
        if ((int) $status >= 0) {
            $sql .= " AND c.status = ".(int) $status;
        }

        $sql .= $this->db->order('c.'.$sortfield, $sortorder);
        $offset = $limit * $page;
        $sql .= $this->db->plimit($limit + 1, $offset);

        $resql = $this->db->query($sql);
        if (!$resql) {
            throw new RestException(500, 'SQL error: '.$this->db->lasterror());
        }

        $list = array();
        $num = $this->db->num_rows($resql);
        $i = 0;
        while ($i < min($num, $limit)) {
            $obj = $this->db->fetch_object($resql);
            $item = new \stdClass();
            $item->id = (int) $obj->rowid;
            $item->ref = $obj->ref;
            $item->fk_soc = (int) $obj->fk_soc;
            $item->thirdparty_name = $obj->thirdparty_name;
            $item->tickets_total = (int) $obj->tickets_total;
            $item->tickets_used = (int) $obj->tickets_used;
            $item->tickets_remaining = max(0, (int) $obj->tickets_remaining);
            $item->status = (int) $obj->status;
            $item->date_start = $obj->date_start;
            $item->date_end = $obj->date_end;
            $item->date_creation = $obj->date_creation;
            $item->fk_contrat = $obj->fk_contrat ? (int) $obj->fk_contrat : null;
            $item->fk_commande = $obj->fk_commande ? (int) $obj->fk_commande : null;
            $item->note_public = $obj->note_public;
            $list[] = $item;
            $i++;
        }

        return $list;
    }

    /**
     * Get carnet by ID
     *
     * @param  int   $id  Carnet ID
     * @return \stdClass   Carnet data with consumptions
     *
     * @url    GET /carnets/{id}
     */
    public function getCarnet($id)
    {
        if (!DolibarrApiAccess::$user->hasRight('supportcredits', 'read')) {
            throw new RestException(403, 'Permission denied');
        }

        $id = (int) $id;
        $carnet = new SupportCarnet($this->db);
        if ($carnet->fetch($id) <= 0) {
            throw new RestException(404, 'Carnet not found');
        }

        // Build lightweight response
        $data = new \stdClass();
        $data->id = (int) $carnet->id;
        $data->ref = $carnet->ref;
        $data->fk_soc = (int) $carnet->fk_soc;
        $data->tickets_total = (int) $carnet->tickets_total;
        $data->tickets_used = (int) $carnet->tickets_used;
        $data->tickets_remaining = $carnet->getTicketsRemaining();
        $data->status = (int) $carnet->status;
        $data->date_start = $carnet->date_start;
        $data->date_end = $carnet->date_end;
        $data->date_creation = $carnet->date_creation;
        $data->fk_contrat = $carnet->fk_contrat ? (int) $carnet->fk_contrat : null;
        $data->fk_commande = $carnet->fk_commande ? (int) $carnet->fk_commande : null;
        $data->fk_product = $carnet->fk_product ? (int) $carnet->fk_product : null;
        $data->note_public = $carnet->note_public;
        $data->note_private = $carnet->note_private;

        // Fetch thirdparty name
        $sql_soc = "SELECT nom FROM ".MAIN_DB_PREFIX."societe WHERE rowid = ".(int) $carnet->fk_soc;
        $res_soc = $this->db->query($sql_soc);
        if ($res_soc && ($obj_soc = $this->db->fetch_object($res_soc))) {
            $data->thirdparty_name = $obj_soc->nom;
        }

        // Fetch consumptions
        $data->consumptions = array();
        $sql_con = "SELECT con.rowid, con.fk_ticket, con.tickets_cost, con.complexity,";
        $sql_con .= " con.date_qualify, con.client_validated, con.note,";
        $sql_con .= " t.ref AS ticket_ref, t.subject AS ticket_subject";
        $sql_con .= " FROM ".MAIN_DB_PREFIX."supportcredits_consumption con";
        $sql_con .= " LEFT JOIN ".MAIN_DB_PREFIX."ticket t ON t.rowid = con.fk_ticket";
        $sql_con .= " WHERE con.fk_carnet = ".(int) $id;
        $sql_con .= " ORDER BY con.date_qualify DESC";

        $res_con = $this->db->query($sql_con);
        if ($res_con) {
            while ($obj_con = $this->db->fetch_object($res_con)) {
                $con = new \stdClass();
                $con->id = (int) $obj_con->rowid;
                $con->fk_ticket = (int) $obj_con->fk_ticket;
                $con->ticket_ref = $obj_con->ticket_ref;
                $con->ticket_subject = $obj_con->ticket_subject;
                $con->tickets_cost = (int) $obj_con->tickets_cost;
                $con->complexity = $obj_con->complexity;
                $con->date_qualify = $obj_con->date_qualify;
                $con->client_validated = (int) $obj_con->client_validated;
                $con->note = $obj_con->note;
                $data->consumptions[] = $con;
            }
        }

        return $data;
    }

    /**
     * Liste tous les carnets actifs avec leur solde de tickets restants.
     *
     * Retourne pour chaque carnet : id, ref, tiers, tickets_total, tickets_used, tickets_remaining, statut, date_end.
     * Utile pour les alertes automatiques (workflow n8n).
     *
     * @param int $threshold Seuil d'alerte : retourne uniquement les carnets avec tickets_remaining <= threshold. 0 = tous.
     * @param int $socid     Filtrer par tiers (0 = tous)
     * @return array
     *
     * @url GET /carnets/balances
     */
    public function getBalances($threshold = 0, $socid = 0)
    {
        if (!DolibarrApiAccess::$user->hasRight('supportcredits', 'read')) {
            throw new RestException(403, 'Forbidden');
        }

        $threshold = (int) $threshold;
        $socid     = (int) $socid;

        $sql  = "SELECT c.rowid AS id, c.ref, c.fk_soc,";
        $sql .= " s.nom AS thirdparty_name,";
        $sql .= " c.tickets_total, c.tickets_used,";
        $sql .= " (c.tickets_total - c.tickets_used) AS tickets_remaining,";
        $sql .= " c.status, c.date_end";
        $sql .= " FROM ".MAIN_DB_PREFIX."supportcredits_carnet c";
        $sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c.fk_soc";
        $sql .= " WHERE c.fk_soc IN (SELECT rowid FROM ".MAIN_DB_PREFIX."societe WHERE entity IN (".getEntity('societe')."))";
        $sql .= " AND c.status = ".SupportCarnet::STATUS_ACTIVE;

        if ($socid > 0) {
            $sql .= " AND c.fk_soc = ".$socid;
        }

        if ($threshold > 0) {
            $sql .= " AND (c.tickets_total - c.tickets_used) <= ".$threshold;
        }

        $sql .= " ORDER BY (c.tickets_total - c.tickets_used) ASC, c.date_end ASC";

        $resql = $this->db->query($sql);
        if (!$resql) {
            throw new RestException(500, 'SQL error: '.$this->db->lasterror());
        }

        $list = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $item = new \stdClass();
            $item->id                = (int) $obj->id;
            $item->ref               = $obj->ref;
            $item->fk_soc            = (int) $obj->fk_soc;
            $item->thirdparty_name   = $obj->thirdparty_name;
            $item->tickets_total     = (int) $obj->tickets_total;
            $item->tickets_used      = (int) $obj->tickets_used;
            $item->tickets_remaining = max(0, (int) $obj->tickets_remaining);
            $item->status            = (int) $obj->status;
            $item->date_end          = $obj->date_end;
            $list[] = $item;
        }
        $this->db->free($resql);

        return $list;
    }

    /**
     * Get carnets in alert state (threshold alerts for expiry and low credits)
     *
     * Returns carnets that are nearly exhausted (remaining < threshold),
     * expired, or about to expire (within expiry_days).
     *
     * @param  int $threshold   Minimum remaining tickets to trigger alert (default 3)
     * @param  int $expiry_days Days before expiration to include in alerts (default 60)
     * @return array            List of carnet alert objects
     *
     * @url    GET /carnets/alerts
     */
    public function getAlerts($threshold = 3, $expiry_days = 60)
    {
        if (!DolibarrApiAccess::$user->hasRight('supportcredits', 'read')) {
            throw new RestException(403, 'Permission denied');
        }

        $threshold = max(1, (int) $threshold);
        $expiry_days = max(1, (int) $expiry_days);

        // Active carnets with low remaining OR expiring soon
        $sql = "SELECT c.rowid, c.ref, c.fk_soc, c.tickets_total, c.tickets_used,";
        $sql .= " (c.tickets_total - c.tickets_used) AS tickets_remaining,";
        $sql .= " c.status, c.date_start, c.date_end,";
        $sql .= " DATEDIFF(c.date_end, CURDATE()) AS days_left,";
        $sql .= " s.nom AS thirdparty_name, s.email AS thirdparty_email";
        $sql .= " FROM ".MAIN_DB_PREFIX."supportcredits_carnet c";
        $sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c.fk_soc";
        $sql .= " WHERE c.fk_soc IN (SELECT rowid FROM ".MAIN_DB_PREFIX."societe WHERE entity IN (".getEntity('societe')."))";
        $sql .= " AND (";
        // Case 1: active carnet with low remaining tickets
        $sql .= "   (c.status = ".SupportCarnet::STATUS_ACTIVE." AND (c.tickets_total - c.tickets_used) < ".(int) $threshold.")";
        // Case 2: active carnet expiring soon
        $sql .= "   OR (c.status = ".SupportCarnet::STATUS_ACTIVE." AND DATEDIFF(c.date_end, CURDATE()) BETWEEN 0 AND ".(int) $expiry_days.")";
        // Case 3: recently expired (last 30 days)
        $sql .= "   OR (c.status = ".SupportCarnet::STATUS_EXPIRED." AND DATEDIFF(CURDATE(), c.date_end) <= 30)";
        // Case 4: recently exhausted
        $sql .= "   OR (c.status = ".SupportCarnet::STATUS_EXHAUSTED.")";
        $sql .= " )";
        $sql .= " ORDER BY c.status ASC, (c.tickets_total - c.tickets_used) ASC, c.date_end ASC";

        $resql = $this->db->query($sql);
        if (!$resql) {
            throw new RestException(500, 'SQL error: '.$this->db->lasterror());
        }

        $alerts = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $item = new \stdClass();
            $item->id = (int) $obj->rowid;
            $item->ref = $obj->ref;
            $item->fk_soc = (int) $obj->fk_soc;
            $item->thirdparty_name = $obj->thirdparty_name;
            $item->thirdparty_email = $obj->thirdparty_email;
            $item->tickets_total = (int) $obj->tickets_total;
            $item->tickets_used = (int) $obj->tickets_used;
            $item->tickets_remaining = max(0, (int) $obj->tickets_remaining);
            $item->status = (int) $obj->status;
            $item->date_end = $obj->date_end;
            $item->days_left = (int) $obj->days_left;

            // Determine alert reasons
            $reasons = array();
            $remaining = max(0, (int) $obj->tickets_remaining);
            if ($obj->status == SupportCarnet::STATUS_EXHAUSTED) {
                $reasons[] = 'exhausted';
            } elseif ($obj->status == SupportCarnet::STATUS_EXPIRED) {
                $reasons[] = 'expired';
            } else {
                if ($remaining < $threshold) {
                    $reasons[] = 'low_credits';
                }
                if ((int) $obj->days_left <= $expiry_days && (int) $obj->days_left >= 0) {
                    $reasons[] = 'expiring_soon';
                }
            }
            $item->alert_reasons = $reasons;

            $alerts[] = $item;
        }

        return $alerts;
    }

    /**
     * Get balance summary for a thirdparty
     *
     * Returns the total remaining tickets across all active carnets
     * for the given thirdparty, plus per-carnet breakdown.
     *
     * @param  int $socid  Thirdparty ID
     * @return \stdClass   Balance summary
     *
     * @url    GET /balance/{socid}
     */
    public function getBalance($socid)
    {
        if (!DolibarrApiAccess::$user->hasRight('supportcredits', 'read')) {
            throw new RestException(403, 'Permission denied');
        }

        $socid = (int) $socid;
        if ($socid <= 0) {
            throw new RestException(400, 'Invalid socid');
        }

        $sql = "SELECT c.rowid, c.ref, c.tickets_total, c.tickets_used,";
        $sql .= " (c.tickets_total - c.tickets_used) AS remaining,";
        $sql .= " c.date_end, DATEDIFF(c.date_end, CURDATE()) AS days_left";
        $sql .= " FROM ".MAIN_DB_PREFIX."supportcredits_carnet c";
        $sql .= " WHERE c.fk_soc = ".(int) $socid;
        $sql .= " AND c.status = ".SupportCarnet::STATUS_ACTIVE;
        $sql .= " AND c.date_end >= CURDATE()";
        $sql .= " ORDER BY c.date_end ASC";

        $resql = $this->db->query($sql);
        if (!$resql) {
            throw new RestException(500, 'SQL error: '.$this->db->lasterror());
        }

        $result = new \stdClass();
        $result->socid = $socid;
        $result->total_remaining = 0;
        $result->nb_active_carnets = 0;
        $result->carnets = array();

        while ($obj = $this->db->fetch_object($resql)) {
            $rem = max(0, (int) $obj->remaining);
            $result->total_remaining += $rem;
            $result->nb_active_carnets++;

            $c = new \stdClass();
            $c->id = (int) $obj->rowid;
            $c->ref = $obj->ref;
            $c->tickets_total = (int) $obj->tickets_total;
            $c->tickets_used = (int) $obj->tickets_used;
            $c->tickets_remaining = $rem;
            $c->date_end = $obj->date_end;
            $c->days_left = (int) $obj->days_left;
            $result->carnets[] = $c;
        }

        // Fetch thirdparty name
        $sql_soc = "SELECT nom FROM ".MAIN_DB_PREFIX."societe WHERE rowid = ".(int) $socid;
        $res_soc = $this->db->query($sql_soc);
        if ($res_soc && ($obj_soc = $this->db->fetch_object($res_soc))) {
            $result->thirdparty_name = $obj_soc->nom;
        }

        return $result;
    }
}
