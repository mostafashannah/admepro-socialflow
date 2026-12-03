-- Pro chats list failed with "Out of sort memory": sorting big JSON rows by updated_at.
-- An index lets MySQL read rows already in order, so no sort buffer is needed.
CREATE INDEX idx_pro_chat_user_updated ON pro_chat_sessions (user_email(191), updated_at);
