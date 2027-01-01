-- Commissions are paid inside the monthly payroll. Run once: sudo mysql socialflow < vps-migration/migration-payroll-commissions.sql
ALTER TABLE payroll_runs ADD COLUMN commissions TEXT NULL, ADD COLUMN commission_amount DECIMAL(12,2) NOT NULL DEFAULT 0;
