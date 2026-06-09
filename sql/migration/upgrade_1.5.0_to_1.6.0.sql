-- SupportCredits — Migration 1.5.0 → 1.6.0
-- Ajoute la colonne date_token_expires pour la gestion de l'expiration des tokens de validation client.
-- Sécurité : ALTER TABLE ... ADD COLUMN IF NOT EXISTS (idempotent sur MySQL 8+ / MariaDB 10.3+)

ALTER TABLE llx_supportcredits_consumption
    ADD COLUMN IF NOT EXISTS date_token_expires DATETIME DEFAULT NULL
        COMMENT 'Expiration du token de validation client (NULL = pas d\'expiration)'
    AFTER validation_token;

-- Mettre à jour le schéma de référence dans la table de version Dolibarr
-- (géré automatiquement par Dolibarr lors de l'upgrade du module)
