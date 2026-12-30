-- Exchange rate on a transaction (Finance). amount stays the EGP value; these keep what was typed. Run once: sudo mysql socialflow < vps-migration/migration-expense-fx.sql
ALTER TABLE expenses ADD COLUMN fx_currency VARCHAR(5) NULL, ADD COLUMN fx_rate DECIMAL(12,4) NULL, ADD COLUMN fx_amount DECIMAL(14,2) NULL;
