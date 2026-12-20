ALTER TABLE identity_users
    MODIFY COLUMN role ENUM('customer', 'support', 'owner') NOT NULL DEFAULT 'customer'
