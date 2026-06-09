-- SupportCredits v1.13.0 — Add fk_facture column to carnet table
ALTER TABLE llx_supportcredits_carnet ADD COLUMN fk_facture integer DEFAULT NULL;
