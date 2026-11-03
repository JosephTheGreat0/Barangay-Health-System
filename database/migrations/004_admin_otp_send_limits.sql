-- Run once after migration 003. Tracks OTP email sends for cooldown and rate limits.
CREATE TABLE admin_otp_send_events (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_admin_otp_send_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_admin_otp_send_user_time (user_id, sent_at),
    INDEX idx_admin_otp_send_time (sent_at)
);
