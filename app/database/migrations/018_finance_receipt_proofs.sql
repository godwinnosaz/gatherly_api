ALTER TABLE `finances`
    ADD COLUMN `receipt_path` VARCHAR(255) NULL AFTER `reference_number`,
    ADD COLUMN `receipt_mime_type` VARCHAR(100) NULL AFTER `receipt_path`;
