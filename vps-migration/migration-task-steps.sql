-- Task flow: steps inside one task, each with its person, part and time window.
-- [{"id":"…","n":1,"email":"…","part":"Direction","from":"13:00","to":"14:00","status":"todo|submitted|returned","note":"…"}]
ALTER TABLE posts ADD COLUMN task_steps JSON NULL;
