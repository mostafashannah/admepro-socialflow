-- VAT inside a transaction (Finance). Run once: sudo mysql socialflow < vps-migration/migration-expense-vat.sql
ALTER TABLE expenses ADD COLUMN vat_amount DECIMAL(12,2) NULL, ADD COLUMN vat_rate DECIMAL(5,2) NULL;
