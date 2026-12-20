ALTER TABLE admin_site_settings
    ADD COLUMN logo_mime VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER support_email,
    ADD COLUMN logo_etag CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER logo_mime,
    ADD COLUMN logo_data MEDIUMBLOB NULL AFTER logo_etag
