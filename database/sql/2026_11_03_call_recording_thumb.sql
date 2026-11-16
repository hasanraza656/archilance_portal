-- Meetings: preview picture for each recording. Additive.
-- Easiest way: v2 portal -> System settings -> "Update database". Use this file only if you prefer phpMyAdmin.
-- Deploying the Laravel code BEFORE this is harmless: meetings just show a placeholder instead of a picture.

ALTER TABLE `calls` ADD COLUMN IF NOT EXISTS `recording_thumb` varchar(500) DEFAULT NULL;
