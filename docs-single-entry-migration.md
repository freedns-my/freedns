# Single-entry panel migration (merchant + user)

## What changes
- Merchants sign in at `https://freedns.my/account/login.php` — the same entry, session and
  console as ordinary accounts. After sign-in the role (`users.is_merchant`) selects the
  merchant menu, overview cards and page access via the capability table in
  `inc/merchant.php` (`fd_panel_capabilities()` / `fd_panel_menu_groups()`).
- Consumer-only pages (shop, market, mail forwarding, quota upgrade, …) stay closed to
  merchants: the guard sends them to the overview, exactly as the old dash host did.
- `dash.freedns.my` panel/root URLs redirect (307, method preserved) to the same path on
  freedns.my. **API routes on dash (`/api.php`, `/open/*`, …) are untouched**, so existing
  merchant integrations and documented API base URLs keep working.

## Session / cookie impact
- Sessions are host-only cookies (`freednssid`, no Domain attribute). The old dash session
  does **not** carry over: each merchant signs in once on freedns.my after deploy. No
  password, TOTP or token changes; API tokens are unaffected.

## Merchant notification checklist
1. New sign-in address: freedns.my/account (old dash bookmarks redirect automatically).
2. Expect one fresh sign-in; bookmarks to dash panel pages keep working via redirect.
3. API base URL unchanged — no client config change needed.
4. Merchant workspace (menu, API quota card, auto-approved developer apps) is unchanged.

## Rollback
Revert this PR; dash host rules and separate sessions return. No schema or data migration.
