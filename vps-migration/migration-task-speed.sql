-- Task speed: when the person opened the task, working minutes spent in the phase, and the planned (estimated) minutes.
ALTER TABLE task_logs ADD COLUMN opened_at VARCHAR(40) NULL, ADD COLUMN work_mins INT NULL, ADD COLUMN planned_mins INT NULL;
CREATE INDEX idx_task_logs_assignee ON task_logs(assignee_email(191), completed_at(20));
