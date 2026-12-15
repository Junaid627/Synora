SET NAMES utf8mb4;

INSERT IGNORE INTO system_settings (setting_key, setting_value) VALUES
('site_name', 'MeetX'),
('registration_open', '1'),
('ai_enabled', '1'),
('ai.languages', '[{"code":"ur","name":"Urdu","native":"اردو"},{"code":"ur-Latn","name":"Roman Urdu","native":"Roman Urdu"},{"code":"ar","name":"Arabic","native":"العربية"},{"code":"en","name":"English","native":"English"},{"code":"zh","name":"Chinese (Mandarin)","native":"中文"}]'),
('ai.voices', '[]'),
('ai.voice_enabled', '0'),
('ai.worker.heartbeat_at', ''),
('ai.worker.info', '{}');

-- AI assistant bot user (cannot log in: password hash is not a valid hash)
INSERT IGNORE INTO users (id, username, email, password_hash, role, status, email_verified_at)
VALUES (1, 'aurevo_ai', 'ai@aurevo.invalid', '!', 'bot', 'active', NOW());
INSERT IGNORE INTO user_profiles (user_id, display_name, bio) VALUES (1, 'Synora AI', 'Your private AI assistant');
INSERT IGNORE INTO user_settings (user_id) VALUES (1);
