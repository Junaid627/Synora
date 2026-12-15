-- Phase 9.3: the platform is called Skype (its AI assistant stays "Aurevo AI"), and every user can choose a light or dark theme.
-- Run ONCE on an existing database (phpMyAdmin > synora > SQL). New installs already have both.
UPDATE system_settings SET setting_value = 'Skype' WHERE setting_key = 'site_name' AND setting_value = 'Aurevo';
ALTER TABLE user_settings ADD COLUMN theme ENUM('dark','light','system') NOT NULL DEFAULT 'dark' AFTER caption_size;
