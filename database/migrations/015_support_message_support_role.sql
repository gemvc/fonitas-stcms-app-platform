ALTER TABLE support_messages
    MODIFY COLUMN author_role ENUM('customer', 'support', 'owner') NOT NULL
