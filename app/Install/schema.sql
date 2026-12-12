SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED NOT NULL,
    username VARCHAR(64) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('user', 'admin') NOT NULL DEFAULT 'user',
    status TINYINT NOT NULL DEFAULT 1,
    api_key TEXT NULL,
    api_key_mask VARCHAR(32) NULL,
    created_ms BIGINT NOT NULL,
    updated_ms BIGINT NOT NULL,
    last_login_ms BIGINT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_users_username (username),
    KEY idx_users_created (created_ms),
    KEY idx_users_last_login (last_login_ms)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_tokens (
    id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    csrf_token CHAR(64) NOT NULL,
    created_ms BIGINT NOT NULL,
    expires_ms BIGINT NOT NULL,
    last_used_ms BIGINT NULL,
    ip VARCHAR(45) NULL,
    ua VARCHAR(255) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_tokens_hash (token_hash),
    KEY idx_tokens_user (user_id),
    KEY idx_tokens_expires (expires_ms)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sessions (
    id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(255) NOT NULL DEFAULT '',
    root_message_id BIGINT UNSIGNED NULL,
    messages_count INT NOT NULL DEFAULT 0,
    input_tokens BIGINT NOT NULL DEFAULT 0,
    output_tokens BIGINT NOT NULL DEFAULT 0,
    pinned TINYINT NOT NULL DEFAULT 0,
    created_ms BIGINT NOT NULL,
    updated_ms BIGINT NOT NULL,
    PRIMARY KEY (id),
    KEY idx_sessions_user (user_id, pinned, updated_ms),
    KEY idx_sessions_created (created_ms)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 会话消息按行存储：seq 是会话内递增序列，负责分页与排序；分支关系用 parent_id / selected_child_id 表达
CREATE TABLE IF NOT EXISTS messages (
    session_id BIGINT UNSIGNED NOT NULL,
    seq INT UNSIGNED NOT NULL,
    id BIGINT UNSIGNED NOT NULL,
    parent_id BIGINT UNSIGNED NULL,
    selected_child_id BIGINT UNSIGNED NULL,
    role VARCHAR(16) NOT NULL DEFAULT '',
    status VARCHAR(16) NOT NULL DEFAULT '',
    input_tokens BIGINT NOT NULL DEFAULT 0,
    output_tokens BIGINT NOT NULL DEFAULT 0,
    created_ms BIGINT NOT NULL DEFAULT 0,
    payload LONGTEXT NOT NULL,
    PRIMARY KEY (session_id, seq),
    UNIQUE KEY uk_messages_id (id),
    KEY idx_messages_parent (session_id, parent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 消息引用的附件：用于会话附件引用与孤儿文件清理
CREATE TABLE IF NOT EXISTS message_files (
    session_id BIGINT UNSIGNED NOT NULL,
    seq INT UNSIGNED NOT NULL,
    file_id VARCHAR(64) NOT NULL,
    PRIMARY KEY (session_id, seq, file_id),
    KEY idx_message_files_file (session_id, file_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 已删除会话的用量归档：保证账号 Token 总量包含被删除的会话
CREATE TABLE IF NOT EXISTS usage_archives (
    user_id BIGINT UNSIGNED NOT NULL,
    input_tokens BIGINT NOT NULL DEFAULT 0,
    output_tokens BIGINT NOT NULL DEFAULT 0,
    messages BIGINT NOT NULL DEFAULT 0,
    sessions BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS files (
    user_id BIGINT UNSIGNED NOT NULL,
    id VARCHAR(64) NOT NULL,
    name VARCHAR(255) NOT NULL DEFAULT '',
    size BIGINT NOT NULL DEFAULT 0,
    is_image TINYINT NOT NULL DEFAULT 0,
    mime_type VARCHAR(128) NOT NULL DEFAULT '',
    server_id VARCHAR(128) NULL,
    image_size_checked TINYINT NOT NULL DEFAULT 0,
    created_ms BIGINT NOT NULL,
    PRIMARY KEY (user_id, id),
    KEY idx_files_created (created_ms)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS session_files (
    user_id BIGINT UNSIGNED NOT NULL,
    session_id BIGINT UNSIGNED NOT NULL,
    file_id VARCHAR(64) NOT NULL,
    PRIMARY KEY (session_id, file_id),
    KEY idx_session_files_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS share_links (
    token CHAR(32) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    session_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(255) NOT NULL DEFAULT '',
    data LONGTEXT NOT NULL,
    views INT NOT NULL DEFAULT 0,
    revoked TINYINT NOT NULL DEFAULT 0,
    created_ms BIGINT NOT NULL,
    expires_ms BIGINT NULL,
    PRIMARY KEY (token),
    KEY idx_shares_user (user_id, created_ms),
    KEY idx_shares_session (session_id),
    KEY idx_shares_created (created_ms)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staging_sessions (
    user_id BIGINT UNSIGNED NOT NULL,
    id VARCHAR(64) NOT NULL,
    title VARCHAR(255) NOT NULL DEFAULT '',
    data LONGTEXT NOT NULL,
    created_ms BIGINT NOT NULL,
    PRIMARY KEY (user_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staging_files (
    user_id BIGINT UNSIGNED NOT NULL,
    id VARCHAR(64) NOT NULL,
    name VARCHAR(255) NOT NULL DEFAULT '',
    size BIGINT NOT NULL DEFAULT 0,
    is_image TINYINT NOT NULL DEFAULT 0,
    mime_type VARCHAR(128) NOT NULL DEFAULT '',
    created_ms BIGINT NOT NULL,
    PRIMARY KEY (user_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS download_platforms (
    id BIGINT UNSIGNED NOT NULL,
    code VARCHAR(32) NOT NULL,
    name_zh VARCHAR(64) NOT NULL,
    name_en VARCHAR(64) NOT NULL DEFAULT '',
    sort INT NOT NULL DEFAULT 0,
    created_ms BIGINT NOT NULL DEFAULT 0,
    updated_ms BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uk_download_platforms_code (code),
    KEY idx_download_platforms_sort (sort, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS download_versions (
    id BIGINT UNSIGNED NOT NULL,
    legacy_id BIGINT UNSIGNED NULL,
    platform_id BIGINT UNSIGNED NOT NULL,
    name_zh VARCHAR(128) NOT NULL,
    name_en VARCHAR(128) NOT NULL DEFAULT '',
    edition_zh VARCHAR(64) NOT NULL DEFAULT '',
    edition_en VARCHAR(64) NOT NULL DEFAULT '',
    version VARCHAR(64) NOT NULL DEFAULT '',
    file_name VARCHAR(160) NOT NULL,
    download_name VARCHAR(160) NOT NULL DEFAULT '',
    original_name VARCHAR(255) NOT NULL DEFAULT '',
    size BIGINT NOT NULL DEFAULT 0,
    notes_zh VARCHAR(500) NOT NULL DEFAULT '',
    notes_en VARCHAR(500) NOT NULL DEFAULT '',
    downloads INT NOT NULL DEFAULT 0,
    sort INT NOT NULL DEFAULT 0,
    created_ms BIGINT NOT NULL DEFAULT 0,
    updated_ms BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uk_download_versions_legacy (legacy_id),
    KEY idx_download_versions_platform (platform_id, sort, id),
    KEY idx_download_versions_created (created_ms)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS id_sequence (
    id TINYINT NOT NULL,
    last_ms BIGINT NOT NULL DEFAULT 0,
    last_seq INT NOT NULL DEFAULT 0,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO id_sequence (id, last_ms, last_seq) VALUES (1, 0, 0)
ON DUPLICATE KEY UPDATE id = id;

CREATE TABLE IF NOT EXISTS login_attempts (
    username VARCHAR(64) NOT NULL,
    ip VARCHAR(45) NOT NULL,
    attempts INT NOT NULL DEFAULT 0,
    window_start_ms BIGINT NOT NULL,
    PRIMARY KEY (username, ip)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS captchas (
    id CHAR(32) NOT NULL,
    answer_hash CHAR(64) NOT NULL,
    ip VARCHAR(45) NOT NULL DEFAULT '',
    created_ms BIGINT NOT NULL,
    expires_ms BIGINT NOT NULL,
    PRIMARY KEY (id),
    KEY idx_captchas_expires (expires_ms)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_logs (
    id BIGINT UNSIGNED NOT NULL,
    admin_id BIGINT UNSIGNED NOT NULL,
    action VARCHAR(64) NOT NULL,
    target_type VARCHAR(32) NOT NULL DEFAULT '',
    target_id VARCHAR(64) NOT NULL DEFAULT '',
    detail TEXT NULL,
    ip VARCHAR(45) NULL,
    created_ms BIGINT NOT NULL,
    PRIMARY KEY (id),
    KEY idx_logs_admin (admin_id, created_ms),
    KEY idx_logs_created (created_ms)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_settings (
    k VARCHAR(64) NOT NULL,
    v TEXT NULL,
    PRIMARY KEY (k)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO site_settings (k, v) VALUES
    ('site_name', 'DSW'),
    ('allow_register', '1'),
    ('api_base_url', 'https://api.deepseek.com'),
    ('announcement', ''),
    ('max_upload_mb', '64'),
    ('max_sessions_per_user', '0'),
    ('message_page_size', '10'),
    ('share_page_size', '20'),
    ('session_page_size', '20'),
    ('outline_page_size', '20')
ON DUPLICATE KEY UPDATE v = v;
