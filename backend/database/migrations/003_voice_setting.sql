-- Phase 9.2: translated AI voice in calls is OFF until the administrator switches it on.
-- Optional on an existing database (the site already treats a missing value as OFF). Safe to run more than once.
INSERT IGNORE INTO system_settings (setting_key, setting_value) VALUES ('ai.voice_enabled', '0');
