-- Golf Scores schema (SQLite).
-- The golf tables keep the column names of the original MySQL version, so its
-- JSON backup ("Export -> Full backup") imports unchanged, ids included.
-- AUTOINCREMENT: ids of deleted rounds are never reused, so a phone holding an old
-- round's offline scores can't upload them into a different round.

-- --- Accounts ---

CREATE TABLE users (
    id                  INTEGER PRIMARY KEY AUTOINCREMENT,
    username            TEXT NOT NULL UNIQUE COLLATE NOCASE,
    password_hash       TEXT NOT NULL,
    role                TEXT NOT NULL DEFAULT 'member' CHECK (role IN ('admin', 'member')),
    session_epoch       INTEGER NOT NULL DEFAULT 0,  -- bumped to sign out every session of this user
    created_at          TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    password_changed_at TEXT,
    last_login_at       TEXT,
    last_login_ip       TEXT
);

CREATE TABLE login_failures (
    id           INTEGER PRIMARY KEY,
    ip_address   TEXT NOT NULL,
    username     TEXT NOT NULL,
    attempted_at INTEGER NOT NULL  -- unix time
);
CREATE INDEX idx_login_failures_ip ON login_failures (ip_address, attempted_at);
CREATE INDEX idx_login_failures_user ON login_failures (username, attempted_at);

CREATE TABLE app_settings (
    key   TEXT PRIMARY KEY,
    value TEXT NOT NULL
);

-- --- Golf ---

CREATE TABLE players (
    player_id INTEGER PRIMARY KEY AUTOINCREMENT,
    name      TEXT NOT NULL,
    email     TEXT
);

CREATE TABLE courses (
    course_id INTEGER PRIMARY KEY AUTOINCREMENT,
    name      TEXT NOT NULL,
    location  TEXT,
    rating    REAL,
    slope     INTEGER
);

CREATE TABLE holes (
    hole_id     INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id   INTEGER NOT NULL REFERENCES courses (course_id) ON DELETE CASCADE,
    hole_number INTEGER NOT NULL,
    par         INTEGER NOT NULL,
    yardage     INTEGER,
    UNIQUE (course_id, hole_number)
);

CREATE TABLE outings (
    outing_id INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id INTEGER NOT NULL REFERENCES courses (course_id),
    play_date TEXT NOT NULL  -- YYYY-MM-DD
);
CREATE INDEX idx_outings_date ON outings (play_date);
CREATE INDEX idx_outings_course ON outings (course_id);

CREATE TABLE outing_players (
    outing_player_id INTEGER PRIMARY KEY AUTOINCREMENT,
    outing_id        INTEGER NOT NULL REFERENCES outings (outing_id) ON DELETE CASCADE,
    player_id        INTEGER NOT NULL REFERENCES players (player_id)
);
CREATE INDEX idx_outing_players_outing ON outing_players (outing_id);
CREATE INDEX idx_outing_players_player ON outing_players (player_id);

CREATE TABLE scores (
    score_id         INTEGER PRIMARY KEY AUTOINCREMENT,
    outing_player_id INTEGER NOT NULL REFERENCES outing_players (outing_player_id) ON DELETE CASCADE,
    hole_id          INTEGER NOT NULL REFERENCES holes (hole_id),
    strokes          INTEGER,
    putts            INTEGER,  -- NULL: not tracked
    fir              INTEGER,  -- fairway hit 1/0, NULL: not tracked
    gir              INTEGER   -- green in regulation 1/0, NULL: not tracked
);
CREATE INDEX idx_scores_op ON scores (outing_player_id, hole_id);
CREATE INDEX idx_scores_hole ON scores (hole_id);
