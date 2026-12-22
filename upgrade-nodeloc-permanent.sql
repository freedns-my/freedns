-- freedns.my - accounts first created through NodeLoc keep a durable marker.
--
-- Accounts that merely linked NodeLoc later must NOT receive this policy.  The marker is set at
-- account creation by nodeloc_login() and is intentionally independent of the current NodeLoc
-- linkage (unlinking NodeLoc must not remove the benefit).  Existing accounts are backfilled from
-- their creation audit entry, before any old log is purged.

ALTER TABLE users
  ADD COLUMN IF NOT EXISTS nodeloc_first_signup TINYINT(1) NOT NULL DEFAULT 0 AFTER nodeloc_linked_at;

UPDATE users u
  SET u.nodeloc_first_signup = 1
 WHERE EXISTS (
       SELECT 1 FROM audit_log a
        WHERE a.action = 'user_created_nodeloc'
          AND a.target_type = 'user'
          AND a.target_id = u.id
 );

-- Existing nl0.net names held by those accounts become permanent.  Deleted/rejected rows are left
-- alone: they no longer represent a name held by the account.
UPDATE domains d
  JOIN users u ON u.email_lower = LOWER(d.registrant_email)
   SET d.expires_at = NULL,
       d.renewal_notices = ''
 WHERE d.zone = 'nl0.net'
   AND d.status NOT IN ('rejected', 'deleted')
   AND u.nodeloc_first_signup = 1
   AND (d.expires_at IS NOT NULL OR d.renewal_notices <> '');
