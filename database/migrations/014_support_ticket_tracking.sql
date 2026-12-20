ALTER TABLE support_tickets
    ADD COLUMN assigned_to BIGINT UNSIGNED NULL AFTER customer_id,
    ADD COLUMN first_response_at DATETIME NULL AFTER last_message_at,
    ADD COLUMN closed_at DATETIME NULL AFTER first_response_at,
    ADD INDEX idx_support_tickets_assigned (assigned_to, status)
