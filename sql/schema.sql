-- SpamDam schema for MySQL 8 / MariaDB 10.6+
-- Load with: mysql spamdam < sql/schema.sql

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS users (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    username      VARCHAR(64)  NOT NULL,
    email         VARCHAR(254) NOT NULL,
    first_name    VARCHAR(64)  NOT NULL DEFAULT '',
    last_name     VARCHAR(64)  NOT NULL DEFAULT '',
    password_hash VARCHAR(255) NOT NULL,
    is_admin      TINYINT(1)   NOT NULL DEFAULT 0,
    prefix        VARCHAR(32)  NOT NULL DEFAULT 'disp',
    domain        VARCHAR(253) NOT NULL,
    -- Bumped when the password changes; sessions from before that stop working.
    session_version INT UNSIGNED NOT NULL DEFAULT 0,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per disposable address. Postfix looks recipients up here directly,
-- so there is no aliases file to regenerate.
CREATE TABLE IF NOT EXISTS addresses (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,
    address     VARCHAR(254) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    state       ENUM('active','disabled','webform') NOT NULL DEFAULT 'active',
    expires_on  DATE NULL,
    description VARCHAR(255) NOT NULL DEFAULT '',
    logging     ENUM('none','stats','headers','spool') NOT NULL DEFAULT 'stats',
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_addresses_address (address),
    KEY ix_addresses_user (user_id),
    CONSTRAINT fk_addresses_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS daily_stats (
    address_id INT UNSIGNED NOT NULL,
    day        DATE NOT NULL,
    hits       INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (address_id, day),
    CONSTRAINT fk_stats_address FOREIGN KEY (address_id) REFERENCES addresses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Replaces the old per-user log files.
CREATE TABLE IF NOT EXISTS deliveries (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    address_id      INT UNSIGNED NOT NULL,
    received_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    disposition     VARCHAR(32)  NOT NULL,
    envelope_sender VARCHAR(254) NOT NULL DEFAULT '',
    header_from     VARCHAR(998) NOT NULL DEFAULT '',
    subject         VARCHAR(998) NOT NULL DEFAULT '',
    headers         MEDIUMTEXT NULL,
    raw_message     MEDIUMBLOB NULL,
    KEY ix_deliveries_address_time (address_id, received_at),
    KEY ix_deliveries_time (received_at),
    CONSTRAINT fk_deliveries_address FOREIGN KEY (address_id) REFERENCES addresses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One-time-ish links mailed to people who write to a "webform" address.
-- Only a SHA-256 of the token is stored.
CREATE TABLE IF NOT EXISTS flare_tokens (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    address_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    uses       INT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY uq_flare_token (token_hash),
    KEY ix_flare_address_created (address_id, created_at),
    CONSTRAINT fk_flare_address FOREIGN KEY (address_id) REFERENCES addresses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Remembers who already got a "this address is closed" reply, to avoid backscatter.
CREATE TABLE IF NOT EXISTS autoreplies (
    address_id  INT UNSIGNED NOT NULL,
    sender_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    sent_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (address_id, sender_hash),
    CONSTRAINT fk_autoreplies_address FOREIGN KEY (address_id) REFERENCES addresses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS password_resets (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NOT NULL,
    token_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at    DATETIME NULL,
    UNIQUE KEY uq_reset_token (token_hash),
    CONSTRAINT fk_resets_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A new forwarding address waits here until the link sent to it is opened.
CREATE TABLE IF NOT EXISTS email_changes (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NOT NULL,
    new_email  VARCHAR(254) NOT NULL,
    token_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at    DATETIME NULL,
    UNIQUE KEY uq_email_change_token (token_hash),
    CONSTRAINT fk_email_changes_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    identifier   VARCHAR(254) NOT NULL,
    ip           VARCHAR(45)  NOT NULL,
    attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_login_identifier (identifier, attempted_at),
    KEY ix_login_ip (ip, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Numbering for generated addresses (prefix1000@domain, prefix1001@domain, ...).
CREATE TABLE IF NOT EXISTS counters (
    name  VARCHAR(32) NOT NULL PRIMARY KEY,
    value BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB;

INSERT IGNORE INTO counters (name, value) VALUES ('address', 1000);
