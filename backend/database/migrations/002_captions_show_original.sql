-- Phase 9.1: live captions show the ORIGINAL speech and the translation together by default.
-- Run once on an existing database (phpMyAdmin > synora > SQL). New installs already have this default.
ALTER TABLE user_settings ALTER COLUMN captions_show_original SET DEFAULT 1;
UPDATE user_settings SET captions_show_original = 1;
