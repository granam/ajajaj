-- Identity: one credential entity, two profiles, roles as data, and opaque API tokens.
--
-- Vendure's shape (docs/auth.md). `app_user` is the only thing that authenticates;
-- `admin_user` and `customer` are profiles hanging off it. Not one shared table with an
-- is_staff flag — Saleor does that and now needs a query whose only purpose is to undo the
-- conflation — and not two credential entities either, which duplicates password reset,
-- lockout and token issuance twice and lets the two drift.
--
-- `app_user`, not `user`: USER is a reserved word in PostgreSQL, and while Doctrine quotes it
-- in its own DDL, anything building SQL by hand (the fixtures purger, a diagnostic query) does
-- not. Same reason locale.is_default is not called `default`.
--
-- customer.user_id is NULLABLE, and that is the load-bearing column here. Guest checkout is
-- the normal path for a Czech e-shop, so a customer must exist with no credential; NOT NULL
-- would force a fake account per guest order — one nobody can log into, indistinguishable
-- from a real one. SET NULL rather than CASCADE for the same reason: deleting an account must
-- not take its orders' customer with it.
--
-- role.permissions is JSON holding permission *names*, and there is deliberately no permission
-- table to join to. The vocabulary lives in code (Ajajaj\Authorization), so a table would be a
-- second copy kept in step by a migration — exactly what "permissions are code, roles are
-- data" refuses. Composing a role stays an INSERT.
--
-- role_assignment is an entity rather than a plain many-to-many join table, because it carries
-- `scope`: "manage products, in the Polish store" is a row, not a code change. Three surveyed
-- cores reached that independently — the strongest signal in the survey. It is null everywhere
-- today (there is one shop) and exists from the first migration because retrofitting a scope
-- across grants that already exist is the expensive change.
--
-- ON DELETE RESTRICT on role_assignment.role_id: removing a role people still hold should fail
-- rather than silently strip their grants. Whoever means to remove it revokes the assignments
-- first, deliberately.
--
-- user_api_token stores only a SHA-256 of the token, never the token. The table must not be a
-- list of working credentials — a dump, a backup or a read-only replica would otherwise hand
-- over every account. Unsalted and not a password hash on purpose: the token is 32 random
-- bytes we generated, so there is nothing to guess and a work factor would only slow every
-- authenticated request, while a per-token salt would turn an index lookup into a table scan.
--
-- No user is created here. The first administrator is a console command (ajajaj:admin:create),
-- because a migration cannot prompt for a password and would bake a shared hash into a history
-- that migrations:reset replays on every developer machine and every CI run. The super-admin
-- *role* is data every environment needs, so it is a basic-data migration beside this one.

CREATE TABLE admin_user (display_name VARCHAR(255) NOT NULL, id UUID NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, user_id UUID NOT NULL, PRIMARY KEY (id));
CREATE UNIQUE INDEX UNIQ_AD8A54A9A76ED395 ON admin_user (user_id);
CREATE TABLE app_user (email VARCHAR(180) NOT NULL, password VARCHAR(255) NOT NULL, is_active BOOLEAN DEFAULT true NOT NULL, id UUID NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id));
CREATE UNIQUE INDEX UNIQ_88BDF3E9E7927C74 ON app_user (email);
CREATE TABLE role_assignment (scope VARCHAR(64) DEFAULT NULL, id UUID NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, user_id UUID NOT NULL, role_id UUID NOT NULL, PRIMARY KEY (id));
CREATE INDEX IDX_BFF12E96A76ED395 ON role_assignment (user_id);
CREATE INDEX IDX_BFF12E96D60322AC ON role_assignment (role_id);
CREATE UNIQUE INDEX user_role_scope ON role_assignment (user_id, role_id, scope);
CREATE TABLE role (name VARCHAR(64) NOT NULL, permissions JSON NOT NULL, id UUID NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id));
CREATE UNIQUE INDEX UNIQ_57698A6A5E237E06 ON role (name);
CREATE TABLE customer (email VARCHAR(180) NOT NULL, id UUID NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, user_id UUID DEFAULT NULL, PRIMARY KEY (id));
CREATE UNIQUE INDEX UNIQ_81398E09A76ED395 ON customer (user_id);
CREATE TABLE user_api_token (token_hash VARCHAR(64) NOT NULL, label VARCHAR(100) NOT NULL, expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, user_id UUID NOT NULL, PRIMARY KEY (id));
CREATE UNIQUE INDEX UNIQ_7B42780FB3BC57DA ON user_api_token (token_hash);
CREATE INDEX IDX_7B42780FA76ED395 ON user_api_token (user_id);
ALTER TABLE admin_user ADD CONSTRAINT FK_AD8A54A9A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE NOT DEFERRABLE;
ALTER TABLE role_assignment ADD CONSTRAINT FK_BFF12E96A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE NOT DEFERRABLE;
ALTER TABLE role_assignment ADD CONSTRAINT FK_BFF12E96D60322AC FOREIGN KEY (role_id) REFERENCES role (id) ON DELETE RESTRICT NOT DEFERRABLE;
ALTER TABLE customer ADD CONSTRAINT FK_81398E09A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE SET NULL NOT DEFERRABLE;
ALTER TABLE user_api_token ADD CONSTRAINT FK_7B42780FA76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE NOT DEFERRABLE;
