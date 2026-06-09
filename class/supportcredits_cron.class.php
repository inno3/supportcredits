<?php
/**
 * SupportCredits — Classe cron pour les alertes automatiques
 *
 * Vérifie quotidiennement les carnets de support et envoie des alertes :
 * - Carnets avec moins de X% de crédits restants
 * - Carnets expirant dans moins de X jours
 *
 * @package SupportCredits
 * @author  inno³
 * @version 1.12.0
 */

dol_include_once('/supportcredits/class/supportcarnet.class.php');

class SupportCreditsCron
{
    /** @var DoliDB */
    public $db;

    /** @var string Output message for Dolibarr cron scheduler */
    public $output = '';

    /** @var string Error message */
    public $error = '';

    /**
     * Constructor
     *
     * @param DoliDB $db Database handler
     */
    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Cron job: check support credit alerts and send recap email.
     *
     * 1. Find active carnets with low credits (< threshold %)
     * 2. Find active carnets expiring within configured days
     * 3. Check tracking table to avoid duplicate alerts
     * 4. Send a single recap email with all alerts
     *
     * @return int 0 on success, -1 on error
     */
    public function cronCheckAlerts()
    {
        global $conf, $langs;

        $langs->load('supportcredits@supportcredits');

        $thresholdPct = getDolGlobalInt('SUPPORTCREDITS_ALERT_THRESHOLD', 20);
        $alertDays    = getDolGlobalInt('SUPPORTCREDITS_ALERT_DAYS', 30);
        $alertEmail   = getDolGlobalString('SUPPORTCREDITS_ALERT_EMAIL', '');
        if (empty($alertEmail)) {
            $alertEmail = getDolGlobalString('MAIN_MAIL_EMAIL_FROM', '');
        }

        if (empty($alertEmail)) {
            $this->output = 'No alert email configured (SUPPORTCREDITS_ALERT_EMAIL or MAIN_MAIL_EMAIL_FROM)';
            dol_syslog('SupportCreditsCron::cronCheckAlerts — ' . $this->output, LOG_WARNING);
            return 0;
        }

        $now = dol_now();
        $nowDate = dol_print_date($now, '%Y-%m-%d');
        $expiryLimit = dol_time_plus_duree($now, $alertDays, 'd');
        $expiryLimitDate = dol_print_date($expiryLimit, '%Y-%m-%d');

        $alerts = array();

        // ── 1. Low credits: (tickets_total - tickets_used) / tickets_total < threshold
        $sql  = "SELECT c.rowid, c.ref, c.tickets_total, c.tickets_used,";
        $sql .= " c.date_end, c.fk_soc, s.nom as soc_name";
        $sql .= " FROM " . MAIN_DB_PREFIX . "supportcredits_carnet c";
        $sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "societe s ON s.rowid = c.fk_soc";
        $sql .= " WHERE c.status = " . SupportCarnet::STATUS_ACTIVE;
        $sql .= " AND c.tickets_total > 0";
        $sql .= " AND ((c.tickets_total - c.tickets_used) * 100 / c.tickets_total) < " . (int) $thresholdPct;
        $sql .= " AND c.date_end >= '" . $this->db->escape($nowDate) . "'";

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->error = $this->db->lasterror();
            dol_syslog('SupportCreditsCron::cronCheckAlerts SQL error: ' . $this->error, LOG_ERR);
            return -1;
        }

        while ($obj = $this->db->fetch_object($resql)) {
            // Check if alert already sent recently
            if ($this->isAlertAlreadySent((int) $obj->rowid, 'low_credits')) {
                continue;
            }
            $remaining = (int) $obj->tickets_total - (int) $obj->tickets_used;
            $pct = round($remaining * 100 / (int) $obj->tickets_total);
            $alerts[] = array(
                'carnet_id'  => (int) $obj->rowid,
                'ref'        => $obj->ref,
                'soc_name'   => $obj->soc_name,
                'remaining'  => $remaining,
                'total'      => (int) $obj->tickets_total,
                'pct'        => $pct,
                'date_end'   => $obj->date_end,
                'alert_type' => 'low_credits',
            );
        }
        $this->db->free($resql);

        // ── 2. Expiring soon: date_end within alert_days
        $sql  = "SELECT c.rowid, c.ref, c.tickets_total, c.tickets_used,";
        $sql .= " c.date_end, c.fk_soc, s.nom as soc_name";
        $sql .= " FROM " . MAIN_DB_PREFIX . "supportcredits_carnet c";
        $sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "societe s ON s.rowid = c.fk_soc";
        $sql .= " WHERE c.status = " . SupportCarnet::STATUS_ACTIVE;
        $sql .= " AND c.date_end >= '" . $this->db->escape($nowDate) . "'";
        $sql .= " AND c.date_end <= '" . $this->db->escape($expiryLimitDate) . "'";
        $sql .= " AND (c.tickets_total - c.tickets_used) > 0";

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->error = $this->db->lasterror();
            dol_syslog('SupportCreditsCron::cronCheckAlerts SQL error: ' . $this->error, LOG_ERR);
            return -1;
        }

        while ($obj = $this->db->fetch_object($resql)) {
            // Check if alert already sent recently
            if ($this->isAlertAlreadySent((int) $obj->rowid, 'expiring')) {
                continue;
            }
            // Avoid duplicates if carnet already in alerts from low_credits
            $already = false;
            foreach ($alerts as $a) {
                if ($a['carnet_id'] === (int) $obj->rowid && $a['alert_type'] === 'expiring') {
                    $already = true;
                    break;
                }
            }
            if ($already) {
                continue;
            }

            $remaining = (int) $obj->tickets_total - (int) $obj->tickets_used;
            $alerts[] = array(
                'carnet_id'  => (int) $obj->rowid,
                'ref'        => $obj->ref,
                'soc_name'   => $obj->soc_name,
                'remaining'  => $remaining,
                'total'      => (int) $obj->tickets_total,
                'pct'        => ((int) $obj->tickets_total > 0) ? round($remaining * 100 / (int) $obj->tickets_total) : 0,
                'date_end'   => $obj->date_end,
                'alert_type' => 'expiring',
            );
        }
        $this->db->free($resql);

        // ── 3. No alerts? Nothing to do
        if (empty($alerts)) {
            $this->output = $langs->transnoentities('SCAlertNone');
            dol_syslog('SupportCreditsCron::cronCheckAlerts — ' . $this->output, LOG_INFO);
            return 0;
        }

        // ── 4. Build and send recap email
        $subject = $langs->transnoentities('SCCronAlertSubject');

        $body = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>';
        $body .= '<div style="font-family:Arial,sans-serif;max-width:700px;margin:auto;padding:20px">';
        $body .= '<h2 style="color:#e67e22;margin:0 0 16px">' . dol_escape_htmltag($subject) . '</h2>';
        $body .= '<p>' . count($alerts) . ' carnet(s) en alerte :</p>';

        $body .= '<table border="1" cellpadding="6" cellspacing="0" style="border-collapse:collapse;font-size:13px;width:100%">';
        $body .= '<tr style="background:#f0f0f0">';
        $body .= '<th>' . $langs->transnoentities('SCAlertClient') . '</th>';
        $body .= '<th>' . $langs->transnoentities('SCAlertRef') . '</th>';
        $body .= '<th>' . $langs->transnoentities('SCCronAlertRemaining') . '</th>';
        $body .= '<th>' . $langs->transnoentities('SCAlertExpDate') . '</th>';
        $body .= '<th>' . $langs->transnoentities('SCAlertType') . '</th>';
        $body .= '</tr>';

        foreach ($alerts as $a) {
            $typeLabel = '';
            if ($a['alert_type'] === 'low_credits') {
                $typeLabel = '<span style="color:#e74c3c">' . $langs->transnoentities('SCAlertLowCredits') . '</span>';
            } elseif ($a['alert_type'] === 'expiring') {
                $typeLabel = '<span style="color:#e67e22">' . $langs->transnoentities('SCAlertExpiring') . '</span>';
            }

            $body .= '<tr>';
            $body .= '<td>' . dol_escape_htmltag($a['soc_name']) . '</td>';
            $body .= '<td>' . dol_escape_htmltag($a['ref']) . '</td>';
            $body .= '<td style="text-align:center">' . (int) $a['remaining'] . ' / ' . (int) $a['total'] . ' (' . (int) $a['pct'] . '%)</td>';
            $body .= '<td style="text-align:center">' . ($a['date_end'] ? dol_print_date(dol_stringtotime($a['date_end']), 'day') : '-') . '</td>';
            $body .= '<td>' . $typeLabel . '</td>';
            $body .= '</tr>';
        }

        $body .= '</table>';
        $body .= '<hr style="margin-top:28px">';
        $body .= '<p style="font-size:12px;color:#888">inno&sup3; &mdash; Alerte automatique SupportCredits</p>';
        $body .= '</div></body></html>';

        require_once DOL_DOCUMENT_ROOT . '/core/class/CMailFile.class.php';

        $from = getDolGlobalString('MAIN_MAIL_EMAIL_FROM', '');
        if (empty($from)) {
            dol_syslog('SupportCredits cron: MAIN_MAIL_EMAIL_FROM not configured', LOG_WARNING);
            return -1;
        }

        $mail = new CMailFile(
            $subject,
            $alertEmail,
            $from,
            $body,
            array(), array(), array(),
            '', '',
            0, 1  // ishtml=1
        );

        $result = $mail->sendfile();
        if ($result) {
            // Record alerts in tracking table
            foreach ($alerts as $a) {
                $this->recordAlert((int) $a['carnet_id'], $a['alert_type']);
            }
            $this->output = $langs->transnoentities('SCAlertSent', count($alerts));
            dol_syslog('SupportCreditsCron::cronCheckAlerts — ' . $this->output, LOG_INFO);
        } else {
            $this->error = 'Failed to send alert email to ' . $alertEmail;
            dol_syslog('SupportCreditsCron::cronCheckAlerts — ' . $this->error, LOG_ERR);
            return -1;
        }

        return 0;
    }

    /**
     * Check if an alert was already sent for this carnet/type today.
     *
     * Uses llx_supportcredits_alerts tracking table.
     * An alert is considered "already sent" if one exists for the same day.
     *
     * @param int    $fk_carnet Carnet ID
     * @param string $alert_type Alert type (low_credits, expiring)
     * @return bool true if already sent today
     */
    private function isAlertAlreadySent($fk_carnet, $alert_type)
    {
        global $conf;

        $today = dol_print_date(dol_now(), '%Y-%m-%d');

        $sql  = "SELECT rowid FROM " . MAIN_DB_PREFIX . "supportcredits_alerts";
        $sql .= " WHERE fk_carnet = " . (int) $fk_carnet;
        $sql .= " AND alert_type = '" . $this->db->escape($alert_type) . "'";
        $sql .= " AND DATE(date_sent) = '" . $this->db->escape($today) . "'";
        $sql .= " AND entity = " . (int) $conf->entity;

        $resql = $this->db->query($sql);
        if ($resql) {
            $obj = $this->db->fetch_object($resql);
            $this->db->free($resql);
            return !empty($obj);
        }

        // If table doesn't exist yet (pre-migration), don't block alerts
        return false;
    }

    /**
     * Record that an alert was sent for a carnet.
     *
     * Uses INSERT ... ON DUPLICATE KEY UPDATE to upsert the tracking row.
     *
     * @param int    $fk_carnet Carnet ID
     * @param string $alert_type Alert type (low_credits, expiring)
     * @return void
     */
    private function recordAlert($fk_carnet, $alert_type)
    {
        global $conf;

        $now = dol_print_date(dol_now(), '%Y-%m-%d %H:%M:%S');

        // Use REPLACE to handle the unique constraint (fk_carnet, alert_type, entity)
        $sql  = "REPLACE INTO " . MAIN_DB_PREFIX . "supportcredits_alerts";
        $sql .= " (fk_carnet, alert_type, date_sent, entity)";
        $sql .= " VALUES (" . (int) $fk_carnet . ", '" . $this->db->escape($alert_type) . "',";
        $sql .= " '" . $this->db->escape($now) . "', " . (int) $conf->entity . ")";

        $this->db->query($sql);
    }
}
