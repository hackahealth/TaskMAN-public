-- TaskMAN v1 - MySQL / MariaDB schema (fresh install)
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS users (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  username      VARCHAR(64)  NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  created_at    BIGINT       NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- AI agents (Claude, ChatGPT, Gemini, local models, coding agents ...)
CREATE TABLE IF NOT EXISTS agents (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT NOT NULL,
  name        VARCHAR(64) NOT NULL,
  kind        VARCHAR(16) NOT NULL DEFAULT 'other',
  model       VARCHAR(64) NULL,
  client_info VARCHAR(128) NULL,
  created_at  BIGINT NOT NULL,
  last_seen   BIGINT NULL,
  INDEX (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- token_hash = sha256(token). agent_id NULL = the human user's own app session.
-- scopes: comma list of read,write,admin. project_ids: JSON array or NULL (= all projects).
CREATE TABLE IF NOT EXISTS api_tokens (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  token_hash  CHAR(64) NOT NULL UNIQUE,
  user_id     INT      NOT NULL,
  agent_id    INT      NULL,
  label       VARCHAR(128) NULL,
  scopes      VARCHAR(64) NOT NULL DEFAULT 'read,write',
  project_ids TEXT NULL,
  revoked     TINYINT NOT NULL DEFAULT 0,
  created_at  BIGINT   NOT NULL,
  last_used   BIGINT   NOT NULL,
  INDEX (user_id),
  INDEX (agent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Synced tables: id = UUID, updated_at = last edit (ms, last-write-wins),
-- rev = server change counter (pull cursor), deleted = soft delete.
CREATE TABLE IF NOT EXISTS projects (
  id               CHAR(36) PRIMARY KEY,
  user_id          INT NOT NULL,
  name             VARCHAR(255) NOT NULL,
  description      TEXT NULL,
  type             VARCHAR(32) NOT NULL DEFAULT 'general',
  color            INT NULL,
  status           VARCHAR(16) NOT NULL DEFAULT 'active',
  brief            MEDIUMTEXT NULL,
  brief_updated_at BIGINT NULL,
  brief_author     VARCHAR(64) NULL,
  code             VARCHAR(64) NULL,
  client_code      VARCHAR(64) NULL,
  client_name      VARCHAR(255) NULL,
  profile          MEDIUMTEXT NULL,
  created_at       BIGINT NOT NULL,
  updated_at       BIGINT NOT NULL,
  deleted          TINYINT NOT NULL DEFAULT 0,
  rev              BIGINT NOT NULL,
  INDEX (user_id, rev)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS brief_versions (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  project_id  CHAR(36) NOT NULL,
  brief       MEDIUMTEXT NOT NULL,
  author      VARCHAR(64) NOT NULL,
  created_at  BIGINT NOT NULL,
  INDEX (project_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tasks (
  id              CHAR(36) PRIMARY KEY,
  user_id         INT NOT NULL,
  project_id      CHAR(36) NULL,
  parent_id       CHAR(36) NULL,
  title           VARCHAR(500) NOT NULL,
  description     MEDIUMTEXT NULL,
  status          VARCHAR(16) NOT NULL DEFAULT 'todo',
  priority        TINYINT NOT NULL DEFAULT 1,
  due_at          BIGINT NULL,
  source          VARCHAR(16) NOT NULL DEFAULT 'manual',
  source_ref      VARCHAR(255) NULL,
  sort_order      INT NOT NULL DEFAULT 0,
  assignee_type   VARCHAR(8) NULL,
  assignee_name   VARCHAR(64) NULL,
  claimed_until   BIGINT NULL,
  result          MEDIUMTEXT NULL,
  created_by      VARCHAR(64) NULL,
  desc_changed_at BIGINT NULL,
  processed_at    BIGINT NULL,
  completed_at    BIGINT NULL,
  ai_model        VARCHAR(64) NULL,
  ai_effort       VARCHAR(8) NULL,
  ai_reason       VARCHAR(500) NULL,
  ai_set_by       VARCHAR(64) NULL,
  work_model      VARCHAR(64) NULL,
  work_note       VARCHAR(255) NULL,
  ai_permit       VARCHAR(8) NULL,
  ai_permit_agent VARCHAR(64) NULL,
  created_at      BIGINT NOT NULL,
  updated_at      BIGINT NOT NULL,
  deleted         TINYINT NOT NULL DEFAULT 0,
  rev             BIGINT NOT NULL,
  INDEX (user_id, rev),
  INDEX (project_id),
  INDEX (parent_id),
  FULLTEXT KEY tasks_ft (title, description)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS contacts (
  id          CHAR(36) PRIMARY KEY,
  user_id     INT NOT NULL,
  project_id  CHAR(36) NOT NULL,
  name        VARCHAR(255) NOT NULL,
  phone       VARCHAR(32) NOT NULL,
  role        VARCHAR(128) NULL,
  created_at  BIGINT NOT NULL,
  updated_at  BIGINT NOT NULL,
  deleted     TINYINT NOT NULL DEFAULT 0,
  rev         BIGINT NOT NULL,
  INDEX (user_id, rev),
  INDEX (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Unified activity log (humans + agents).
CREATE TABLE IF NOT EXISTS history (
  id          CHAR(36) PRIMARY KEY,
  user_id     INT NOT NULL,
  project_id  CHAR(36) NULL,
  task_id     CHAR(36) NULL,
  action      VARCHAR(32) NOT NULL,
  details     TEXT NULL,
  actor_type  VARCHAR(8) NOT NULL DEFAULT 'user',
  actor_name  VARCHAR(64) NULL,
  created_at  BIGINT NOT NULL,
  updated_at  BIGINT NOT NULL,
  deleted     TINYINT NOT NULL DEFAULT 0,
  rev         BIGINT NOT NULL,
  INDEX (user_id, rev),
  INDEX (task_id),
  INDEX (project_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Shared memory for all AIs and the user.
CREATE TABLE IF NOT EXISTS memories (
  id          CHAR(36) PRIMARY KEY,
  user_id     INT NOT NULL,
  project_id  CHAR(36) NULL,
  kind        VARCHAR(16) NOT NULL DEFAULT 'note',
  content     MEDIUMTEXT NOT NULL,
  tags        VARCHAR(255) NULL,
  source      VARCHAR(16) NOT NULL DEFAULT 'user',
  author      VARCHAR(64) NULL,
  pinned      TINYINT NOT NULL DEFAULT 0,
  created_at  BIGINT NOT NULL,
  updated_at  BIGINT NOT NULL,
  deleted     TINYINT NOT NULL DEFAULT 0,
  rev         BIGINT NOT NULL,
  INDEX (user_id, rev),
  INDEX (project_id),
  FULLTEXT KEY memories_ft (content, tags)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Task attachments (call recordings, shared files ...).
CREATE TABLE IF NOT EXISTS attachments (
  id          CHAR(36) PRIMARY KEY,
  user_id     INT NOT NULL,
  task_id     CHAR(36) NULL,
  kind        VARCHAR(16) NOT NULL DEFAULT 'file',
  file_name   VARCHAR(255) NULL,
  mime        VARCHAR(128) NULL,
  size        BIGINT NULL,
  stored_path VARCHAR(255) NULL,
  phone       VARCHAR(32) NULL,
  created_at  BIGINT NOT NULL,
  updated_at  BIGINT NOT NULL,
  deleted     TINYINT NOT NULL DEFAULT 0,
  rev         BIGINT NOT NULL,
  INDEX (user_id, rev),
  INDEX (task_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Versioned project files (documents, code, specs ...). Metadata is synced to the app.
CREATE TABLE IF NOT EXISTS files (
  id            CHAR(36) PRIMARY KEY,
  user_id       INT NOT NULL,
  project_id    CHAR(36) NOT NULL,
  path          VARCHAR(500) NOT NULL,
  version_no    INT NOT NULL DEFAULT 0,
  size          BIGINT NOT NULL DEFAULT 0,
  mime          VARCHAR(128) NULL,
  sha256        CHAR(64) NULL,
  locked_by     VARCHAR(64) NULL,
  locked_until  BIGINT NULL,
  category      VARCHAR(16) NOT NULL DEFAULT 'other',
  doc_code      VARCHAR(128) NULL,
  client_doc_code VARCHAR(128) NULL,
  doc_title     VARCHAR(255) NULL,
  revision      VARCHAR(16) NULL,
  doc_status    VARCHAR(32) NULL,
  direction     VARCHAR(8) NULL,
  party         VARCHAR(255) NULL,
  doc_date      BIGINT NULL,
  letter_state  VARCHAR(8) NULL,
  reply_due     BIGINT NULL,
  discipline    VARCHAR(64) NULL,
  planned_at    BIGINT NULL,
  created_at    BIGINT NOT NULL,
  updated_at    BIGINT NOT NULL,
  deleted       TINYINT NOT NULL DEFAULT 0,
  rev           BIGINT NOT NULL,
  INDEX (user_id, rev),
  INDEX (project_id, path(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS file_versions (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  file_id     CHAR(36) NOT NULL,
  version_no  INT NOT NULL,
  size        BIGINT NOT NULL,
  mime        VARCHAR(128) NULL,
  sha256      CHAR(64) NOT NULL,
  stored_path VARCHAR(255) NOT NULL,
  author      VARCHAR(64) NOT NULL,
  message     VARCHAR(500) NULL,
  revision    VARCHAR(16) NULL,
  created_at  BIGINT NOT NULL,
  UNIQUE KEY (file_id, version_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS file_comments (
  id          CHAR(36) PRIMARY KEY,
  user_id     INT NOT NULL,
  file_id     CHAR(36) NOT NULL,
  version_no  INT NULL,
  author      VARCHAR(64) NOT NULL,
  body        MEDIUMTEXT NOT NULL,
  status      VARCHAR(16) NOT NULL DEFAULT 'open',
  created_at  BIGINT NOT NULL,
  updated_at  BIGINT NOT NULL,
  deleted     TINYINT NOT NULL DEFAULT 0,
  INDEX (file_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Document register events (MDR): every version, revision, status change, issue/transmittal and comment.
CREATE TABLE IF NOT EXISTS doc_events (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT NOT NULL,
  project_id  CHAR(36) NOT NULL,
  file_id     CHAR(36) NOT NULL,
  version_no  INT NULL,
  revision    VARCHAR(16) NULL,
  event       VARCHAR(24) NOT NULL,
  from_value  VARCHAR(255) NULL,
  to_value    VARCHAR(255) NULL,
  transmittal VARCHAR(64) NULL,
  note        VARCHAR(1000) NULL,
  author      VARCHAR(64) NOT NULL,
  created_at  BIGINT NOT NULL,
  INDEX (file_id, created_at),
  INDEX (project_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Scheduled AI work (run by a local runner such as LM Studio on the user's PC).
CREATE TABLE IF NOT EXISTS agent_jobs (
  id               CHAR(36) PRIMARY KEY,
  user_id          INT NOT NULL,
  name             VARCHAR(255) NOT NULL,
  kind             VARCHAR(32) NOT NULL DEFAULT 'process_all',
  prompt           MEDIUMTEXT NULL,
  project_id       CHAR(36) NULL,
  runner           VARCHAR(64) NOT NULL DEFAULT 'local',
  interval_minutes INT NOT NULL DEFAULT 60,
  enabled          TINYINT NOT NULL DEFAULT 1,
  next_run_at      BIGINT NOT NULL DEFAULT 0,
  claimed_by       VARCHAR(64) NULL,
  claimed_until    BIGINT NULL,
  last_run_at      BIGINT NULL,
  last_status      VARCHAR(16) NULL,
  last_result      MEDIUMTEXT NULL,
  runs             INT NOT NULL DEFAULT 0,
  claimed_model    VARCHAR(64) NULL,
  created_at       BIGINT NOT NULL,
  updated_at       BIGINT NOT NULL,
  INDEX (user_id, enabled, next_run_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Failed logins per IP (brute-force protection).
CREATE TABLE IF NOT EXISTS login_attempts (
  ip          VARCHAR(45) NOT NULL,
  at          BIGINT NOT NULL,
  INDEX (ip, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rev_counter (
  id  TINYINT PRIMARY KEY,
  rev BIGINT NOT NULL
) ENGINE=InnoDB;
INSERT IGNORE INTO rev_counter (id, rev) VALUES (1, 0);
