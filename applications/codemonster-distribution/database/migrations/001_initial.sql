CREATE SCHEMA distribution_state CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;
CREATE SCHEMA distribution_continuity CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;

CREATE TABLE distribution_state.projection (
    slot TINYINT UNSIGNED PRIMARY KEY CHECK (slot = 1),
    checkpoint BLOB NOT NULL,
    projection MEDIUMBLOB NOT NULL
) ENGINE=InnoDB;

CREATE TABLE distribution_continuity.events (
    sequence BIGINT UNSIGNED PRIMARY KEY,
    event_bytes VARBINARY(4096) NOT NULL,
    delta_bytes MEDIUMBLOB NOT NULL,
    result_bytes MEDIUMBLOB NULL
) ENGINE=InnoDB;
