-- When each coworker joined a task: {"email": "2026-12-07T15:00:00+02:00", ...}. Their part of the task starts then.
ALTER TABLE posts ADD COLUMN coworker_since JSON NULL;
