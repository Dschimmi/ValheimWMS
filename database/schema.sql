-- ============================================================================
-- Valheim WMS - Datenbankschema (MySQL / MariaDB, InnoDB, UTF8MB4)
-- Meilenstein: v0.1.0
-- ============================================================================

CREATE DATABASE IF NOT EXISTS `valheim_wms`
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE `valheim_wms`;

-- ----------------------------------------------------------------------------
-- 1. Lagerkisten / Lagerplaetze (Konten)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `chests` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(20) DEFAULT NULL COMMENT 'Optionales Kurzzeichen, z.B. KUE-01',
    `name` VARCHAR(100) NOT NULL COMMENT 'Frei waehlbarer Lagerplatzname, z.B. Holz oder 3-2-2',
    `location` VARCHAR(100) DEFAULT NULL COMMENT 'Standort / Raum / Sektor',
    `chest_type` ENUM('HOLZ', 'PERSOENLICH', 'VERSTAERKT', 'SCHWARZMETALL', 'SONSTIGE')
        NOT NULL DEFAULT 'HOLZ',
    `storage_type` TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0=Standard, 1=Vernichter, 2=Sperrlager, 3=Wareneingang, 4=Nachschublager',
    `chest_count` SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Anzahl physischer Kisten an diesem Lagerplatz',
    `slot_capacity` SMALLINT UNSIGNED NOT NULL DEFAULT 10 COMMENT 'Gesamt-Slotkapazitaet aller Kisten dieses Lagerplatzes',
    `notes` TEXT DEFAULT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_chests_name` (`name`),
    UNIQUE KEY `uq_chests_code` (`code`),
    KEY `idx_chests_active_name` (`is_active`, `name`),
    KEY `idx_chests_active_storage_type` (`is_active`, `storage_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. Items / Rohstoffe / Produkte (Artikelstamm)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `items` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(120) NOT NULL,
    `category` ENUM(
        'ROHSTOFF',
        'ERZ_METALL',
        'ZUTAT',
        'NAHRUNG',
        'MET',
        'MONSTER_DROP',
        'SAMEN',
        'TROPHAEEN',
        'AUSRUESTUNG',
        'SONSTIGES'
    ) NOT NULL DEFAULT 'ROHSTOFF',
    `stack_size` SMALLINT UNSIGNED NOT NULL DEFAULT 50,
    `min_stock` INT UNSIGNED DEFAULT NULL COMMENT 'Optionaler Mindestbestand (Nachschub-Warnung)',
    `max_stock` INT UNSIGNED DEFAULT NULL COMMENT 'Optionaler Maximalbestand (Ueberschuss -> Vernichter)',
    `notes` VARCHAR(255) DEFAULT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_items_name` (`name`),
    KEY `idx_items_category_name` (`category`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2b. Bestandsgrenzen pro Item & Lagerplatz-Typ (ADR-0007)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `item_storage_limits` (
    `item_id` INT UNSIGNED NOT NULL,
    `storage_type` TINYINT UNSIGNED NOT NULL COMMENT '0=Standardlager, 4=Nachschublager',
    `min_stock` INT UNSIGNED DEFAULT NULL,
    `max_stock` INT UNSIGNED DEFAULT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`item_id`, `storage_type`),
    KEY `idx_isl_storage_type` (`storage_type`),
    CONSTRAINT `fk_isl_item`
        FOREIGN KEY (`item_id`) REFERENCES `items` (`id`)
        ON DELETE CASCADE
        ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. Buchungskopf (Beleg / Transaktion)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `bookings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `booking_type` ENUM('ZUGANG', 'ABGANG', 'UMBUCHUNG', 'INVENTUR', 'CRAFTING') NOT NULL,
    `reference_note` VARCHAR(255) DEFAULT NULL COMMENT 'Buchungstext / Anlass',
    `booked_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_bookings_type_date` (`booking_type`, `booked_at`),
    KEY `idx_bookings_date` (`booked_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. Buchungszeilen (Kontobewegungen pro Kiste & Item)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `booking_entries` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `booking_id` BIGINT UNSIGNED NOT NULL,
    `chest_id` INT UNSIGNED NOT NULL,
    `item_id` INT UNSIGNED NOT NULL,
    `quantity_delta` INT NOT NULL COMMENT 'Positiv = Zugang, Negativ = Abgang, 0 = Inventur bestaetigt',
    `expected_qty` INT UNSIGNED DEFAULT NULL COMMENT 'Nur bei INVENTUR: Soll-Bestand vor Buchung',
    `counted_qty` INT UNSIGNED DEFAULT NULL COMMENT 'Nur bei INVENTUR: Gezaehlter Ist-Bestand',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_be_booking` (`booking_id`),
    KEY `idx_be_chest_item` (`chest_id`, `item_id`),
    KEY `idx_be_item_chest` (`item_id`, `chest_id`),
    CONSTRAINT `fk_booking_entries_booking`
        FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    CONSTRAINT `fk_booking_entries_chest`
        FOREIGN KEY (`chest_id`) REFERENCES `chests` (`id`)
        ON DELETE RESTRICT
        ON UPDATE CASCADE,
    CONSTRAINT `fk_booking_entries_item`
        FOREIGN KEY (`item_id`) REFERENCES `items` (`id`)
        ON DELETE RESTRICT
        ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4b. Persistierte Kistenbestaende (Saldentabelle pro Kiste & Item)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `chest_stocks` (
    `chest_id` INT UNSIGNED NOT NULL,
    `item_id` INT UNSIGNED NOT NULL,
    `quantity` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Aktueller Ist-Bestand (>= 0 auf DB-Ebene garantiert)',
    `last_inventory_at` DATETIME DEFAULT NULL COMMENT 'Zeitpunkt der letzten bestaetigten Inventur',
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`chest_id`, `item_id`),
    KEY `idx_chest_stocks_item_qty` (`item_id`, `quantity`),
    CONSTRAINT `fk_chest_stocks_chest`
        FOREIGN KEY (`chest_id`) REFERENCES `chests` (`id`)
        ON DELETE RESTRICT
        ON UPDATE CASCADE,
    CONSTRAINT `fk_chest_stocks_item`
        FOREIGN KEY (`item_id`) REFERENCES `items` (`id`)
        ON DELETE RESTRICT
        ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. Herstellungsstationen (Stammdaten)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `crafting_stations` (
    `id` TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(80) NOT NULL,
    `sort_order` TINYINT UNSIGNED NOT NULL DEFAULT 100,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_stations_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `crafting_stations` (`name`, `sort_order`) VALUES
    ('Ohne Station / Hand', 10),
    ('Kohlenmeiler', 15),
    ('Werkbank', 20),
    ('Schmelzofen', 25),
    ('Schmiede', 30),
    ('Kochstation', 32),
    ('Eiserne Kochstation', 34),
    ('Kessel', 40),
    ('Vorbereitungstisch', 50),
    ('Met-Mischkessel', 60),
    ('Met-Gärfass', 70),
    ('Steinofen', 80),
    ('Steinmetz', 90),
    ('Hochofen', 92),
    ('Windmühle', 94),
    ('Spinnrad', 96),
    ('Handwerkstisch', 100),
    ('Eitr-Raffinerie', 105),
    ('Schwarzschmiede', 110),
    ('Galdr-Tisch', 120),
    ('Schmiede des Potentials', 130);

-- ----------------------------------------------------------------------------
-- 6. Rezepte (Kochen, Met, Waffen, Ruestungen, Bauen)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `recipes` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(120) NOT NULL,
    `recipe_type` ENUM(
        'KOCHEN',
        'MET',
        'WAFFE',
        'RUESTUNG',
        'WERKZEUG',
        'MUNITION',
        'BAUEN',
        'SONSTIGES'
    ) NOT NULL,
    `station_id` TINYINT UNSIGNED DEFAULT NULL,
    `station_level` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `output_item_id` INT UNSIGNED DEFAULT NULL COMMENT 'NULL bei Gebaeudeteilen ohne Inventar-Item',
    `output_quantity` SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Basis-Ertrag ohne Skill-Bonus',
    `notes` VARCHAR(255) DEFAULT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_recipes_name` (`name`),
    KEY `idx_recipes_type_name` (`recipe_type`, `name`),
    CONSTRAINT `fk_recipes_station`
        FOREIGN KEY (`station_id`) REFERENCES `crafting_stations` (`id`)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT `fk_recipes_output_item`
        FOREIGN KEY (`output_item_id`) REFERENCES `items` (`id`)
        ON DELETE SET NULL
        ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 7. Rezeptzutaten
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `recipe_ingredients` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `recipe_id` INT UNSIGNED NOT NULL,
    `item_id` INT UNSIGNED NOT NULL,
    `quantity` SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_recipe_ingredients` (`recipe_id`, `item_id`),
    KEY `idx_ri_item` (`item_id`),
    CONSTRAINT `chk_ri_quantity_positive` CHECK (`quantity` > 0),
    CONSTRAINT `fk_ri_recipe`
        FOREIGN KEY (`recipe_id`) REFERENCES `recipes` (`id`)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    CONSTRAINT `fk_ri_item`
        FOREIGN KEY (`item_id`) REFERENCES `items` (`id`)
        ON DELETE RESTRICT
        ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- VIEW 1: Aktueller Kisten-Saldo pro Kiste & Item (aus Saldentabelle chest_stocks)
-- ----------------------------------------------------------------------------
CREATE OR REPLACE VIEW `v_chest_stock` AS
SELECT
    cs.`chest_id`,
    c.`code` AS `chest_code`,
    c.`name` AS `chest_name`,
    c.`location` AS `chest_location`,
    c.`is_active` AS `chest_is_active`,
    c.`storage_type` AS `chest_storage_type`,
    cs.`item_id`,
    i.`name` AS `item_name`,
    i.`category` AS `item_category`,
    i.`stack_size` AS `item_stack_size`,
    cs.`quantity` AS `stock_qty`,
    cs.`last_inventory_at`,
    cs.`updated_at` AS `last_movement_at`
FROM `chest_stocks` cs
INNER JOIN `chests` c ON c.`id` = cs.`chest_id`
INNER JOIN `items` i  ON i.`id` = cs.`item_id`
WHERE cs.`quantity` > 0;

-- ----------------------------------------------------------------------------
-- VIEW 2: Gesamtbestand pro Item ueber alle Kisten (inkl. regulaerem Bestand storage_type=0)
-- ----------------------------------------------------------------------------
CREATE OR REPLACE VIEW `v_item_total_stock` AS
SELECT
    i.`id` AS `item_id`,
    i.`name` AS `item_name`,
    i.`category` AS `item_category`,
    i.`stack_size` AS `item_stack_size`,
    i.`min_stock` AS `item_min_stock`,
    i.`max_stock` AS `item_max_stock`,
    i.`is_active` AS `item_is_active`,
    CAST(COALESCE(SUM(cs.`quantity`), 0) AS UNSIGNED) AS `total_qty`,
    CAST(
        COALESCE(SUM(CASE WHEN c.`is_active` = 1 AND c.`storage_type` = 0 THEN cs.`quantity` ELSE 0 END), 0)
        AS UNSIGNED
    ) AS `regular_qty`,
    COUNT(CASE WHEN cs.`quantity` > 0 THEN 1 END) AS `chest_count`
FROM `items` i
LEFT JOIN `chest_stocks` cs ON cs.`item_id` = i.`id`
LEFT JOIN `chests` c        ON c.`id` = cs.`chest_id`
GROUP BY
    i.`id`,
    i.`name`,
    i.`category`,
    i.`stack_size`,
    i.`min_stock`,
    i.`max_stock`,
    i.`is_active`;