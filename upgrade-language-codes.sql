-- freedns.my - widen the stored language codes so zh-hant (7 characters) fits.
--
-- users.language, domains.language and chat_threads.language were VARCHAR(5). Logging in,
-- registering, requesting a name or opening a chat thread while viewing Traditional Chinese
-- therefore failed with "Data too long for column 'language'" (the login page returned HTTP 500).
-- The extra languages (ja, ko, ms) already fit; zh-hant did not. 16 leaves room for future codes.
--
-- Run this once on an existing installation. Fresh installs get VARCHAR(16) from schema.sql.

ALTER TABLE users
  MODIFY language VARCHAR(16) NOT NULL DEFAULT 'en';

ALTER TABLE domains
  MODIFY language VARCHAR(16) NOT NULL DEFAULT 'en';

ALTER TABLE chat_threads
  MODIFY language VARCHAR(16) NOT NULL DEFAULT 'en';
