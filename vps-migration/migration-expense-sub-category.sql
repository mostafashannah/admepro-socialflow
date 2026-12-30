-- Sub-category of an expense (Finance). Run once: sudo mysql socialflow < vps-migration/migration-expense-sub-category.sql
ALTER TABLE expenses ADD COLUMN sub_category VARCHAR(60) NULL;
