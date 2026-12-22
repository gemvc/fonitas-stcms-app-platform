ALTER TABLE oem_purchase_grants
    MODIFY COLUMN grant_token VARCHAR(512) CHARACTER SET ascii COLLATE ascii_bin NOT NULL;

ALTER TABLE support_tickets
    MODIFY COLUMN subject TEXT NOT NULL;

ALTER TABLE contact_messages
    MODIFY COLUMN sender_name TEXT NOT NULL,
    MODIFY COLUMN sender_email TEXT NOT NULL,
    MODIFY COLUMN subject TEXT NOT NULL;
