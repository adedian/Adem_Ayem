-- 021: Catatan Internal (hanya Superadmin). Terpisah dari Pusat Informasi (announcements): tidak ada target penerima dan
-- tidak pernah tampil ke peran lain. Hanya MENAMBAH tabel. Catatan yang "dihapus" hanya diberi deleted_at (tidak hilang dari database).
CREATE TABLE internal_notes (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    title      VARCHAR(150) NOT NULL,
    body       TEXT NOT NULL,
    created_by INT UNSIGNED NOT NULL,
    updated_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY ix_internal_notes_created (deleted_at, created_at),
    CONSTRAINT fk_internal_notes_creator FOREIGN KEY (created_by) REFERENCES users (id),
    CONSTRAINT fk_internal_notes_updater FOREIGN KEY (updated_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
