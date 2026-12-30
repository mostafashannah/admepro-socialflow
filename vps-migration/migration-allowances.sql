-- Monthly allowances per team member, and what each payroll line included. Run once: sudo mysql socialflow < vps-migration/migration-allowances.sql
ALTER TABLE team_members ADD COLUMN allowances TEXT NULL;
ALTER TABLE payroll_runs ADD COLUMN allowances TEXT NULL, ADD COLUMN allowance_amount DECIMAL(12,2) NOT NULL DEFAULT 0;
