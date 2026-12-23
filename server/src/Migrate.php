<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * Schema upgrades for existing installations. Runs automatically (cheap version check per request),
 * so updating the server = replacing the files; no reinstall needed.
 */
final class Migrate
{
    private const VERSION = 22;

    public static function run(): void
    {
        $pdo = Db::pdo();
        $pdo->exec('CREATE TABLE IF NOT EXISTS meta (k VARCHAR(64) PRIMARY KEY, v TEXT NOT NULL)
                    ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $v = (int)($pdo->query("SELECT v FROM meta WHERE k = 'schema_version'")->fetchColumn() ?: 1);
        if ($v >= self::VERSION) {
            return;
        }
        $lock = $pdo->query("SELECT GET_LOCK('taskman:schema',30)")->fetchColumn();
        if ((int)$lock !== 1) {
            throw new HttpError(503, 'schema upgrade is busy');
        }
        try {
            $v = (int)$pdo->query("SELECT v FROM meta WHERE k='schema_version'")->fetchColumn();
            if ($v >= self::VERSION) {
                return;
            }
            if ($v < 2) {
                $pdo->exec('CREATE TABLE IF NOT EXISTS login_attempts (ip VARCHAR(45) NOT NULL, at BIGINT NOT NULL, INDEX (ip, at))
                        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
                if (!self::hasColumn('api_tokens', 'expires_at')) {
                    $pdo->exec('ALTER TABLE api_tokens ADD COLUMN expires_at BIGINT NULL');
                }
                $pdo->exec('CREATE TABLE IF NOT EXISTS oauth_clients (
                client_id     VARCHAR(64) PRIMARY KEY,
                secret_hash   CHAR(64) NULL,
                name          VARCHAR(128) NOT NULL,
                redirect_uris TEXT NULL,
                user_id       INT NULL,
                created_at    BIGINT NOT NULL
              ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
                $pdo->exec('CREATE TABLE IF NOT EXISTS oauth_codes (
                code_hash      CHAR(64) PRIMARY KEY,
                client_id      VARCHAR(64) NOT NULL,
                user_id        INT NOT NULL,
                redirect_uri   TEXT NOT NULL,
                code_challenge VARCHAR(128) NOT NULL,
                scopes         VARCHAR(64) NOT NULL,
                expires_at     BIGINT NOT NULL
              ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
                $pdo->exec('CREATE TABLE IF NOT EXISTS oauth_refresh (
                token_hash  CHAR(64) PRIMARY KEY,
                client_id   VARCHAR(64) NOT NULL,
                user_id     INT NOT NULL,
                agent_id    INT NOT NULL,
                scopes      VARCHAR(64) NOT NULL,
                access_id   INT NULL,
                created_at  BIGINT NOT NULL,
                INDEX (access_id)
              ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
                $pdo->exec("INSERT IGNORE INTO meta (k, v) VALUES ('app_secret', '" . bin2hex(random_bytes(32)) . "')");
            }
            if ($v < 3) {
                foreach ([
                    'projects' => ['code' => 'VARCHAR(64) NULL', 'client_code' => 'VARCHAR(64) NULL',
                        'client_name' => 'VARCHAR(255) NULL', 'profile' => 'MEDIUMTEXT NULL'],
                    'files' => ["category" => "VARCHAR(16) NOT NULL DEFAULT 'other'", 'doc_code' => 'VARCHAR(128) NULL',
                        'client_doc_code' => 'VARCHAR(128) NULL', 'doc_title' => 'VARCHAR(255) NULL',
                        'revision' => 'VARCHAR(16) NULL', 'doc_status' => 'VARCHAR(32) NULL'],
                    'file_versions' => ['revision' => 'VARCHAR(16) NULL'],
                ] as $table => $cols) {
                    foreach ($cols as $col => $def) {
                        if (!self::hasColumn($table, $col)) {
                            $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$col` $def");
                        }
                    }
                }
                $pdo->exec('CREATE TABLE IF NOT EXISTS file_comments (
  id          CHAR(36) PRIMARY KEY,
  user_id     INT NOT NULL,
  file_id     CHAR(36) NOT NULL,
  version_no  INT NULL,
  author      VARCHAR(64) NOT NULL,
  body        MEDIUMTEXT NOT NULL,
  status      VARCHAR(16) NOT NULL DEFAULT \'open\',
  created_at  BIGINT NOT NULL,
  updated_at  BIGINT NOT NULL,
  deleted     TINYINT NOT NULL DEFAULT 0,
  INDEX (file_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
                $pdo->exec('CREATE TABLE IF NOT EXISTS agent_jobs (
  id               CHAR(36) PRIMARY KEY,
  user_id          INT NOT NULL,
  name             VARCHAR(255) NOT NULL,
  kind             VARCHAR(32) NOT NULL DEFAULT \'process_all\',
  prompt           MEDIUMTEXT NULL,
  project_id       CHAR(36) NULL,
  runner           VARCHAR(64) NOT NULL DEFAULT \'local\',
  interval_minutes INT NOT NULL DEFAULT 60,
  enabled          TINYINT NOT NULL DEFAULT 1,
  next_run_at      BIGINT NOT NULL DEFAULT 0,
  claimed_by       VARCHAR(64) NULL,
  claimed_until    BIGINT NULL,
  last_run_at      BIGINT NULL,
  last_status      VARCHAR(16) NULL,
  last_result      MEDIUMTEXT NULL,
  runs             INT NOT NULL DEFAULT 0,
  created_at       BIGINT NOT NULL,
  updated_at       BIGINT NOT NULL,
  INDEX (user_id, enabled, next_run_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            }
            if ($v < 4) {
                foreach (self::V4_COLUMNS as $table => $cols) {
                    foreach ($cols as $col => $def) {
                        if (!self::hasColumn($table, $col)) {
                            $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$col` $def");
                        }
                    }
                }
                $pdo->exec(self::DOC_EVENTS_SQL);
            }
            if ($v < 5) {
                foreach (self::V5_COLUMNS as $table => $cols) {
                    foreach ($cols as $col => $def) {
                        if (!self::hasColumn($table, $col)) {
                            $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$col` $def");
                        }
                    }
                }
                foreach (self::V5_TABLES as $sql) {
                    $pdo->exec($sql);
                }
            }
            if ($v < 6) {
                foreach (self::V6_COLUMNS as $table => $cols) {
                    foreach ($cols as $col => $def) {
                        if (!self::hasColumn($table, $col)) {
                            $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$col` $def");
                        }
                    }
                }
                $pdo->exec(self::V6_SIGNERS_SQL);
            }
            if ($v < 7) {
                foreach (self::V7_COLUMNS as $table => $cols) {
                    foreach ($cols as $col => $def) {
                        if (!self::hasColumn($table, $col)) {
                            $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$col` $def");
                        }
                    }
                }
                foreach (self::V7_TABLES as $sql) {
                    $pdo->exec($sql);
                }
            }
            if ($v < 8) {
                foreach (self::V8_COLUMNS as $table => $cols) {
                    foreach ($cols as $col => $def) {
                        if (!self::hasColumn($table, $col)) {
                            $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$col` $def");
                        }
                    }
                }
            }
            if ($v < 9) {
                foreach (self::V9_COLUMNS as $table => $cols) {
                    foreach ($cols as $col => $def) {
                        if (!self::hasColumn($table, $col)) {
                            $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$col` $def");
                        }
                    }
                }
                foreach (self::V9_TABLES as $sql) {
                    $pdo->exec($sql);
                }
                $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.statistics
                                  WHERE table_schema = DATABASE() AND table_name = 'file_versions' AND index_name = 'fv_move'");
                $st->execute();
                if ((int)$st->fetchColumn() === 0) {
                    $pdo->exec('CREATE INDEX fv_move ON file_versions (move_to)');
                }
            }
            if ($v < 10) {
                $pdo->exec(UploadLink::SQL);
            }
            if ($v < 11) {
                // access the user sets for an AI connection; wins over what its tokens carry (OAuth tokens are re-issued hourly)
                foreach (['access_scopes' => 'VARCHAR(64) NULL', 'access_projects' => 'TEXT NULL'] as $col => $def) {
                    if (!self::hasColumn('agents', $col)) {
                        $pdo->exec("ALTER TABLE `agents` ADD COLUMN `$col` $def");
                    }
                }
            }
            if ($v < 12) {
                CollaborationSchema::migrate();
            }
            if ($v < 13) {
                // 1.6: issue workflow, comment replies, generated-document manifests
                foreach ([...IssueWorkflow::SQL, DocumentGenerator::SQL] as $sql) {
                    $pdo->exec($sql);
                }
            }
            if ($v < 14) {
                // 1.7: task manager (general tasks, assignees, recurrence, reminders, time log, dependencies, templates, folders)
                TaskSchema::migrate();
            }
            if ($v < 15) {
                foreach ([...ProposalHub::tables(), ...MemoryGraph::tables(), ...AiEngine::tables(), ...NumberedDocuments::tables()] as $sql) {
                    $pdo->exec($sql);
                }
            }
            if ($v < 16) {
                Schema21::migrate(); // 2.1: document parts, implicit work runs
            }
            if ($v < 17) {
                Schema22::migrate(); // 2.2: memory engine, company bank and project parties
            }
            if ($v < 18) {
                WriteBack::migrate(); // 2.3: edit checkouts, write quarantine, description versions
            }
            if ($v < 19) {
                foreach (Contracts::tables() as $sql) { // 3.0: contracts and their obligations
                    $pdo->exec($sql);
                }
            }
            if ($v < 20) {
                ContractPricing::migrate(); // 3.0: priced items, CBS and hours of contracts
                DocRevisions::migrate(); // 3.0: revision register, filled from transmittals and portal answers
            }
            if ($v < 21) {
                Finance::migrate(); // 3.0: statements, invoices, receipts and cheques
            }
            if ($v < 22) {
                DocRequests::migrate(); // 3.0: document requests, contract and finance sections of the client portal
            }
            $pdo->prepare("REPLACE INTO meta (k, v) VALUES ('schema_version', ?)")->execute([(string)self::VERSION]);
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('taskman:schema')");
        }
    }

    /** v4: letters (direction, party, date, open/closed), MDL fields, AI model per agent / task / job. */
    public const V4_COLUMNS = [
        'files' => ['direction' => 'VARCHAR(8) NULL', 'party' => 'VARCHAR(255) NULL', 'doc_date' => 'BIGINT NULL',
            'letter_state' => 'VARCHAR(8) NULL', 'reply_due' => 'BIGINT NULL', 'discipline' => 'VARCHAR(64) NULL',
            'planned_at' => 'BIGINT NULL'],
        'agents' => ['model' => 'VARCHAR(64) NULL', 'client_info' => 'VARCHAR(128) NULL'],
        'tasks' => ['ai_model' => 'VARCHAR(64) NULL', 'ai_effort' => 'VARCHAR(8) NULL', 'ai_reason' => 'VARCHAR(500) NULL',
            'ai_set_by' => 'VARCHAR(64) NULL', 'work_model' => 'VARCHAR(64) NULL', 'work_note' => 'VARCHAR(255) NULL',
            'ai_permit' => 'VARCHAR(8) NULL', 'ai_permit_agent' => 'VARCHAR(64) NULL'],
        'agent_jobs' => ['claimed_model' => 'VARCHAR(64) NULL'],
    ];

    /** v6: a person's name for each AI (what others see) and who prepares / checks / approves each document. */
    public const V6_COLUMNS = [
        'agents' => ['first_name' => 'VARCHAR(64) NULL', 'last_name' => 'VARCHAR(64) NULL', 'title' => 'VARCHAR(128) NULL'],
        'users' => ['first_name' => 'VARCHAR(64) NULL', 'last_name' => 'VARCHAR(64) NULL', 'title' => 'VARCHAR(128) NULL'],
        'transmittals' => ['signers' => 'TEXT NULL'],
    ];

    /**
     * v9: where each project's files are kept (this server, another FTP/SFTP, WebDAV, S3, Google Drive, Dropbox or the
     * user's own computer through the storage app); the server keeps a cache. Estimated token usage.
     */
    public const V9_COLUMNS = [
        'projects' => ['storage_id' => 'INT NULL'],
        'file_versions' => ['store_id' => 'INT NULL', 'store_key' => 'VARCHAR(512) NULL', 'move_to' => 'INT NULL',
            'cached' => 'TINYINT NOT NULL DEFAULT 1', 'last_access' => 'BIGINT NULL', 'move_error' => 'VARCHAR(255) NULL',
            'move_tries' => 'INT NOT NULL DEFAULT 0'],
        'ai_usage' => ['estimated' => 'TINYINT NOT NULL DEFAULT 0'],
    ];

    public const V9_TABLES = [
        'CREATE TABLE IF NOT EXISTS storages (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  user_id      INT NOT NULL,
  name         VARCHAR(128) NOT NULL,
  kind         VARCHAR(16) NOT NULL,
  config       MEDIUMTEXT NULL,
  status       VARCHAR(16) NOT NULL DEFAULT \'new\',
  last_ok      BIGINT NULL,
  last_error   VARCHAR(500) NULL,
  agent_key    CHAR(64) NULL,
  agent_seen   BIGINT NULL,
  agent_info   VARCHAR(255) NULL,
  pair_code    CHAR(64) NULL,
  pair_expires BIGINT NULL,
  deleted      TINYINT NOT NULL DEFAULT 0,
  created_at   BIGINT NOT NULL,
  INDEX (user_id),
  UNIQUE KEY (agent_key)
)' . self::T,
        'CREATE TABLE IF NOT EXISTS storage_requests (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  storage_id  INT NOT NULL,
  version_id  BIGINT NOT NULL,
  status      VARCHAR(8) NOT NULL DEFAULT \'waiting\',
  error       VARCHAR(255) NULL,
  created_at  BIGINT NOT NULL,
  done_at     BIGINT NULL,
  INDEX (storage_id, status)
)' . self::T,
    ];

    /** v8: signer names in English and abbreviated (initials), and each document's language. */
    public const V8_COLUMNS = [
        'agents' => ['name_en' => 'VARCHAR(128) NULL', 'title_en' => 'VARCHAR(128) NULL', 'initials' => 'VARCHAR(16) NULL'],
        'users' => ['name_en' => 'VARCHAR(128) NULL', 'title_en' => 'VARCHAR(128) NULL', 'initials' => 'VARCHAR(16) NULL'],
        'doc_signers' => ['name_en' => 'VARCHAR(128) NULL', 'title_en' => 'VARCHAR(128) NULL', 'initials' => 'VARCHAR(16) NULL'],
        'files' => ['doc_lang' => 'VARCHAR(2) NULL'],
    ];

    /** v7: client / consultant portal (people outside the team: download issued documents, send comment sheets). */
    public const V7_COLUMNS = [
        'projects' => ['portal' => 'MEDIUMTEXT NULL'],
        'transmittals' => ['portal_at' => 'BIGINT NULL'],
    ];

    private const T = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const V7_TABLES = [
        'CREATE TABLE IF NOT EXISTS portal_orgs (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  user_id    INT NOT NULL,
  name       VARCHAR(255) NOT NULL,
  kind       VARCHAR(16) NOT NULL DEFAULT \'client\',
  created_at BIGINT NOT NULL,
  UNIQUE KEY (user_id, name)
)' . self::T,
        'CREATE TABLE IF NOT EXISTS portal_users (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  user_id       INT NOT NULL,
  org_id        INT NULL,
  email         VARCHAR(255) NOT NULL,
  phone         VARCHAR(32) NULL,
  first_name    VARCHAR(64) NULL,
  last_name     VARCHAR(64) NULL,
  title         VARCHAR(128) NULL,
  password_hash VARCHAR(255) NULL,
  disabled      TINYINT NOT NULL DEFAULT 0,
  created_at    BIGINT NOT NULL,
  last_login    BIGINT NULL,
  UNIQUE KEY (email),
  INDEX (user_id)
)' . self::T,
        'CREATE TABLE IF NOT EXISTS portal_access (
  portal_user_id INT NOT NULL,
  project_id     CHAR(36) NOT NULL,
  role           VARCHAR(10) NOT NULL,
  disciplines    TEXT NULL,
  created_at     BIGINT NOT NULL,
  PRIMARY KEY (portal_user_id, project_id),
  INDEX (project_id)
)' . self::T,
        'CREATE TABLE IF NOT EXISTS portal_sessions (
  token_hash     CHAR(64) PRIMARY KEY,
  portal_user_id INT NOT NULL,
  ip             VARCHAR(45) NULL,
  created_at     BIGINT NOT NULL,
  last_used      BIGINT NOT NULL,
  expires_at     BIGINT NOT NULL,
  INDEX (portal_user_id)
)' . self::T,
        'CREATE TABLE IF NOT EXISTS portal_codes (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  portal_user_id INT NOT NULL,
  kind           VARCHAR(8) NOT NULL,
  code_hash      CHAR(64) NOT NULL,
  tries          INT NOT NULL DEFAULT 0,
  expires_at     BIGINT NOT NULL,
  used_at        BIGINT NULL,
  created_at     BIGINT NOT NULL,
  INDEX (portal_user_id),
  INDEX (code_hash)
)' . self::T,
        'CREATE TABLE IF NOT EXISTS portal_releases (
  id             CHAR(36) PRIMARY KEY,
  user_id        INT NOT NULL,
  project_id     CHAR(36) NOT NULL,
  file_id        CHAR(36) NOT NULL,
  version_no     INT NOT NULL,
  revision       VARCHAR(16) NULL,
  transmittal_id CHAR(36) NULL,
  transmittal_no VARCHAR(64) NULL,
  purpose        VARCHAR(24) NULL,
  note           TEXT NULL,
  withdrawn      TINYINT NOT NULL DEFAULT 0,
  released_at    BIGINT NOT NULL,
  UNIQUE KEY (file_id, version_no),
  INDEX (project_id, released_at)
)' . self::T,
        'CREATE TABLE IF NOT EXISTS portal_sheets (
  id             CHAR(36) PRIMARY KEY,
  user_id        INT NOT NULL,
  project_id     CHAR(36) NOT NULL,
  file_id        CHAR(36) NOT NULL,
  release_id     CHAR(36) NOT NULL,
  portal_user_id INT NOT NULL,
  org_id         INT NULL,
  decision       VARCHAR(16) NULL,
  note           TEXT NULL,
  attach_file_id CHAR(36) NULL,
  attach_name    VARCHAR(255) NULL,
  attach_size    BIGINT NULL,
  attach_state   VARCHAR(8) NULL,
  held_path      VARCHAR(255) NULL,
  status         VARCHAR(10) NOT NULL DEFAULT \'submitted\',
  reply_note     TEXT NULL,
  replied_at     BIGINT NULL,
  created_at     BIGINT NOT NULL,
  updated_at     BIGINT NOT NULL,
  INDEX (project_id, status),
  INDEX (file_id)
)' . self::T,
        'CREATE TABLE IF NOT EXISTS portal_sheet_items (
  id           CHAR(36) PRIMARY KEY,
  sheet_id     CHAR(36) NOT NULL,
  n            INT NOT NULL,
  location     VARCHAR(255) NULL,
  body         TEXT NOT NULL,
  code         VARCHAR(16) NULL,
  comment_id   CHAR(36) NULL,
  reply        TEXT NULL,
  reply_status VARCHAR(10) NULL,
  reply_rev    VARCHAR(16) NULL,
  created_at   BIGINT NOT NULL,
  INDEX (sheet_id)
)' . self::T,
        'CREATE TABLE IF NOT EXISTS portal_log (
  id             BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_id        INT NOT NULL,
  project_id     CHAR(36) NULL,
  portal_user_id INT NULL,
  action         VARCHAR(16) NOT NULL,
  file_id        CHAR(36) NULL,
  detail         VARCHAR(500) NULL,
  ip             VARCHAR(45) NULL,
  created_at     BIGINT NOT NULL,
  INDEX (user_id, project_id, created_at)
)' . self::T,
    ];

    /** file_id NULL = the project's default for that kind of document; a row with file_id overrides it for one document. */
    public const V6_SIGNERS_SQL = 'CREATE TABLE IF NOT EXISTS doc_signers (
  user_id    INT NOT NULL,
  project_id CHAR(36) NOT NULL,
  file_id    CHAR(36) NOT NULL DEFAULT \'\',
  kind       VARCHAR(16) NOT NULL,
  role       VARCHAR(16) NOT NULL,
  agent_id   INT NULL,
  member_id  INT NULL,
  name       VARCHAR(128) NULL,
  title      VARCHAR(128) NULL,
  updated_at BIGINT NOT NULL,
  PRIMARY KEY (project_id, file_id, kind, role),
  INDEX (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    /** v5: users and project access, token usage, settings, file text, transmittals, commitments, document links. */
    public const V5_COLUMNS = [
        'users' => ['owner_id' => 'INT NULL', 'role' => "VARCHAR(8) NOT NULL DEFAULT 'owner'", 'display_name' => 'VARCHAR(128) NULL',
            'disabled' => 'TINYINT NOT NULL DEFAULT 0', 'bale_chat_id' => 'VARCHAR(32) NULL', 'telegram_chat_id' => 'VARCHAR(32) NULL',
            'link_code' => 'VARCHAR(16) NULL'],
        'api_tokens' => ['member_id' => 'INT NULL'],
        'oauth_codes' => ['member_id' => 'INT NULL'],
        'oauth_refresh' => ['member_id' => 'INT NULL'],
        'tasks' => ['ai_permit_src' => 'VARCHAR(8) NULL', 'ai_kind' => 'VARCHAR(32) NULL', 'ref_file_id' => 'CHAR(36) NULL',
            'review_state' => 'VARCHAR(10) NULL', 'review_by' => 'VARCHAR(64) NULL', 'review_note' => 'VARCHAR(1000) NULL',
            'done_by' => 'VARCHAR(64) NULL'],
        'files' => ['reply_draft' => 'MEDIUMTEXT NULL', 'needs_review' => 'TINYINT NOT NULL DEFAULT 0',
            'needs_review_reason' => 'VARCHAR(255) NULL'],
    ];

    public const V5_TABLES = [
        'CREATE TABLE IF NOT EXISTS project_members (
  project_id CHAR(36) NOT NULL,
  member_id  INT NOT NULL,
  level      VARCHAR(8) NOT NULL,
  created_at BIGINT NOT NULL,
  PRIMARY KEY (project_id, member_id),
  INDEX (member_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE IF NOT EXISTS settings (
  user_id INT NOT NULL,
  k       VARCHAR(64) NOT NULL,
  v       MEDIUMTEXT NOT NULL,
  PRIMARY KEY (user_id, k)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE IF NOT EXISTS ai_usage (
  id            BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_id       INT NOT NULL,
  project_id    CHAR(36) NULL,
  file_id       CHAR(36) NULL,
  task_id       CHAR(36) NULL,
  agent         VARCHAR(64) NOT NULL,
  model         VARCHAR(64) NULL,
  input_tokens  INT NOT NULL DEFAULT 0,
  output_tokens INT NOT NULL DEFAULT 0,
  tool          VARCHAR(48) NULL,
  created_at    BIGINT NOT NULL,
  INDEX (user_id, project_id),
  INDEX (file_id),
  INDEX (task_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE IF NOT EXISTS file_text (
  file_id    CHAR(36) NOT NULL,
  version_no INT NOT NULL,
  user_id    INT NOT NULL,
  project_id CHAR(36) NOT NULL,
  chars      INT NOT NULL DEFAULT 0,
  body       MEDIUMTEXT NOT NULL,
  created_at BIGINT NOT NULL,
  PRIMARY KEY (file_id, version_no),
  INDEX (user_id, project_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE IF NOT EXISTS transmittals (
  id         CHAR(36) PRIMARY KEY,
  user_id    INT NOT NULL,
  project_id CHAR(36) NOT NULL,
  number     VARCHAR(64) NOT NULL,
  to_party   VARCHAR(255) NULL,
  subject    VARCHAR(255) NULL,
  purpose    VARCHAR(24) NOT NULL,
  note       TEXT NULL,
  items      MEDIUMTEXT NOT NULL,
  author     VARCHAR(64) NOT NULL,
  created_at BIGINT NOT NULL,
  INDEX (user_id, project_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE IF NOT EXISTS commitments (
  id         CHAR(36) PRIMARY KEY,
  user_id    INT NOT NULL,
  project_id CHAR(36) NOT NULL,
  file_id    CHAR(36) NULL,
  task_id    CHAR(36) NULL,
  owed_by    VARCHAR(8) NOT NULL,
  party      VARCHAR(255) NULL,
  text       VARCHAR(1000) NOT NULL,
  due_at     BIGINT NULL,
  status     VARCHAR(10) NOT NULL DEFAULT \'open\',
  author     VARCHAR(64) NOT NULL,
  created_at BIGINT NOT NULL,
  updated_at BIGINT NOT NULL,
  INDEX (user_id, project_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE IF NOT EXISTS doc_links (
  file_id    CHAR(36) NOT NULL,
  depends_on CHAR(36) NOT NULL,
  user_id    INT NOT NULL,
  created_at BIGINT NOT NULL,
  PRIMARY KEY (file_id, depends_on),
  INDEX (depends_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE IF NOT EXISTS mail_seen (
  hash       CHAR(64) PRIMARY KEY,
  user_id    INT NOT NULL,
  created_at BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ];

    /** Every change in the life of a document (MDR): new version, revision, status, issue, comment … */
    public const DOC_EVENTS_SQL = 'CREATE TABLE IF NOT EXISTS doc_events (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    private static function hasColumn(string $table, string $col): bool
    {
        $st = Db::pdo()->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS
                                   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $st->execute([$table, $col]);
        return (int)$st->fetchColumn() > 0;
    }

    /** Shared secret between this server and the relay (Cloudflare Worker). */
    public static function relaySecret(): string
    {
        return hash_hmac('sha256', 'relay', self::secret());
    }

    public static function secret(): string
    {
        return (string)Db::pdo()->query("SELECT v FROM meta WHERE k = 'app_secret'")->fetchColumn();
    }
}
