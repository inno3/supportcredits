-- Module SupportCredits - Table des carnets de tickets
-- Un carnet = un lot de N tickets acheté par un client avec une date de validité

CREATE TABLE IF NOT EXISTS llx_supportcredits_carnet (
    rowid         INTEGER     NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ref           VARCHAR(30) NOT NULL,                         -- ex: CARNET-2024-00001
    fk_soc        INTEGER     NOT NULL,                         -- lien vers llx_societe
    fk_contrat    INTEGER     DEFAULT NULL,                     -- lien vers llx_contrat (optionnel)
    fk_commande   INTEGER     DEFAULT NULL,                     -- lien vers llx_commande (optionnel)
    fk_product    INTEGER     DEFAULT NULL,                     -- produit qui a déclenché la création
    
    -- Paramètres du carnet
    tickets_total   INTEGER   NOT NULL DEFAULT 20,              -- nb total de tickets dans ce carnet
    tickets_used    INTEGER   NOT NULL DEFAULT 0,               -- nb de tickets consommés
    
    -- Dates
    date_creation   DATETIME  NOT NULL,
    date_start      DATE      NOT NULL,                         -- date de début de validité
    date_end        DATE      NOT NULL,                         -- date de fin de validité (péremption)
    date_alert_sent DATETIME  DEFAULT NULL,                     -- date du dernier envoi d'alerte
    
    -- Statut
    -- 0=brouillon, 1=actif, 2=épuisé, 3=périmé, 4=annulé
    status          SMALLINT  NOT NULL DEFAULT 0,
    
    -- Alertes envoyées (flags pour éviter doublons)
    alert_low_sent      TINYINT NOT NULL DEFAULT 0,             -- alerte "peu de tickets" envoyée
    alert_expiry_sent   TINYINT NOT NULL DEFAULT 0,             -- alerte "bientôt périmé" envoyée
    
    -- Méta
    note_public   TEXT        DEFAULT NULL,
    note_private  TEXT        DEFAULT NULL,
    fk_user_creat INTEGER     NOT NULL,
    fk_user_modif INTEGER     DEFAULT NULL,
    tms           TIMESTAMP   DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    
    -- Contraintes (soft FK : pas de FOREIGN KEY vers tables Dolibarr standard, cf. règles packaging)
    UNIQUE KEY uk_ref (ref),
    INDEX idx_fk_soc (fk_soc),
    INDEX idx_status (status),
    INDEX idx_date_end (date_end)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
