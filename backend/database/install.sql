-- =============================================================================
-- Azur Lane Companion — database installation script (schema version 1)
--
-- Target: MariaDB 10.2.7+ / MySQL 5.7.8+ (JSON column type), InnoDB, utf8mb4.
-- Safe to run more than once: every statement is idempotent.
--
-- Usage (phpMyAdmin / Adminer on KSWEB):
--   1. Create the database:  CREATE DATABASE azurlane_companion
--                            CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
--   2. Select it and import this file.
-- Or let install.php do both steps for you.
--
-- Personal collection tables:  ships, equipment, ship_equipment, fleets,
--                              fleet_ships, collection_stats
-- Reference (game) data:       ref_ships  (synced from Lycoris-AzurAPI,
--                              never written by personal-data endpoints)
-- Operations:                  api_tokens, import_history, sync_history,
--                              rate_limits, app_meta
-- All DATETIME columns are UTC (the API sets time_zone = '+00:00').
-- =============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- -----------------------------------------------------------------------------
-- Key/value store for schema version and reference-data metadata.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS app_meta (
    meta_key    VARCHAR(64)  NOT NULL,
    meta_value  TEXT         NULL,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (meta_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- API tokens. Only the SHA-256 hash of each token is stored.
-- scope is hierarchical: admin > write > read. Claude/MCP tokens use "read".
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS api_tokens (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name          VARCHAR(80)  NOT NULL,
    token_prefix  VARCHAR(16)  NOT NULL COMMENT 'First characters of the token, for identification only',
    token_hash    CHAR(64)     NOT NULL COMMENT 'SHA-256 hex of the full token',
    scope         ENUM('read','write','admin') NOT NULL DEFAULT 'read',
    last_used_at  DATETIME     NULL,
    last_used_ip  VARCHAR(45)  NULL,
    expires_at    DATETIME     NULL,
    revoked_at    DATETIME     NULL,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_api_tokens_hash (token_hash),
    KEY idx_api_tokens_prefix (token_prefix)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Reference ship catalogue (Lycoris-AzurAPI). Kept separate from the personal
-- collection; personal ships link to it through ships.game_id (soft link, no
-- foreign key) so reference data can be re-synced at any time.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ref_ships (
    game_id             INT UNSIGNED NOT NULL,
    name_en             VARCHAR(100) NOT NULL,
    name_jp             VARCHAR(100) NULL,
    name_cn             VARCHAR(100) NULL,
    code                VARCHAR(120) NULL,
    rarity              VARCHAR(20)  NOT NULL,
    stars               TINYINT UNSIGNED NULL,
    class_name          VARCHAR(100) NULL,
    hull_type           VARCHAR(40)  NOT NULL,
    retrofit_hull_type  VARCHAR(40)  NULL,
    faction             VARCHAR(60)  NOT NULL,
    has_retrofit        TINYINT(1)   NOT NULL DEFAULT 0,
    thumbnail_url       VARCHAR(255) NULL,
    wiki_url            VARCHAR(255) NULL,
    stats               JSON NULL COMMENT 'level100/level120 (+Retrofit) stat blocks',
    slots               JSON NULL COMMENT 'Equipment slot types with efficiencies',
    skills              JSON NULL,
    limit_breaks        JSON NULL,
    fleet_tech          JSON NULL,
    construction        JSON NULL,
    obtained_from       JSON NULL,
    data_version        VARCHAR(40)  NULL COMMENT 'generatedAt of the upstream dataset',
    content_hash        CHAR(40)     NOT NULL DEFAULT '' COMMENT 'SHA-1 of the stored fields; unchanged rows are skipped on re-sync',
    synced_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (game_id),
    KEY idx_ref_ships_name (name_en),
    KEY idx_ref_ships_faction (faction),
    KEY idx_ref_ships_hull (hull_type),
    KEY idx_ref_ships_rarity (rarity)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Personal ship collection: one record per ship (name and game_id are unique).
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ships (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    game_id         INT UNSIGNED NULL COMMENT 'ref_ships.game_id when identified',
    name            VARCHAR(100) NOT NULL,
    rarity          ENUM('Normal','Rare','Elite','Super Rare','Ultra Rare','Priority','Decisive') NOT NULL,
    faction         VARCHAR(60)  NOT NULL,
    ship_type       VARCHAR(40)  NOT NULL,
    level           TINYINT UNSIGNED  NOT NULL DEFAULT 1,
    experience      INT UNSIGNED      NOT NULL DEFAULT 0,
    stars           TINYINT UNSIGNED  NOT NULL DEFAULT 1,
    limit_break     TINYINT UNSIGNED  NOT NULL DEFAULT 0,
    retrofitted     TINYINT(1)        NOT NULL DEFAULT 0,
    affinity        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    oathed          TINYINT(1)        NOT NULL DEFAULT 0,
    owned           TINYINT(1)        NOT NULL DEFAULT 1,
    notes           VARCHAR(500) NULL,
    source          ENUM('manual','import','ocr') NOT NULL DEFAULT 'manual',
    ocr_confidence  DECIMAL(5,4) NULL COMMENT '0..1, set when the record came from OCR',
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ships_name (name),
    UNIQUE KEY uq_ships_game_id (game_id),
    KEY idx_ships_faction (faction),
    KEY idx_ships_type (ship_type),
    KEY idx_ships_rarity (rarity),
    KEY idx_ships_level (level),
    KEY idx_ships_owned (owned),
    KEY idx_ships_updated (updated_at),
    CONSTRAINT chk_ships_level CHECK (level BETWEEN 1 AND 125),
    CONSTRAINT chk_ships_stars CHECK (stars BETWEEN 1 AND 6),
    CONSTRAINT chk_ships_limit_break CHECK (limit_break BETWEEN 0 AND 3),
    CONSTRAINT chk_ships_affinity CHECK (affinity <= 200),
    CONSTRAINT chk_ships_ocr CHECK (ocr_confidence IS NULL OR (ocr_confidence >= 0 AND ocr_confidence <= 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Equipment inventory: one row per (equipment, enhancement level) stack.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS equipment (
    id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
    game_id            INT UNSIGNED NULL,
    name               VARCHAR(120) NOT NULL,
    category           ENUM('weapon','aircraft','auxiliary','augment','other') NOT NULL,
    equipment_type     VARCHAR(40)  NOT NULL,
    rarity             ENUM('Normal','Rare','Elite','Super Rare','Ultra Rare') NOT NULL,
    enhancement_level  TINYINT UNSIGNED NOT NULL DEFAULT 0,
    quantity           INT UNSIGNED     NOT NULL DEFAULT 1,
    stats              JSON NULL COMMENT 'Stat name => value, as entered or recognised',
    notes              VARCHAR(500) NULL,
    source             ENUM('manual','import','ocr') NOT NULL DEFAULT 'manual',
    ocr_confidence     DECIMAL(5,4) NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_equipment_name_enhancement (name, enhancement_level),
    UNIQUE KEY uq_equipment_game_enhancement (game_id, enhancement_level),
    KEY idx_equipment_category (category),
    KEY idx_equipment_type (equipment_type),
    KEY idx_equipment_rarity (rarity),
    CONSTRAINT chk_equipment_enhancement CHECK (enhancement_level <= 13),
    CONSTRAINT chk_equipment_ocr CHECK (ocr_confidence IS NULL OR (ocr_confidence >= 0 AND ocr_confidence <= 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Equipment loadout per ship. Slots 1-5 = gear, 6 = augment module.
-- Deleting a ship or an equipment stack removes its loadout rows.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ship_equipment (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ship_id       INT UNSIGNED NOT NULL,
    equipment_id  INT UNSIGNED NOT NULL,
    slot          TINYINT UNSIGNED NOT NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ship_equipment_slot (ship_id, slot),
    KEY idx_ship_equipment_equipment (equipment_id),
    CONSTRAINT fk_ship_equipment_ship FOREIGN KEY (ship_id)
        REFERENCES ships (id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_ship_equipment_equipment FOREIGN KEY (equipment_id)
        REFERENCES equipment (id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT chk_ship_equipment_slot CHECK (slot BETWEEN 1 AND 6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Fleets and their ship assignments.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS fleets (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name        VARCHAR(60)  NOT NULL,
    fleet_type  ENUM('surface','submarine') NOT NULL DEFAULT 'surface',
    purpose     ENUM('general','campaign','event','exercise','operation_siren','commission','other') NOT NULL DEFAULT 'general',
    formation   ENUM('line_ahead','double_line','diamond') NULL,
    notes       VARCHAR(500) NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleets_name (name),
    KEY idx_fleets_type (fleet_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_ships (
    fleet_id    INT UNSIGNED NOT NULL,
    ship_id     INT UNSIGNED NOT NULL,
    position    ENUM('main','vanguard','submarine') NOT NULL,
    slot        TINYINT UNSIGNED NOT NULL COMMENT '1-3; main slot 1 is the flagship',
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (fleet_id, position, slot),
    UNIQUE KEY uq_fleet_ships_ship (fleet_id, ship_id),
    KEY idx_fleet_ships_ship (ship_id),
    CONSTRAINT fk_fleet_ships_fleet FOREIGN KEY (fleet_id)
        REFERENCES fleets (id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_fleet_ships_ship FOREIGN KEY (ship_id)
        REFERENCES ships (id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT chk_fleet_ships_slot CHECK (slot BETWEEN 1 AND 3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Daily snapshot of collection statistics (one row per UTC day).
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS collection_stats (
    id                     INT UNSIGNED NOT NULL AUTO_INCREMENT,
    snapshot_date          DATE NOT NULL,
    ships_owned            INT UNSIGNED NOT NULL DEFAULT 0,
    ships_tracked          INT UNSIGNED NOT NULL DEFAULT 0,
    reference_ships        INT UNSIGNED NOT NULL DEFAULT 0,
    reference_owned        INT UNSIGNED NOT NULL DEFAULT 0,
    completion_percent     DECIMAL(5,2) NULL,
    ships_max_level        INT UNSIGNED NOT NULL DEFAULT 0,
    ships_max_limit_break  INT UNSIGNED NOT NULL DEFAULT 0,
    ships_retrofitted      INT UNSIGNED NOT NULL DEFAULT 0,
    ships_oathed           INT UNSIGNED NOT NULL DEFAULT 0,
    average_level          DECIMAL(5,2) NULL,
    equipment_stacks       INT UNSIGNED NOT NULL DEFAULT 0,
    equipment_total        INT UNSIGNED NOT NULL DEFAULT 0,
    fleets                 INT UNSIGNED NOT NULL DEFAULT 0,
    breakdown              JSON NULL,
    computed_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_collection_stats_date (snapshot_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Import audit trail (previews are not recorded). checksum = SHA-256 of the
-- uploaded content, used to warn about re-importing the same file.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS import_history (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    format           ENUM('json','csv') NOT NULL,
    entity_type      ENUM('all','ships','equipment') NOT NULL DEFAULT 'all',
    mode             ENUM('merge','replace') NOT NULL DEFAULT 'merge',
    filename         VARCHAR(255) NULL,
    checksum         CHAR(64) NOT NULL,
    status           ENUM('completed','partial','failed') NOT NULL,
    rows_total       INT UNSIGNED NOT NULL DEFAULT 0,
    created_count    INT UNSIGNED NOT NULL DEFAULT 0,
    updated_count    INT UNSIGNED NOT NULL DEFAULT 0,
    unchanged_count  INT UNSIGNED NOT NULL DEFAULT 0,
    skipped_count    INT UNSIGNED NOT NULL DEFAULT 0,
    error_count      INT UNSIGNED NOT NULL DEFAULT 0,
    summary          JSON NULL,
    errors           JSON NULL,
    token_id         INT UNSIGNED NULL,
    duration_ms      INT UNSIGNED NOT NULL DEFAULT 0,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_import_history_checksum (checksum),
    KEY idx_import_history_created (created_at),
    CONSTRAINT fk_import_history_token FOREIGN KEY (token_id)
        REFERENCES api_tokens (id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Synchronisation log: reference-data syncs, imports, exports, client syncs.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS sync_history (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    sync_type        VARCHAR(40)  NOT NULL COMMENT 'reference_ships | import | export',
    status           ENUM('running','success','failed') NOT NULL DEFAULT 'running',
    source           VARCHAR(255) NULL,
    items_processed  INT UNSIGNED NOT NULL DEFAULT 0,
    items_created    INT UNSIGNED NOT NULL DEFAULT 0,
    items_updated    INT UNSIGNED NOT NULL DEFAULT 0,
    items_failed     INT UNSIGNED NOT NULL DEFAULT 0,
    message          VARCHAR(500) NULL,
    details          JSON NULL,
    token_id         INT UNSIGNED NULL,
    started_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at      DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_sync_history_type_started (sync_type, started_at),
    CONSTRAINT fk_sync_history_token FOREIGN KEY (token_id)
        REFERENCES api_tokens (id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Fixed-window rate-limit counters.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS rate_limits (
    bucket        VARCHAR(100) NOT NULL,
    window_start  INT UNSIGNED NOT NULL,
    hits          INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (bucket),
    KEY idx_rate_limits_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO app_meta (meta_key, meta_value) VALUES ('schema_version', '1');
