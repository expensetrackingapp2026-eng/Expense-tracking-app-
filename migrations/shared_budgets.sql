-- ============================================================
-- Shared Budgets & Bill Splitting — schema migration
-- Database: expense_tracker (MySQL 8 / MariaDB)
-- Idempotent: apply via tests/apply_migration.php or mysql CLI
-- ============================================================

-- 1) Extend personal expenses with shared-budget columns --------------
ALTER TABLE expenses
  ADD COLUMN workspace_id INT NULL DEFAULT NULL,
  ADD COLUMN split_type ENUM('equal','exact','percent','shares') NOT NULL DEFAULT 'equal';

CREATE INDEX idx_expenses_workspace ON expenses(workspace_id);

-- 2) Shared budget workspaces (groups) --------------------------------
CREATE TABLE workspaces (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(100) NOT NULL,
  created_by  INT NOT NULL,
  version     INT NOT NULL DEFAULT 1,           -- SSE change counter
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ws_creator FOREIGN KEY (created_by)
    REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- FK added after workspaces exists (see step 7 at end of file)

-- 3) Membership -------------------------------------------------------
CREATE TABLE workspace_members (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  workspace_id  INT NOT NULL,
  user_id       INT NOT NULL,
  role          ENUM('owner','member') NOT NULL DEFAULT 'member',
  status        ENUM('active','left')   NOT NULL DEFAULT 'active',
  joined_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ws_user (workspace_id, user_id),
  KEY idx_members_user (user_id),
  CONSTRAINT fk_mem_ws   FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
  CONSTRAINT fk_mem_user FOREIGN KEY (user_id)     REFERENCES users(id)     ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 4) Invitations ------------------------------------------------------
CREATE TABLE workspace_invites (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  workspace_id  INT NOT NULL,
  invited_by    INT NOT NULL,
  email         VARCHAR(100) NOT NULL,
  token         CHAR(64) NOT NULL,
  status        ENUM('pending','accepted','declined','revoked') NOT NULL DEFAULT 'pending',
  expires_at    DATETIME NOT NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_inv_token (token),
  KEY idx_inv_email (email, status),
  KEY idx_inv_ws (workspace_id),
  CONSTRAINT fk_inv_ws   FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
  CONSTRAINT fk_inv_user FOREIGN KEY (invited_by)   REFERENCES users(id)     ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 5) Per-person split lines for each shared expense -------------------
CREATE TABLE expense_splits (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  expense_id   INT NOT NULL,
  user_id      INT NOT NULL,
  share_amount DECIMAL(10,2) NOT NULL,          -- what this person owes
  UNIQUE KEY uq_split (expense_id, user_id),
  KEY idx_split_user (user_id),
  CONSTRAINT fk_split_expense FOREIGN KEY (expense_id) REFERENCES expenses(id) ON DELETE CASCADE,
  CONSTRAINT fk_split_user    FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 6) Settlements (recording real payments between members) ------------
CREATE TABLE settlements (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  workspace_id  INT NOT NULL,
  payer_id      INT NOT NULL,                   -- who gave the money
  payee_id      INT NOT NULL,                   -- who received it
  amount        DECIMAL(10,2) NOT NULL,
  note          VARCHAR(255) NULL,
  created_by    INT NOT NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_set_ws (workspace_id),
  CONSTRAINT fk_set_ws    FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
  CONSTRAINT fk_set_payer FOREIGN KEY (payer_id)     REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_set_payee FOREIGN KEY (payee_id)     REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_set_by    FOREIGN KEY (created_by)   REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 7) FK from expenses -> workspaces (added after both tables exist) ---
ALTER TABLE expenses ADD CONSTRAINT fk_expenses_workspace
  FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE SET NULL;
