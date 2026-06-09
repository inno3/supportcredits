-- Module SupportCredits - Table de tracking des alertes envoyées
-- Permet d'éviter les doublons d'alertes pour un même carnet

CREATE TABLE IF NOT EXISTS llx_supportcredits_alerts (
    rowid       INTEGER     NOT NULL AUTO_INCREMENT PRIMARY KEY,
    fk_carnet   INTEGER     NOT NULL,
    alert_type  VARCHAR(32) NOT NULL,
    date_sent   DATETIME    NOT NULL,
    entity      INTEGER     DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
