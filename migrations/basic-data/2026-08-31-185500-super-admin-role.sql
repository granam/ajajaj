-- The core's statement uses uuidv7() and ON CONFLICT, neither of which MariaDB 11.4 has. The
-- id is a UUIDv7 written out once, so unlike the core's it is the same on every database.
INSERT INTO role (id, name, permissions, created_at)
VALUES ('01a22184-de90-74a8-8199-4f7ac4ae7e56', 'super-admin', '["*:*"]', UTC_TIMESTAMP())
ON DUPLICATE KEY UPDATE name = name;
