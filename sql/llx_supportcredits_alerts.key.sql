ALTER TABLE llx_supportcredits_alerts ADD INDEX idx_sc_alerts_carnet (fk_carnet);
ALTER TABLE llx_supportcredits_alerts ADD UNIQUE INDEX uk_sc_alerts_unique (fk_carnet, alert_type, entity);
