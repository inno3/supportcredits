-- Table de consommation : chaque ticket consomme N crédits d'un carnet
CREATE TABLE IF NOT EXISTS llx_supportcredits_consumption (
    rowid           INTEGER     NOT NULL AUTO_INCREMENT PRIMARY KEY,
    fk_carnet       INTEGER     NOT NULL,                       -- carnet débité
    fk_ticket       INTEGER     NOT NULL,                       -- ticket lié (llx_ticket)
    tickets_cost    INTEGER     NOT NULL DEFAULT 1,             -- complexité : 1, 3 ou 5
    complexity      VARCHAR(20) NOT NULL DEFAULT 'simple',      -- simple / medium / complex
    
    -- Qui a qualifié et quand
    fk_user_qualify INTEGER     DEFAULT NULL,
    date_qualify    DATETIME    DEFAULT NULL,
    
    -- Validation client (optionnelle)
    client_validated    TINYINT NOT NULL DEFAULT 1,             -- 1=oui, 0=en attente
    validation_token    VARCHAR(64) DEFAULT NULL,               -- token pour lien de validation client
    date_token_expires  DATETIME DEFAULT NULL,                     -- expiration du token (30j par défaut)
    date_client_valid   DATETIME DEFAULT NULL,
    
    -- Méta
    note            TEXT        DEFAULT NULL,
    fk_user_creat   INTEGER     NOT NULL,
    date_creation   DATETIME    NOT NULL,
    tms             TIMESTAMP   DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    
    INDEX idx_fk_carnet (fk_carnet),
    INDEX idx_fk_ticket (fk_ticket),
    INDEX idx_token (validation_token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
