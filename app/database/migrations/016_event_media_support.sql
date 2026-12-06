ALTER TABLE `events`
    ADD COLUMN `image_url` TEXT NULL AFTER `location`,
    ADD COLUMN `thumbnail_url` TEXT NULL AFTER `image_url`,
    ADD COLUMN `cover_image_url` TEXT NULL AFTER `thumbnail_url`;
