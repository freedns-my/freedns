# freedns.my

A small, plain text domain registry in the style of **nic.eu.org**, extended with a record manager:
applicants request a name under one of your zones (for example `freedns.my` or `asia.ci`), a registry
operator reviews the request by hand, and afterwards the registrant can change the records of a name —
including sub-names such as `www.myname.freedns.my` — through a self-service page whose changes queue for
review.

* Interface: plain text, monospace, no images, no JavaScript. Links are blue and turn purple once
  visited, exactly like the classic browser default that nic.eu.org uses.
* Two public languages: **English** in the site root and **Chinese** under `/zh/`
  (`https://freedns.my/zh/index.php`), with a language switcher on every public page. The back office
  stays in English.
  *(Updated: the site now ships **six** complete catalogues - English, Simplified Chinese, Traditional
  Chinese, Japanese, Korean and Malay (`inc/lang/`, 1128 keys each), each with its own folder
  (`/zh/`, `/zh-hant/`, `/ja/`, `/ko/`, `/ms/`) and a chooser at `/language.php`. The back office is
  still English only.)*
* Cookies: the home page, the domain list and the policy page set no cookie at all. The request form, the
  status page, the manage page and the back office use a session cookie (CSRF protection and sign-in).
* Stack: **PHP 8.0+** (developed and tested on 8.1 - the code uses `str_starts_with()` and other 8.x
  string functions) with MySQL/MariaDB, ready for **aaPanel**.
* Also included now: an OAuth 2.0 open platform (`oauth/`, `open/v1/`, `inc/openplatform.php`) so third
  parties can sign a user in and read what that user allowed, plus a per-account API key (`api.php`).
* No framework, no Composer, no build step: upload the folder and open `install.php`.

> **Records, not delegations.** A request carries records for the name itself (`@`): `A`, `AAAA` or
> `CNAME`. Once the name is active the registrant can add sub-names and `TXT` records. Delegation to the
> applicant's own name servers is deliberately not offered yet: the zones are not listed in the
> **Public Suffix List** (PSL). See section 4.

---

## 1. What is included

### Public pages (English at the root, Chinese under `/zh/`)

| Page | Purpose |
| --- | --- |
| `index.php` | Home page: editable announcement, chat-group link, zone overview, registry status, instructions |
| `request.php` | Request form: zone, label, applicant, 1–4 records for the name itself (`A`/`AAAA`/`CNAME`), optional **reserved-name** option |
| `status.php` | Applicant self-service lookup: request code + e-mail shows the state and the records |
| `manage.php` | **Record manager**: change records, add sub-names, add CNAME/TXT, remove records, withdraw a queued change |
| `domains.php` | Public list of active names with their records, search, zone filter and A–Z filter |
| `doc.php` | Registration policy and documentation, editable in the back office, in both languages |
| `whois.php` | **WHOIS lookup**: names of this registry from its own register, other domains through RDAP (port 43 as fallback) |
| `prs.php` | **GitHub pull requests**: mirrored PRs, descriptions, commits, files/diffs, read-only GitHub discussion and FreeDNS-only comments |

`zh/index.php`, `zh/request.php`, `zh/status.php`, `zh/manage.php`, `zh/domains.php` and `zh/doc.php` are
thin wrappers: they set the language and include the same page logic from the site root, so links, forms
and validation messages stay inside `/zh/`.

### Administration (`/admin/`, English, password protected, session based)

| Page | Purpose |
| --- | --- |
| `admin/index.php` | Dashboard: counts, **two review queues** (new requests, record changes), zone overview, checklist |
| `admin/domains.php` | All records with status/zone filter, search and bulk status actions |
| `admin/users.php` | **User accounts**: filter/page the console accounts, see how each account registered (GitHub, NodeLoc, Invite Code, Cloudflare, VC.CI NIC, Zerexa, Email, or an admin/test source), edit user name, e-mail, status and language, set a password (or generate one), resend the confirmation or reset mail, suspend/reactivate/delete — single or in bulk |
| `admin/edit.php` | Full record editor: label, status, applicant, **the DNS records**, notes, per-record history |
| `admin/decision.php` | Applies approve / reject / suspend / reactivate / delete (single or bulk) |
| `admin/changes.php` | Queue of proposed record changes with bulk approve/reject |
| `admin/change.php` | One change request: diff against the live records, approve or reject with a note |
| `admin/zones.php` | **Zones**: add/edit suffixes (English and Chinese title/description), open/close, limits, sub-names |
| `admin/reserved.php` | **Reserved names**: per-zone list, bulk import (one name per line), remove, shows whether each name is already registered |
| `admin/dns.php` | **DNS (Cloudflare)**: API token, per-suffix zone bindings, failure policy, full reconciliation, cron key, recent `cf_*` activity |
| `admin/limits.php` | **Rate limits**: anti-flood switch, thresholds, whitelist, tracked and blocked addresses, manual block/unblock |

Everything except `index.php`, `domains.php` and `changes.php` is reserved for **owner** accounts: a
reviewer does not see those entries in the navigation and gets `403` on the address itself. `edit.php` is
read only for a reviewer.
| `admin/settings.php` | Site texts in both languages, limits, TTL, self-service switch, contact address, **user console** and **admin entry** |
| `admin/mail.php` | **Mail**: SMTP server, mailbox and password, sender address, notifications, test message |
| `admin/admins.php` | Administrator accounts: add, remove, owner rights, change own password |
| `admin/logs.php` | Audit log with filter and housekeeping |
| `admin/export.php` | Per zone: BIND style zone data, CSV, JSON |

### Record types
| Type | Rules |
| --- | --- |
| `A` | public IPv4 address; several per name allowed (round robin) |
| `AAAA` | public IPv6 address, stored canonically (`2001:0DB8:0::1` → `2001:db8::1`) |
| `CNAME` | host name target; allowed for the name itself **and** for sub-names, but it must be the only record of that name |
| `TXT` | up to 255 characters, no control characters; quoted and escaped in the zone export |

Rules that are enforced everywhere:

* The registered name itself needs at least one `A`, `AAAA` or `CNAME` record.
* At registration: **4 rows**, only `A`, `AAAA` and `CNAME`, only for the name itself (`@`); `TXT` records
  and sub-names can be added after approval.
* After approval: the editor shows the live records plus empty rows, **10 rows in total** (three extra rows
  when a name already holds ten or more), and every type is available.
* One label per sub-name (`www`, `mail`, `shop`, …); deeper levels such as `a.b.name` are refused, and a
  CNAME cannot point at itself.
* At most `max_records_per_domain` records per name (20 by default).

### Addresses refused by the validators

Private (`10/8`, `172.16/12`, `192.168/16`, `fc00::/7`), loopback, link-local (`169.254/16`, `fe80::/10`),
carrier-grade NAT (`100.64/10`), benchmarking (`198.18/15`), multicast, reserved and documentation ranges
(`192.0.2/24`, `198.51.100/24`, `203.0.113/24`, `2001:db8::/32`).

### Security measures

* Every query uses PDO prepared statements.
* CSRF tokens on all POST forms, session id regenerated on sign-in, `HttpOnly` + `SameSite=Lax` cookies,
  and sign-out requires a one-purpose token (the CSRF token never travels in a URL).
* A pending two-factor step is enforced globally before page code: password/social sign-in alone cannot use
  reviews, ratings, chat, advertisements, account-linking callbacks or any other endpoint that reads
  `current_user()` directly. Only the TOTP page, sign-out/password-recovery pages and stateless bearer-token
  endpoints are exempt from `fd_totp_pending_guard()`.
* The webroot contains no backups, exports or deployment archives; `.htaccess`, `security_shield_check()` and
  the documented nginx rules deny backup suffixes, archives, scripts and `/storage/` or `/tools/` paths.
* Incident rotation notices are targeted and private: `security_notice_20261220` stores a JSON campaign
  (`enabled` plus explicit local `user_ids`) in the database, never in Git. For those accounts only,
  `fd_security_rotation_notice_html()` renders a non-dismissible red alert at the top of every `/account/`
  page with one-click buttons to `/account/password.php` and `/account/ddns.php`; setting `enabled` to
  `false` (or clearing the setting) ends the campaign.
* Sign-in throttling: 8 failures per 15 minutes for the same address *and* account, five times higher for
  an address or an account alone, so an attacker cannot lock a legitimate administrator out.
* The self-service pages (request code + e-mail) are throttled separately per address and code.
* Output escaped with `htmlspecialchars`; administrator edited texts are rendered as literal text.
* Honeypot field plus per-address and per-mailbox request limits; per-zone limits are supported.
* `admin_note` is internal only; the public status page shows `public_note` only.
* A name can never be set to `ACTIVE` without a record, saving a domain and applying a change run in
  transactions, and an approved change is validated again before it is published.
* The installer needs a session token and never rewrites an existing `inc/config.php` from form input.

---

## 2. Public pages: hidden addresses, tab icon and dark mode

The domain list (`domains.php`) shows `A` and `AAAA` records with the middle hidden, so a visitor cannot
copy an address out of the list:

| Type | Shown as |
| --- | --- |
| `A` | `23.****.***.89` (first and last octet) |
| `AAAA` | `2001:db8:****:****:****:****:****:1` (first two groups and the last one) |
| `CNAME`, `TXT` | unchanged, the whole value |

Everything else keeps the complete value: the status page (which needs the request code and the e-mail
address), the manage page, the back office, the export and the console export. Change the format in
`mask_address()` in `inc/functions.php` if you want to hide more or less.

### The tab icon (favicon)

The pages carry no images, but a browser tab needs an icon, and a browser asks for `/favicon.ico` on its
own when the page does not name one (that is the `GET /favicon.ico  404` line in the logs).

`page_header()` (`inc/views.php`) looks for these files in the **site root** and links whatever it finds:

| File | Purpose |
| --- | --- |
| `favicon.svg` | vector icon, best quality, works in Chrome, Firefox and Edge |
| `favicon.ico` | classic 16/32/48 pixels, also used by older browsers |
| `favicon-192.png` | for Android home screens |
| `apple-touch-icon.png` | for iOS home screens |

If none of them is uploaded, a built-in **text icon** (a blue monospace `fd`, as an SVG data URI) is
used, so the tab is never empty and the log stays quiet.

To change the icon, replace those files in the site root - no code change is needed, and no setting is
involved. The package ships a set made from the registry logo (the diagonal `fd` mark in magenta and
black): the white margin was trimmed, the JPEG noise in the background was cleaned up, and the 16/24/32
pixel entries are snapped to the three colours of the logo so the mark stays recognisable in a tab.
`freedns-icons.zip` contains only those files, plus two extras for use on the page itself:

* `logo-512.png` - the mark on white, for a header or a social preview
* `logo-transparent.png` - the same mark without a background, for a dark header

An ordinary `favicon.ico` from any generator works too; uploading `favicon.svg` alone is enough for
modern browsers. Icons are cached hard by browsers: check with a private window or a forced reload.

### WHOIS lookup (`/whois.php`)

One box, two answers:

* A name under one of the registry's own suffixes is answered **from the register**, in WHOIS style:
  domain name, registry domain id, status, creation and update dates, "no expiry (free)", the name-server
  line (there is no delegation), and a resource-record summary whose `A`/`AAAA` values are hidden in the
  middle exactly like in the public list. **No personal data at all** — the applicant name, e-mail,
  organization and country are withheld, and the request code is not published either (it is half of the
  applicant's credential; use the status page with code + e-mail instead).
* Only `ACTIVE` names answer. A pending or rejected application returns "No match", so the page cannot be
  used to discover applications before they are decided.
* Anything else is looked up externally: **RDAP first** (`https://rdap.org/domain/…`, the modern WHOIS over
  HTTPS, redirected to the responsible registry) and, when RDAP has nothing, the classic **port 43** service
  (IANA reference first, then the registry's own server, answer shown as returned).
* External lookups are limited to **20 per visitor address and hour** and cached for **15 minutes**
  (`whois_cache`), so the page cannot be abused as a free WHOIS proxy. Both figures, plus switches for the
  page and for external lookups, live under **Settings → WHOIS page**.
* The page needs no session and sets no cookie; Chinese version at `/zh/whois.php`.

### Rate limiting (anti-flood)

**Administration → Rate limits** switches on a coarse protection against floods and scrapers: the visitor
address of every request is counted in a sliding window, and an address that goes over the limit is shown a
**429 "Access restricted" page** (contact address and remaining time included) instead of the site.

| Setting | Default | Meaning |
| --- | --- | --- |
| switch | off | nothing is counted until it is turned on |
| limit / window | 60 requests / 60 seconds | a normal visitor uses a handful per minute |
| first block | 10 minutes | then 1 hour, then 24 hours for repeat offenders (escalation can be switched off) |
| whitelist | empty | one address or network (CIDR) per line; a signed-in administrator is exempt anyway |

* **Behind Cloudflare the visitor address must be trusted first**: the page refuses to switch the protection
  on while *Trust reverse-proxy headers* is off, and offers the switch, because otherwise every visitor would
  share Cloudflare's address and one block would lock everybody out. With the switch on, the application
  reads `CF-Connecting-IP` / `X-Forwarded-For` / `X-Real-IP` **only when `REMOTE_ADDR` is inside Cloudflare's
  official edge ranges** (`fd_proxy_headers_trusted()` / `fd_ip_in_cidr()`); the chosen value must also be a
  valid IP. A direct connection to the origin from any other address is therefore always judged by its real
  socket address, even if it sends forged forwarding headers. For defence in depth, configure nginx
  `set_real_ip_from` with the same Cloudflare ranges (`cloudflare.com/ips-v4` and `/ips-v6`) and
  `real_ip_header CF-Connecting-IP`, or accept origin connections only from Cloudflare.
* Not counted: static files (favicon, images, css), the cron entry point, and the whole back office — the
  operator must never lock himself out, and the back office has its own hidden entry and sign-in throttling.
* A blocked visitor gets `429` with `Retry-After`; the page is bilingual and shows the registry contact
  address, so "contact the administrator" is actionable.
* The page lists every tracked address (requests, window, block, strikes, last seen) with an **Unblock**
  button, a form to block an address by hand, and a *Clear all counters* button. Blocks and releases go to
  the audit log (`flood_block`, `flood_unblock`, `flood_clear`) and the last entries are shown on the page.
* Counters nobody touched for two days are pruned automatically.

### Chat group on the home page

*Settings → Chat group* holds one address, shown on the home page as its own section
(`https://t.me/freednsmy` by default). **Empty the field to hide the section** — nothing else changes.

The wording comes from the language files (`index.group_heading`, `index.group_text`), so the English and
the Chinese page each use their own sentence; the address is printed as a plain link with `rel="noopener"`,
which fits the text-only pages. Nothing else links to it.

### Dark mode

The public pages **and** the user console can be shown dark. The back office always stays light - it has
no switch at all.

* Two switches, one in the top line next to the language switch and one in the footer:
  `Theme: Light · Dark · System`.
* The choice is an ordinary link (`?theme=dark`), handled in `inc/bootstrap.php` before any output,
  stored in the cookie `fdtheme` for a year, and the visitor lands back on the same page with the rest
  of the query string intact. `System` clears the cookie again.
* Without a choice the page carries `class="theme-auto"` and the CSS media query
  `prefers-color-scheme: dark` decides, so a visitor whose system is dark gets dark pages at once.
* Both palettes are two arrays at the top of `page_css()` (`inc/views.php`); they are emitted as CSS
  custom properties - once for `:root` (light), once for `.theme-dark`, once inside the media query for
  `.theme-auto`. Changing a colour means changing one entry.
* `color-scheme: light|dark` is part of each palette, so the browser's own widgets (checkboxes,
  selects, scrollbars, form controls) follow the theme without extra CSS.
* `<html class="theme-…">` is emitted outside the back office only, and the informational pages still
  set no cookie unless the visitor actually uses the switch.

### Interfaces

Four interfaces are offered:

* **Modern UI** (`?ui=vc`) — the default for modern browsers; the console and back office use it too.
* **UI 2.0** (`?ui=modern2`) — the restored card interface: a full-width top bar, a home-page hero and an
  optional console sidebar (`assets/theme-modern2.css`). Selectable, never auto-picked.
* **Classic** (`?ui=classic`) — the original monospace layout, also the safe choice for old engines.
* **极简UI / Minimal UI** (`/minimal/`, or `?ui=minimal`) — the restored EU.org-style minimal pages:
  a white page with no site chrome and no scripts, e-mail/password sign-in and a plain domain list.

Modern UI, UI 2.0 and Classic are skins: the choice is stored per session and per browser and switched
from a footer link or the console Interface page. UI 2.0 came back as a normal one-click choice; Modern UI
remains the default for modern browsers, so existing visitors see no change unless they pick it. Minimal UI is a standalone entry — it is never picked
automatically, is opened explicitly from a footer link, the Interface page or `?ui=minimal`, and its own
footer links back to the standard interface. It lives in `minimal/` with the shared frame in
`inc/minimal.php`; old `/euorg/` URLs and the old `?ui=plain` / `?ui=euorg` links redirect there.
New names and record changes use the current console forms and record manager, so validation, quotas,
review and instant publishing stay in one place. (The withdrawn plain-text and Yunamo skins are not restored.)

---

### Closing Manage Records with a notice

**Settings → Manage Records page** can close `manage.php` for visitors who are **not signed in**. Those see
only the *Important notice* text you write (English and Chinese, the Chinese one falling back to English when
left empty), the sentence "this page is closed at the moment", and links to sign in, register or look the
state up.

* A **signed-in console account is unaffected**: request code plus e-mail keep working exactly as before.
* The check runs **before** any submission is processed, so a closed page cannot change records even if
  somebody crafts the POST by hand.
* The sign-in link remembers where the visitor wanted to go (`after_user_login`), so they land back on the
  manage page after signing in.
* The notice is shown **on that page only** and also while the page is open, so it doubles as a general
  "important notice" line. `status.php` and `request.php` are not touched by this switch.
* Different from the older *Self-service* switch, which turns applicant self-service off altogether; the two
  can be combined.

## 3. Mail

The registry writes to the applicant when a request is decided (approve / reject / suspend) and when a
record change is reviewed, and it can write to you about every new request or change. Mail is configured
under **Administration → Mail**; the switch *“E-mail the applicant when a request is decided…”* is on by
default.

| Setting | Meaning |
| --- | --- |
| transport | `Automatic` (SMTP when a server is set, otherwise `mail()`), `SMTP only`, `PHP mail() only` |
| SMTP host / port / encryption | for example `smtp.exmail.qq.com`, `465`, `SSL` (implicit TLS); STARTTLS on 587 |
| mailbox + password | the account mail is sent with; most providers need a *client password* / authorisation code |
| timeout | 15 seconds by default |
| skip TLS verification | only for a server with an outdated CA bundle |
| sender address (From) | empty = the SMTP mailbox, or `no-reply@<first zone>` |
| notify this address | gets a message about every new request and every new record change (empty = off) |
| applicant notifications | whether decision mails are sent at all |

**Send a test message** at the bottom of the page reports either *accepted by the mail server* or the
exact reason (connect failure, authentication failure, refused sender) together with the SMTP
conversation, so a wrong password or a blocked port is visible immediately. Failed messages are also
written to the audit log as `mail_failed`.

Notes:

* The SMTP client is a few hundred lines of plain PHP (`inc/mail.php`) using `stream_socket_client`:
  no Composer, no PHPMailer, no mail service needed on the server.
* Messages are `text/plain; charset=UTF-8` with base64 bodies; non-ASCII subjects (the Chinese ones) are
  MIME encoded (RFC 2047), so they arrive readable.
* The password is stored in the `settings` table of the database, like the other registry settings — keep
  database backups and the back office protected. An empty password field in the form means “keep the
  stored one”.
* Many providers only accept a sender that belongs to the authenticated mailbox, and some require SPF/DKIM
  for the domain; if a message is refused, the audit log and the test page say which address was rejected.
* Outgoing ports 465/587 must be open (server firewall and provider firewall).
* If you prefer `mail()`, install a mail service (or `msmtp`) on the server and keep that transport; the
  code path is unchanged.

---

## 4. The user console (`/account/`)

Registrants can open an account with **user name + e-mail + password** and manage everything they hold from
one page. The old "request code + e-mail" channel keeps working; the console is a convenience, not a
requirement.

* **Registration** (`account/register.php`): user name (3–32 characters, letters/digits/`_`/`-`, starting
  with a letter, case-insensitively unique, reserved words such as `admin`, `root`, `www` refused),
  a unique e-mail address, a password of at least 8 characters, and the policy box. The account starts as
  `pending` and a confirmation link (valid three days) is mailed; only afterwards sign-in works.
* **Sign-in** (`account/login.php`) with user name *or* e-mail address, throttled per address+account; a
  pending account offers "send the confirmation mail again".
* **Console** (`account/index.php`): every name requested with that e-mail address — status, record count,
  queued record change, a link to the record editor, plus the request/status/manage pages.
* **Record editor** (`account/manage.php`): the same rules as the old manage page — a pending request is
  edited at once, an active name queues the change for review; the change can be withdrawn.
* **Details** (`account/profile.php`): change the user name, the password, or the e-mail address (the new
  address must be confirmed; the page warns that the console follows the new address) and delete the
  account — every domain it holds (including pending ones) is deleted together with its records.
* **Password reset** (`account/forgot.php`, `account/reset.php`): a link valid two hours; the request
  answer never reveals whether an address is registered.
* **Export** (`account/export.php`): all own names and records as CSV.
* Chinese versions live under `/zh/account/`.

### Managing the accounts

**Administration → Users** lists every account with its status, the number of names it holds and the last
sign-in, filterable by status and searchable by user name or e-mail address. Opening one shows:

* **The account**: user name, e-mail, status (PENDING / ACTIVE / SUSPENDED) and the language of its mails.
  Saving an account as ACTIVE also clears a pending confirmation, so an operator can unblock somebody whose
  confirmation mail never arrived. Changing the e-mail address moves the console to the new address, sends a
  confirmation mail, and warns that names requested with the old address stay registered.
* **Password**: type a new one, or press *Generate a random password* — the generated password is shown once
  in the message after the redirect.
* **Mails**: send the confirmation mail again, or a password reset link (the operator's reset is not subject
  to the applicant-side throttling).
* **Names of this account**: every name whose e-mail matches, with a link into the record editor.
* **Danger zone**: suspend, reactivate, delete (deleting the account also deletes all of its domains —
  including pending ones — and their records; provider-side cleanup is attempted, failures are audited).

The list offers the same actions for several accounts at once (tick the boxes, then *Suspend*, *Activate* or
*Delete* — deleting asks for a confirmation box). Every action is written to the audit log
(`user_updated`, `user_suspended`, `user_deleted`, `user_password_set`, …).

---

### Signing in with GitHub (optional)

The console can offer **Sign in with GitHub** next to the e-mail/password form. The back office never uses
it: it keeps its own accounts, its hidden entry and its pass phrase.

Setting it up:

1. At GitHub: *Settings → Developer settings → OAuth Apps → New OAuth App*. Homepage URL is the site root,
   **Authorization callback URL** is `https://<your domain>/account/github.php` (the exact value is printed
   on the settings page). Leave **Enable Device Flow** and **Allow wildcard matching** unticked - the first
   is for clients without a browser and the second would let the authorization code be delivered to any
   subdomain of your domain, which is exactly what a registry handing out subdomains must avoid. The
   callback stays the **canonical** address even for `/zh/` visitors, because GitHub compares it byte for
   byte.
2. Copy the **Client ID**, generate a **Client secret**, paste both under *Settings → GitHub sign-in* and
   switch the option on. Only `read:user user:email` is requested, so nothing in the visitor's repositories
   is ever touched.

What happens on the way back from GitHub:

| Situation | Behaviour |
| --- | --- |
| The visitor is signed in | the GitHub account is **linked** to that account |
| The GitHub id is already linked | that account is signed in |
| The id is new, but GitHub reports a **verified** address matching an account | the account is linked and signed in (a verified address is proof on both sides) |
| Nothing matches, sign-up allowed | a new account is created: user name from the GitHub login (suffixed when taken), e-mail as reported, status ACTIVE, no local password |
| Nothing matches, sign-up switched off | a friendly message asking to register with an e-mail address |

Details that matter:

* The access token is used once to read the profile and is then **dropped**; only the numeric GitHub id,
  the login name and the date are stored. No token, no repository access, no avatar (the site stays plain
  text).
* An account created through GitHub carries `has_password = 0`: the profile asks for no current password and
  offers to set one. **The GitHub link can only be removed after a password exists**, otherwise the account
  could never be opened again.
* Only `verified` addresses of the GitHub account are considered, so an unconfirmed address never unlocks an
  account.
* `state` is a random value kept in the session (15 minutes) and compared with `hash_equals`, so a forged
  callback cannot attach somebody else's GitHub account.
* Suspended accounts stay refused, and every step is written to the audit log (`github_signup`,
  `github_linked`, `github_unlinked`, `github_signed_in`, `github_failed`).
* The operator sees the link state on *Users* (single account) and can remove the link there for support
  cases.

## 5. Hidden back office

There is **no link** to `/admin/` anywhere on the public pages. The back office is reached by typing its
secret address, and only then the pass phrase, and only then the sign-in form:

```
https://freedns.my/admin/login.php?k=<secret slug>     -> pass-phrase form
                                                       -> administrator sign-in
```

* Configured under **Administration → Settings → Admin entry**: switch, secret parameter (or press
  *Generate a secret address*), pass phrase (stored as a bcrypt hash).
* Without the right secret parameter every address under `/admin/` answers **404**, so the back office
  does not reveal that it exists; a wrong pass phrase is throttled and written to the audit log
  (`admin_gate_failed`).
* Signing out closes the entry again, so the next visit needs the secret address.
* Switched **off by default**: an existing installation never locks itself out during an upgrade.
  Recovering from a lost secret address or pass phrase: set `admin_gate_enabled` to `0` (or delete that
  row) in the `settings` table with phpMyAdmin — the back office answers normally again.
* `selftest.php` shows the current entry address while you are signed in.
* The pass is remembered in the session cookie (seven days), so the browser must accept cookies for
  this site. A browser that blocks them asks for the pass phrase on every page.

---

### Roles: owner and reviewer

Administrator accounts come in two kinds (`admins.is_owner`, plus `admins.zones`):

| | owner | reviewer |
| --- | --- | --- |
| Suffixes | every suffix | only the ones ticked for the account (`zones`) |
| New requests | approve / reject anywhere | approve / reject **inside its suffixes** |
| Record changes | approve / reject anywhere | approve / reject **inside its suffixes** |
| Names | read, edit records, suspend, delete | read, suspend, delete (records are **read only**) |
| Settings, announcement, policy, suffixes, reserved names, mail, Cloudflare, rate limits, users, administrators, audit log, export, self test | yes | **no** - hidden from the navigation and answered with `403` |

* Assigning is done under **Administrators**: tick the suffixes for a reviewer, or press *Make owner* for
  full access. The **last owner account cannot be demoted or deleted**, so the installation can never lose
  its owner.
* A reviewer without a single suffix sees an empty queue and a hint to ask the owner; nothing leaks.
* Out-of-scope names are refused with `403` on the direct URL (`edit.php`, `change.php`, a bulk decision),
  so a crafted POST is refused exactly like the form would be. A bulk action tells the reviewer which names
  were skipped and why.
* The dashboard, the domain list and the change list are all filtered to the reviewer's suffixes, and the
  reviewer's dashboard shows which suffixes it holds.
* Every decision is written to the audit log with the reviewer's user name, so it is always visible who
  decided a request.
* Reviewers use the same sign-in page and the same hidden entry with its pass phrase.

### One entry key per account

Beside the master entry above, every account can get **its own key** (owner only, under *Administrators*):
its own secret address parameter and its own pass phrase. The master entry stays exactly as it is.

* The owner presses **Create an own entry address** for a reviewer, sets a pass phrase and hands the full
  URL over (`https://…/admin/login.php?k=<their slug>`). *Replace the address* and *Remove the own entry*
  are next to it, and the pass phrase can be changed at any time.
* Going through that address asks for **that account's** pass phrase - never the master one - and if no pass
  phrase is stored, the secret address alone opens the sign-in form.
* The entry signs in **that account only**: the sign-in form is pre-filled with its user name (read only)
  and a POST with another user name is refused. A reviewer therefore cannot work on the owner's account
  even if he learns the owner's user name, and a leaked reviewer key does not reveal the master entry.
* The account never sees its own slug in the console, and cannot read or change it - only the owner can.
* Wrong or missing `?k=` still answers **404** like any missing file, and the hidden entry stays hidden.
* The pass phrase form is deliberately generic ("Enter the pass phrase for this entry"): the account name
  only appears *after* the correct pass phrase, on the sign-in form.
* Every attempt is throttled per address and written to the audit log
  (`admin_gate_opened`, `admin_gate_failed`) with the account the entry belongs to.
* Per-account keys need `admins.gate_slug` / `admins.gate_pass` (`upgrade-entries.sql`); without those
  columns the page says so and only the master entry works.

### Blocklist

**Back office → Blocklist** (`admin/blocklist.php`, `inc/blocklist.php`) keeps three kinds of entries in
the same list:

* `email` — the address may still register, but the console answers 403 ("not in our service area")
  and the attempt is recorded in `blocklist_events`.
* `ip` — that address gets a 403 on the public site; the back office stays reachable.
* `country` — a two-letter country code reported by Cloudflare (`CF-IPCountry`) gets a 403 on both the
  public site and the console. It is only honoured when `trust_proxy` is enabled and the request carries
  Cloudflare's `CF-Ray` marker; `XX` / `T1` unknown codes are ignored. CIDR is not used for this kind.

Entries can be added, disabled/enabled and removed on the page; each hit updates `hits`/`last_hit_at` and
appends a `blocklist_events` row. The back office is always exempt, and a suspended holder can still read
the console and sign out. The guarded emergency entrance below is also exempt. Existing installations need
`upgrade-blocklist-maintenance.sql` before adding a country entry (fresh copies already have the extended
enum); the previous e-mail and IP entries are unchanged.

### Emergency administrator access

`/emergency-access.php` is an owner-configured recovery path for when the normal admin entry, sign-in or
second factor cannot be used. It is **off by default**, has **no built-in credential**, is not linked
anywhere, answers 404 unless armed and accessed from an allowed address, and is documented here on
purpose. It signs the selected owner into the normal back office; every existing permission and audit rule
still applies.

Arm it from the server (CLI only):

```
php tools-emergency-access.php enable --ips="203.0.113.7,2001:db8::/32" --minutes=30 [--admin=admin] [--reusable]
php tools-emergency-access.php status
php tools-emergency-access.php disable
```

`enable` prints the access URL, a random access key (shown once; only its bcrypt hash is stored), a fresh
authenticator secret/`otpauth://` URI and the expiry. Add the authenticator to your app, then open the URL
and enter the **access key + current 6-digit code**. The default is **single-use** (the credential is
disarmed after a successful sign-in) and expires after `--minutes` (default 30, maximum 1440). Pass
`--reusable` only if you need several sign-ins before expiry. `--admin` defaults to the first owner
account and must be an owner (`admins.is_owner = 1`).

Controls:

* required IP/CIDR allowlist (`--ips`), hashed access key, independent TOTP second factor;
* CSRF token, `no-store`/`noindex`/`no-referrer` headers, unlinked page;
* failed attempts are throttled through `login_attempts` (8 in 15 minutes per address/attempt key);
* `emergency_access_issued` / `emergency_access_denied` / `emergency_login` /
  `emergency_access_disabled` audit entries; no secret is written to the audit log;
* after success the owner's normal admin TOTP step is marked as passed (the emergency TOTP is independent),
  the admin entry gate is opened, and the session is regenerated;
* the page stays reachable during holding mode, a flood block and the public blocklist because it has
  its own credential gate; the back office itself remains exempt.

The entrance relies on the existing `settings`, `login_attempts`, `audit_log` and `admins` tables; there
is no schema migration. `disable` clears the credential material. `enable` replaces any previous
credential with a fresh one. Review the audit entries, rotate the owner password and `disable` or re-arm
with a new key after an emergency sign-in.

## 6. How the review queue works

1. The registrant opens **Manage records**, identifies himself with the request code and the e-mail address
   of the request, and edits the complete record set of the name.
2. While the request is still `PENDING` the records are saved immediately: nothing is published yet, so a
   mistyped record never has to go through the queue. An approved change row is written so the operator can
   see what was changed and when.
3. Once the name is `ACTIVE`, a submitted change is stored as a *change request* (JSON snapshot) and shows
   up in the back office under **Changes** (and on the dashboard).
4. The operator opens it, sees the difference against the live records (`added` / `removed` / `unchanged`)
   and approves or rejects it, optionally with a note for the applicant. The proposed set is validated once
   more before it is applied.
5. Approving replaces the live records of that name in one transaction and mails the applicant; rejecting
   leaves the live records untouched. The registrant can withdraw a queued change himself.

Only one change per name can be pending at a time — enforced by a unique key on a generated column in
`change_requests`, plus a row lock while a proposal is written.

---

### Registration quota per e-mail address

*Settings → Registration quota* limits how many names **one e-mail address** may hold **in total, across all
suffixes**. It is off by default.

* Names that are still held count: `pending`, `active` and `suspended`. A **rejected or deleted** name frees
  a place again, so a decided-against request does not block the applicant.
* The per-suffix limit under *Behaviour* stays in force as well — both have to allow a request. The
  application form tells the applicant which of the two refused it.
* The check happens on the request form, so the console's "request another name" link is covered too.

**Accounts and grandfathering.** The allowance is looked up by e-mail address, so an applicant does not need
an account. When an account exists, its own setting wins:

| Account setting (Users → single account → Registration quota) | Effect |
| --- | --- |
| *Use the default* | the global number from the settings page |
| *Unlimited* | no limit at all |
| *Own number* | that number, whatever the default says |

Because the quota is a new restriction, the settings page has the migration step **"Give every account that
exists now an unlimited quota"**: press it once *before* switching the quota on and every account that
already exists keeps registering as before (`quota_grandfather_at` records when that happened). Accounts
created afterwards — including accounts created through GitHub — are limited like everybody else, and any
single account can be moved between the three states at any time. The button only ever raises an allowance,
and every change is written to the audit log (`quota_changed`, `quota_grandfathered`).

**NodeLoc first-registration accounts.** Accounts first created through the NodeLoc sign-in flow (not
accounts that linked NodeLoc later) receive permanent `nl0.net` names, and those names do not count toward
this e-mail quota. The durable marker `users.nodeloc_first_signup` is written at account creation and
survives a later NodeLoc unlink; `upgrade-nodeloc-permanent.sql` backfills existing accounts from the
`user_created_nodeloc` audit entries and makes their current `nl0.net` names permanent. This exception is
limited to that account class and suffix; every other account and every other suffix keeps the normal quota
and renewal rules. The legacy-policy migration also leaves these permanent `nl0.net` rows untouched.

### Star the repository, get an extra allowance

The console can offer **one extra registration allowance per account** in exchange for a GitHub star
(*Settings → GitHub star bonus*). The advertisement lives on GitHub; no source code has to be published.

**On GitHub (once):**

1. Create a repository — **it has to be public**, because nobody can star a private one. That is not the
   same as open source: put a **README** in it (what the registry is, who it is for, the link to
   `https://<your domain>/`, the group link) and **no license file**, which leaves the default "all rights
   reserved" in place. No source code is needed at all.
2. Fill in the repository *Description*, the *Website* field (`https://<your domain>/`) and a few *Topics* -
   that is the advertisement, and it shows up in search.
3. Optionally create a token for reading the list: a classic token with **no scopes**, or a fine-grained
   token with *Public Repositories (read-only)*. Without one, GitHub allows only **60 anonymous requests an
   hour for the whole server**.

**On the settings page:** paste `owner/name`, the number of extra names (default 1), the token and the cache
minutes, then press **Check the repository now** - it fetches the stargazer list and reports how many stars
it saw, which is exactly the check the console runs.

**How a visitor claims it**

1. The account has to be **linked to GitHub** first (profile page); the bonus is granted to the GitHub
   account that actually starred the repository, so nobody can claim somebody else's star.
2. The console shows a *Star the repository* section with the link and a button; pressing it fetches the
   (cached) stargazer list and looks for the account's GitHub id.
3. On a match the allowance is raised: `users.quota_bonus` grows by N, `star_bonus_at` and
   `star_bonus_repo` record when and for what, and the audit log gets a `star_bonus_awarded` entry.

Notes:

* **One bonus per account**, and taking the star back later does not remove it (the operator can still clear
  `quota_bonus` by hand in the database).
* The bonus is added on top of whatever allowance applies (global default, own number) - it never replaces it.
* The stargazer list is cached for ten minutes by default, and only the first 4.000 stargazers are read; the
  console says so when the list was cut short.
* GitHub has no "did this user star it" endpoint - the list comparison is the only way, which is why the
  GitHub link is required.

## 7. Multiple zones

A zone is a suffix names are handed out under, for example `freedns.my` or `asia.ci`. Zones are managed
under **Administration → Zones**:

| Setting | Meaning |
| --- | --- |
| zone name | the suffix itself, lower case, e.g. `asia.ci` |
| title / title_zh | shown next to the zone (English / Chinese) |
| description / description_zh | plain text shown on the request form and the home page |
| open | whether the request form accepts names in this zone |
| allow sub-names | whether registrants may add `www.name.zone` records |
| per-mailbox limit | how many names one e-mail address may hold in this zone (0 = global limit) |
| sort order | order on the request form (lower first) |

The request form shows a selector when more than one zone is configured; with a single zone it is shown as
fixed text. Each zone is a separate DNS zone, so the export is per zone. Renaming a zone moves its names
with it (and is refused when that would create a collision).

Adding a zone here does **not** create the DNS zone: host it (aaPanel DNS, Cloudflare, BIND, PowerDNS, …)
and paste the exported records there.

### Reserved names

A name with a reserved entry cannot be registered through the ordinary form. The applicant has to tick
<em>“This is a reserved name”</em> on the request form; only then is the name accepted, a description
(section 5) becomes mandatory, and a **single-character** name is allowed. Ticking the option for a name
that is *not* on the list is refused, so the option cannot be used to skip the ordinary rules.

* Managed under **Administration → Reserved**, per zone: paste one name per line (a full
  `name.zone` is accepted and shortened), or remove entries with a tick.
* The list is **not** published; the form only says that the name is reserved and how to ask for it.
* Requests that came in this way carry a `reserved` marker: they show up in the domain list and on the
  record page, and the notification mail marks them (`Reserved name : YES`).
* The review flow is unchanged — a reserved request is still approved or rejected by hand.
* The built-in protection list (`www`, `ns1`, `postmaster`, …) still refuses those names; putting one of
  them on the reserved list does not release it, and the table marks such rows.

---

### Moving a name: DNSHE transfer ticket or PUSH

There are two ways to move a name (console → *Transfers*):

**1. Transfer out to DNSHE (ticket).** A name under a **DNSHE** suffix cannot be deleted at DNSHE, so it
changes hands through a transfer. Only active DNSHE-suffix names registered for **more than 30 days**
can apply. The holder applies in the console, the owner answers in the back office (**Tickets**):

1. console: pick one of your names, name the recipient (name + e-mail) and the reason → a ticket is opened
   and the registry is notified by mail;
2. back office: reply in the thread (mailed to the holder) — or reject with a reason;
3. to approve, **open the transfer in the DNSHE panel**, copy the code it gives you and paste it into the
   ticket: the registry relays it to the recipient and starts a **72 hour** clock (both sides get mail);
4. the recipient redeems the code at DNSHE, signs in here **with the account whose e-mail the ticket names**
   and presses *I accepted it at DNSHE*: ownership moves (registrant name and e-mail become the recipient's,
   so the name appears in that console). The owner can also mark it completed, or close it as expired.
5. nobody accepts within 72 hours → the ticket expires on its own and the name stays where it was.

While a ticket is `open` or `approved` the **records of that name are locked** (both the console editor and
the request-code page refuse changes), and a second transfer cannot be started. Admin record editing stays
open, so the operator can always repair something. Everything is logged (`transfer_opened`,
`transfer_approved`, `transfer_completed`, `transfer_expired`, …) and the whole thread is kept in
`transfer_messages`.

**2. PUSH to another FreeDNS account (immediate).** Any active name can be PUSHed to another existing
FreeDNS account (username or registered e-mail), with no 30-day or suffix restriction. The console form
changes the registrant name and e-mail on the domain row immediately; the record set, NS delegation,
provider subdomain and expiry date stay unchanged, and no ticket, DNSHE call or mail is involved. A name
with a running transfer ticket or a pending record change cannot be PUSHed. PUSH is irreversible and is
logged as `domain_pushed`.

## 8. Publishing the records

The registry answers for the zones itself, so an approved name needs its records in the matching zone:

```
$TTL 3600
$ORIGIN freedns.my.

; myname.freedns.my
myname                   IN A      203.0.113.10
myname                   IN AAAA   2001:db8::1
www.myname               IN CNAME  example.net.
```

* `admin/export.php?zone=<zone>&format=zone` produces exactly that text (all record types, sub-names
  included); paste it into the zone file and reload.
* `format=csv` gives the registry data with the records of every active name;
  `format=json` is meant for a cron job that writes the records into your DNS server after each approval.
* Only `ACTIVE` names are exported, so the file can be published safely.

An apex `CNAME` means the name has no `A`/`AAAA`/`TXT` record of its own — that is a DNS rule, and the forms
enforce it.

### Automatic publishing through Cloudflare (optional)

The review stays manual; only the publishing step can be automated. Configure it under
**Administration → DNS**:

1. Create an API token in Cloudflare (*My Profile → API Tokens → Create Token*) with the permission
   **Zone → DNS → Edit**, limited to the zones you hand out names under. Nothing else is needed.
2. Paste the token, press **Verify the token** and **List the zones of this token** — the page shows the id
   of every zone.
3. Paste each id into the **Zone bindings** table and switch *Publish approved names automatically* on.

**Suffixes in different Cloudflare accounts.** A token belongs to one account, and its *Zone Resources*
can only list zones of that account, so one token cannot cover zones that live in different accounts.
Each suffix therefore has **its own token** (`zones.cf_token`), and the general token on the DNS page is
only the fallback for suffixes that have none:

* One row per suffix in the *Zone bindings and tokens* table: the zone id, the token of that suffix
  (empty field = keep the stored one, *clear* removes it), and the number of names.
* **Test the token of &lt;suffix&gt;** verifies that token and lists the zones it can see — the quickest way
  to find the right zone id, and the way to notice that you pasted a token of the wrong account.
* A suffix with a zone id but no token of its own falls back to the general token; a suffix without any
  token is not published automatically and keeps being exported by hand.

After that, approving a request, approving a record change, or saving records in the record editor calls
the API: new records are created first, obsolete ones are deleted afterwards, so a name is never left
without records. Suspending, deleting or rejecting a name removes exactly the records the registry
pushed — every pushed record is remembered in `dns_records` with the id Cloudflare returned, so anything
you added in the dashboard by hand is never touched. Renaming a name moves its records with it.

| Setting | Meaning |
| --- | --- |
| failure policy *strict* (default) | a failed API call aborts the approval and nothing is written locally, so the registry and the zone stay in step |
| failure policy *warn* | the approval goes through, the failure is logged (`cf_sync_failed`) and repaired later |
| cron key | `admin/dns-cron.php?key=…` republishes every active name; call it from an aaPanel cron job |

Buttons on the DNS page: **Sync everything now** (full reconciliation, also repairs manual changes in the
dashboard) and, per name, **Sync now** / **Remove from Cloudflare**. The page ends with the recent `cf_*`
audit entries, so a failure is visible without digging in the log.

### Pending registrations: opt-in automatic retry

A registration whose first publish fails temporarily stays **PENDING** and carries the internal note
`publish pending: …`. The DNS page has a **Pending registrations** box with an **Enable automatic retry**
button (OFF by default; the button flips to **Disable automatic retry** when on) and a **Retry pending now**
button for an immediate manual pass.

When the switch is on, the existing `admin/dns-cron.php` job retries only those `publish pending:` rows
through the same `instant_publish()` path (same lock and state checks): after a 10-minute cooldown, up to
5 attempts per domain, 5 rows per pass. Successful rows become active; failed rows stay pending with a fresh
note. Ordinary pending applications and rows marked `[instant:unconfirmed]` (which need operator
reconciliation) are never auto-retried. Attempts are audited as `pending_retry_attempt` /
`pending_retry_result`; the manual button bypasses the switch, cooldown and attempt cap for that pass. No
schema migration is needed.

The orange cloud is the applicant's choice: the request form (and the admin record editor) carry a
*Publish through the Cloudflare proxy* switch. TXT records are never proxied — Cloudflare does not support
it — and with the switch off everything is DNS only, which is what a registry normally wants. Applicants
change their mind only through the registry (the switch is not part of the change queue).

#### Is the name still free?

With *Check every request against Cloudflare before accepting it* on (the default), the request form asks
the zone whether the name is already answered for:

* A name the zone already holds records for is **refused**, and the message lists them (type and value), so
  the applicant can pick another name instead of waiting for a rejection.
* A suffix **without** a zone id or token is not checked at all — it counts as free, and the request goes
  through as before.
* When Cloudflare cannot be reached the request is refused as well ("could not be checked, try again in a
  few minutes"), so the registry never accepts a name it could not verify. Both cases are written to the
  audit log (`cf_precheck_conflict`, `cf_precheck_failed`) and show up in the DNS page's activity list.
* The form also carries a **Check the DNS records first** button (plain PHP, no JavaScript): it asks the
  same question and shows the answer without submitting anything.
* The check happens again when the operator approves, because the publish step itself refuses a conflict —
  so a name that was taken in the meantime is caught at both ends.

### Why no name-server delegation yet

Delegating `name.freedns.my` with `NS` records requires the suffix to be in the **Public Suffix List**,
otherwise browsers, certificate authorities and resolvers do not treat the sub-domain as its own public
suffix. Until then the registry serves the records itself, which also means record types outside the four
listed above (`MX`, `SRV`, …) cannot be set by the registrant; the policy text tells applicants to ask the
registry by mail in that case.

---

### The market place (selling domains bought elsewhere)

Console accounts may offer a **registrable domain they own elsewhere** — names of this registry are refused,
because those are handed out here. *Settings → `market_enabled`* switches the whole thing off.

* **Fields**: domain, registration date, expiry date, registrar, transfer price, asking price, currency
  (USD/CNY/EUR), a negotiable flag, a description and a **contact address** (defaults to the account
  address).
* **Review**: every new or renamed offer is `pending` until an owner approves it in **Market** (back office);
  rejecting mails the seller the reason. The operator can **pin** an offer to the top of the public list,
  take one down, and sees the recent purchase requests.
* **Public page** (`/market.php`, `/zh/market.php`): pinned first, then newest, with search, suffix and
  maximum-price filters. The contact address is never shown there.
* **Buying**: the list is public, but **applying needs an account**; the buyer leaves a name, an address and
  a message, and then **both sides get each other's address by mail** and continue directly. Every request
  is also listed in the seller's console (and in the back office).
* **Seller side** (`/account/market.php`): create, edit, **mark sold**, withdraw, and see the requests.
* **Disclaimer**: the registry is **not part of the deal** — it does not hold the domain, does not take the
  money, does not verify ownership and offers no escrow. That text sits **at the top of every market page**
  *and* at the top of **every market mail**, so nobody can claim they did not see it. It appears only on the
  market pages, not site-wide.
* Records: `market_listings` (status `pending`/`active`/`rejected`/`sold`/`withdrawn`, `pinned`, `views`),
  `market_enquiries`. Audit entries: `market_submitted`, `market_approved`, `market_rejected`, `market_pinned`,
  `market_sold`, `market_withdrawn`, `market_removed`, `market_enquiry`.

### Own name servers (delegation, per suffix)

A holder can point a name at **his own name servers** (Cloudflare's, for instance) — but only for suffixes
whose upstream platform allows it, which in practice means suffixes that are in the **Public Suffix List**.
The suffixes this registry hands out itself are not, so the option is switched on **per suffix** under
*Administration → Name servers*.

* The console shows a *My own name servers* page listing the account's names under such suffixes. The holder
  enters **2 to 4 external name servers** (for example Cloudflare's). Name servers must live outside the
  name itself; **glue records are not supported** (an in-name name server is refused with that explanation).
* Saving is **immediate, without a review**: the registry publishes the NS records upstream and
  **takes its own A/AAAA/CNAME/TXT records down** — from that moment the name is answered by the holder's DNS
  service, which is what delegation means.
* While delegated, the record editor (both the console and the request-code page) refuses changes
  (`ns.read_only`), and the name is marked as delegated in the console.
* *Answer through this registry again* removes the NS records upstream; **the records have to be
  entered again**, because they were taken down when the delegation started.
* Validation: valid host names, at least two, at most four, never this registry's own name servers, no
  name servers inside the delegated name, no duplicates. Failures follow the same strict/warn policy as
  every other push: nothing local changes when the upstream call fails.
* Audit: `ns_delegated`, `ns_delegation_removed`.

### Record types

`A`, `AAAA`, `CNAME`, `TXT`, `MX` ("10 mail.example.com"), `SRV` ("10 5 443 target.example.com"), `CAA`
(`0 issue "letsencrypt.org"`) and `PTR` are offered, and a sub-name may be a **wildcard** (`*` or
`*.label`). MX and CAA are also accepted with the initial request, so a name can receive mail from the
first minute. Validation covers the priority/weight/port ranges, the issuer of a CAA record, `iodef`
addresses and the mail-server or target host names; CNAME stays limited to a single record per name.
Publishing is unchanged - the values are handed to the same provider layer, which supports all of them.

Two values are stored **per record** since v69/v70: its **TTL** (60 to 86400 seconds, clamped when written,
otherwise the `default_ttl` setting) and, for `A`/`AAAA`/`CNAME`, whether it is **proxied**. Both reach the
provider (`cf_record_payload` takes a TTL and a proxy flag per record, DNSHE takes the TTL; `cf_records_of`
carries the two from the stored row into the payload). The `records.type` column is an `ENUM`, so
`upgrade-recordtypes.sql` widens it for the newer types (with `NS` for later) and adds `records.proxied`;
the self test offers both as one-click repairs. The graphical editor still uses the domain default - set a
per-record TTL or proxy through the back office page **Bulk records**, which speaks
`name type value [ttl] [proxied|direct]` in both directions.

### The user API

A console account creates a token under *API tokens* (`/account/api.php`); the token is shown once and only
its SHA-256 hash is stored. It is sent as `Authorization: Bearer <token>` (or `?token=` / `X-API-Key` for
simple clients) and reaches **only that account's names**:

```
GET  api.php?action=domains
GET  api.php?action=records&domain=myname.us.ci
POST api.php?action=domain.create&name=newhost.kz.ci&ip=1.2.3.4
POST api.php?action=domain.create   (JSON: {"name":"newhost.kz.ci","records":[{"type":"A","value":"1.2.3.4"}]})
POST api.php?action=record.add&domain=myname.us.ci&name=@&type=A&value=1.2.3.4
POST api.php?action=record.update&domain=myname.us.ci&index=0&value=1.2.3.5
POST api.php?action=record.delete&domain=myname.us.ci&index=1
GET  api.php?action=domain.nameservers&domain=myname.xyz.ci
POST api.php?action=domain.nameservers&domain=myname.xyz.ci&nameservers=ns1.example.com,ns2.example.com
POST api.php?action=domain.nameservers&domain=myname.xyz.ci&clear=1
```

`domain.create` registers and publishes a new name through the same instant-registration pipeline as
`/account/new-domain.php`: the open suffixes, e-mail verification, quota/registration limits, name and
record validation and the provider publish step are shared. Merchant accounts keep their unlimited
allowances; ordinary accounts keep the normal limits. The initial record set needs at least one apex
`A`, `AAAA` or `CNAME` (TXT optional; sub-names are added after the name is active). Besides the full
`records` array, the short fields `ip`/`ipv4`, `ipv6`, `cname` and `txt` are accepted. A taken name or a
provider conflict answers `409`; a temporary provider failure answers `502` with the reserved name left
`pending`; `POST api.php?action=domain.retry&name=…` (or `retry=1` on `domain.create`) publishes it again.

Every answer is JSON (`ok`, and on failure an `error` code plus a message). Record writing uses the very
same validation and publishing path as the console - so a delegated name, a name with a transfer running
or a name that is not active yet are refused with the reason; a publish failure puts the old record set
back and clears any pending change request on success. Calls are counted per token and logged
(`api_records`, `api_domain_created`, `api_token_created`, `api_token_revoked`). The form body may be JSON
instead of x-www-form-urlencoded, and the action may also be carried in the JSON body.

`domain.nameservers` changes the **delegation** of a name (the same operation as *My own name servers*
in the console), not an ordinary record row: `NS` is not accepted by `record.*`. It takes 2–4 external
name servers (a name server cannot live under the name itself; glue records are not supported),
validates with `ns_validate()`, then publishes through `ns_apply()`; `clear=1` or `nameservers=[]`
(or `nameservers=[]` in JSON) publishes the empty set through `ns_clear()` and returns the name to the
registry's DNS. The usual rules apply: active name, suffix with `allow_ns`, a provider that accepts NS,
not frozen, no transfer running. While delegated, `record.*` still refuses changes; the registry's own
records are taken down when the delegation is published and have to be entered again after clearing.
`action=domains` now includes `nameservers`, and `GET api.php?action=domain.nameservers&domain=…`
returns the delegation state. Calls are logged as `api_nameservers` (in addition to
`ns_delegated`/`ns_delegation_removed`).

The OAuth open platform mirrors this: `POST /open/v1/domains.php` with the `domains.write` scope
registers a name using the same helper; `GET /open/v1/domains.php` still needs the `domains` scope.
`/open/v1/nameservers.php` exposes the same delegation state (`domains` scope to read,
`nameservers.write` to change or clear).

### GitHub pull requests (`/prs.php`)

`/prs.php` mirrors the pull requests of `freedns-my/freedns` (set `pr_repo` to change the repository) so
visitors can read them on the registry and discuss them without a GitHub account. PRs are still opened
and merged on GitHub. The list supports state filters (all/open/merged/closed), search and pagination;
`/prs.php?number=2435` shows the description, commits, changed files with diffs, and the original GitHub
comments, reviews and review comments read-only.

The mirror is pulled from the public GitHub API:

* on demand when `/prs.php` (or a PR detail) is opened and the cache is stale (list: 10 minutes; open PR
  detail: 15 minutes; closed/merged PR detail: 6 hours);
* by `tools-sync-prs.php` from cron, which refreshes the list and fills stale details one at a time.
  Example cron line (every 10 minutes):
  `*/10 * * * * cd /www/wwwroot/freedns.my && /www/server/php/82/bin/php tools-sync-prs.php --details=1 >> /tmp/pr-sync.log 2>&1`
  (`--list-only`, `--details=N`, `--pr=2435`, `--force` are available). No token is required for a public
  repository; set `pr_github_token` (or the existing `star_token`) if the repository is private or the
  anonymous API allowance is exhausted. For a one-off backfill without storing a token, run the CLI with
  `FD_PR_GITHUB_TOKEN=…` in its environment (the same variable is only read by the token helper).

Tables (import `upgrade-prs.sql`): `prs` (PR metadata, cached files/commits), `pr_github_comments`
(read-only GitHub comments/reviews/review comments) and `pr_comments` (comments written on FreeDNS).

FreeDNS comments are written by signed-in registry accounts, appear immediately, are stored as plain text
and are **never** posted back to GitHub. The author must wait 10 seconds between comments, at most 30 per
hour, and an identical comment within 5 minutes is rejected. Owners can hide, restore or permanently
delete comments at *Community → PR comments* (`admin/pr-comments.php`), which also shows the sync state
and has a refresh button. The public footer and the console sidebar link to the page; the five-entry
public header navigation is unchanged. `/zh/prs.php` (and the other language wrappers) select the page
language; the page copy is Chinese for `zh*` and English otherwise.

## 9. Directory layout

```
freedns/
├── index.php             public home page (English)
├── request.php           request form (zone + records)
├── status.php            request status lookup
├── manage.php            self-service record manager (proposes changes)
├── domains.php           public domain list
├── doc.php               policy and documentation
├── prs.php               GitHub PR mirror + FreeDNS comments
├── tools-sync-prs.php    cron helper: refresh PR list/details
├── selftest.php          deployment check for the operators (sign in first)
├── favicon.ico           tab icon (favicon.svg, favicon-192.png, apple-touch-icon.png optional)
├── account/              user console (register, verify, sign in, reset, names, records, profile, export)
├── zh/                   Chinese wrappers for the public pages (/zh/index.php, /zh/account/…)
├── install.php           installation wizard - DELETE after use
├── schema.sql            database schema (executed by the installer)
├── upgrade-multilang.sql upgrade for the release that added the Chinese pages
├── upgrade-reserved.sql  upgrade for the release that added reserved names
├── upgrade-cloudflare.sql upgrade for the release that added automatic Cloudflare publishing
├── upgrade-flood.sql     upgrade for the release that added the anti-flood protection
├── upgrade-whois.sql     upgrade for the release that added the WHOIS page
├── upgrade-github.sql    upgrade for the release that added GitHub sign-in
├── upgrade-prs.sql       upgrade for the GitHub PR page and comments
├── upgrade-reviewer.sql  upgrade for the release that added the reviewer role
├── upgrade-entries.sql   upgrade for the release that added per-account entry keys
├── upgrade-quota.sql     upgrade for the release that added the registration quota
├── upgrade-star.sql      upgrade for the release that added the GitHub star bonus
├── upgrade-users.sql     upgrade for the release that added the user console
├── upgrade-ip-only.sql   upgrade path for the older "IP only" revision
├── .htaccess             Apache hardening (Nginx needs the rules in section 9)
├── inc/
│   ├── bootstrap.php     loads configuration, database, session and libraries
│   ├── config.sample.php template for config.php
│   ├── config.php        written by the installer (database password lives here)
│   ├── db.php            PDO wrapper
│   ├── functions.php     zones, records, validation, change requests, languages
│   ├── mail.php          mail transport: SMTP client and PHP mail(), message building
│   ├── admin_gate.php    the hidden back-office entry (secret address + pass phrase)
│   ├── users.php         registrant accounts, sign-in, verification, password reset
│   ├── prs.php           GitHub PR mirror, safe Markdown/diff rendering and local comments
│   ├── auth.php          administrator authentication and audit log
│   ├── views.php         plain text HTML layout, navigation and language switcher
│   ├── minimal.php       EU.org-style Minimal UI frame, used by the pages in minimal/
│   ├── lang/en.php       every English string of the public pages
│   ├── lang/zh.php       the Chinese translation (same keys)
│   └── .htaccess         denies HTTP access to this directory
└── admin/                back office (login, index, domains, edit, decision, changes, change,
                          zones, reserved, settings, mail, admins, logs, export, logout, pr-comments)
```

### Translating more languages

Copy `inc/lang/en.php` to a new file (for example `inc/lang/fr.php`), translate the values, keep the keys,
create a wrapper directory (`fr/index.php` containing `$FD_FORCE_LANG = 'fr';` plus the include) and extend
`lang()` if you want the new language in the switcher. Nothing else is language specific.

---

## 10. Install on aaPanel

1. **Create the site.** aaPanel → *Website* → *Add site*: domain `freedns.my` (add `www.freedns.my`
   too if you want), PHP version **8.1** or newer.
2. **Create the database.** aaPanel → *Databases* → *Add database*: name `freedns`, user `freedns`,
   note the generated password.
3. **Upload the files.** Unpack `freedns-site.zip` into the site root so that
   `/www/wwwroot/freedns.my/index.php` exists (the `zh/` directory comes with it).
4. **Check the PHP extensions.** `pdo_mysql` must be present (it is enabled by default).
5. **Run the installer.** Open `https://freedns.my/install.php` and fill in the database, the site URL,
   the site title, the **first zone** (`freedns.my`) and the first administrator account.
6. **Delete the installer** (`install.php`). While it exists and no administrator is left in the database,
   anybody could re-run it.
7. **Sign in** at `/admin/login.php`, review *Settings* (both languages) and add further zones under
   *Zones*.
8. **Host the zones.** Create the DNS zone for every suffix with its own `SOA`/`NS` pair; the per-name
   records come from the export.
9. **Enable HTTPS** and turn on *Force HTTPS*; set `'cookie_secure' => true` in `inc/config.php`
   (the installer already does this when the site URL starts with `https://`).

Optional: a daily aaPanel backup task for the database and the site directory.

**Never put backups, deployment ZIPs, exports, SQL dumps or old copies of PHP files under the webroot.**
`.gitignore` only keeps files out of Git history; it does not stop nginx from serving files that already
exist. Store them outside the site root (for example under `/root/private/`, mode 700). The repository's
`.htaccess`, `inc/security-shield.php` and the nginx rules below deny common archive, script, backup and
runtime-storage suffixes, but moving the files out of the webroot is still the primary control. After a
deployment run `git status --porcelain=v1 --ignored` and make sure the only non-tracked entries are the
expected runtime files (`.user.ini`, `.well-known/`, `inc/config.php`). The GitHub deployment workflow runs
the same check after its reset and refuses to restart the site if any unexpected webroot file is present.

---

## 11. Day-to-day operation

1. An applicant picks a zone, requests a label and submits records; he receives a request code.
2. The request appears on the dashboard. Check the records and decide *Approve* or *Reject*.
3. Once the name is `ACTIVE`, export the zone of that suffix and reload it in your DNS server.
4. Registrants then manage their own records on the manage page; their changes wait under *Changes*.
5. Approve or reject those changes (with an optional note); the applicant is notified either way, in the
   language the request was submitted in.

### Upgrading from an earlier release

| Database was created by | Run |
| --- | --- |
| the “IP only” revision (has an `addresses` table) | `upgrade-ip-only.sql` (brings it fully up to date, Chinese columns included) |
| the zones release without Chinese texts | `upgrade-multilang.sql` |
| the release before reserved names | `upgrade-reserved.sql` |
| the release before the user console | `upgrade-users.sql` |
| the release before automatic Cloudflare publishing | `upgrade-cloudflare.sql` |
| the release before the anti-flood protection | `upgrade-flood.sql` |
| the release before the WHOIS page | `upgrade-whois.sql` |
| the release before GitHub sign-in | `upgrade-github.sql` |
| the release before the reviewer role | `upgrade-reviewer.sql` |
| already ran `upgrade-reviewer.sql`, now wants per-account entry keys | `upgrade-entries.sql` |
| the release before the registration quota | `upgrade-quota.sql` |
| already ran `upgrade-quota.sql`, now wants the GitHub star bonus | `upgrade-star.sql` |
| the release before the GitHub PR page | `upgrade-prs.sql` |
| nothing yet | `schema.sql`, through `install.php` |

MySQL 5.7 has no `ADD COLUMN IF NOT EXISTS`, so run these files once; a second run reports duplicate column
errors, which is harmless.

---

## 12. Configuration reference (`inc/config.php`)

```php
return [
    'db'   => ['host' => '127.0.0.1', 'port' => 3306, 'name' => 'freedns',
               'user' => 'freedns', 'pass' => 'secret', 'charset' => 'utf8mb4'],
    'site' => ['base_url' => 'https://freedns.my', 'session_name' => 'freednssid',
               'timezone' => 'UTC', 'debug' => false],
    'security' => ['cookie_secure' => true, 'login_max_attempts' => 8, 'login_window_minutes' => 15],
];
```

Zones, texts and limits are **not** in this file: they live in the database and are edited under *Zones*
and *Settings*.

---

## 13. Nginx rules (aaPanel uses Nginx by default)

aaPanel → *Website* → `freedns.my` → *Config*, inside the `server { … }` block:

```nginx
location ^~ /inc/        { deny all; }
location ^~ /storage/    { deny all; return 404; }
location ^~ /tools/      { deny all; return 404; }

# .php.bak-20261206-login, .php.bak2, .good, .old, .orig, .save, .swp, .removed-... and editor ~ files
location ~* (?:\.bak[0-9A-Za-z._-]*|\.backup[0-9A-Za-z._-]*|\.good|\.old|\.orig|\.save|\.swp|\.swo|\.removed[0-9A-Za-z._-]*|~)$ {
    deny all;
    return 404;
}
# Archives, scripts, exports and static config/data files are not site assets.
location ~* \.(?:zip|rar|7z|tar|gz|tgz|bz2|xz|sh|bash|ps1|py|pl|rb|sql|md|ini|log|env|ya?ml|json)$ {
    deny all;
    return 404;
}

# Trust Cloudflare's visitor-IP header only on connections coming from a Cloudflare edge range.
# Add every current network from cloudflare.com/ips-v4 and cloudflare.com/ips-v6 here:
# set_real_ip_from 173.245.48.0/20;
# ... one line per published range ...
# set_real_ip_from 2c0f:f248::/32;
# real_ip_header CF-Connecting-IP;
# real_ip_recursive on;

location = /install.php  { try_files $uri =404; }
autoindex off;
```

Or protect the whole back office by address:

```nginx
location ^~ /admin/ {
    allow 203.0.113.7;   # your address
    deny all;
    include fastcgi_params;
    fastcgi_pass unix:/tmp/php-cgi-81.sock;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
}
```

`/zh/` needs no special rule: it is an ordinary directory of PHP files.

---

## 14. Database tables

| Table | Contents |
| --- | --- |
| `zones` | the suffixes: name, English and Chinese title/description, open, allow sub-names, per-zone limit, order |
| `domains` | one row per requested name: label, zone, language, status, request code, applicant, notes |
| `records` | live DNS records: `sub` (empty = the name itself), `type`, `value`, `ttl`, `position` |
| `change_requests` | proposed record sets (`snapshot` JSON, one pending per domain), with the decision |
| `reserved_names` | labels the registry keeps per zone (reserved-name option, may be one character) |
| `users` | console accounts: user name, e-mail, password hash, status, verification and reset tokens |
| `dns_records` | every record pushed to Cloudflare, with the API identifier, so suspension removes exactly those |
| `rate_limits` | anti-flood counters: one row per visitor address with window, hits, block and strikes |
| `whois_cache` | the last external WHOIS/RDAP answer per domain, with its fetch time |
| `whois_queries` | one row per external lookup, for the per-address hourly limit |
| `users.github_id` / `github_login` / `github_linked_at` | the linked GitHub account, if any |
| `users.has_password` | 0 while an account signs in through GitHub only |
| `admins.zones` | the suffixes a reviewer may handle (owners ignore it) |
| `admins.gate_slug` / `gate_pass` | an account's own entry key: its secret address parameter and its pass phrase |
| `users.quota_unlimited` / `quota_limit` | the registration allowance of one account (unlimited, or its own number) |
| `users.quota_bonus` / `star_bonus_at` / `star_bonus_repo` | the extra allowance earned by starring the repository |
| settings `star_cache_ids` / `star_cache_at` | the cached stargazer list of the repository |
| `admins` | back-office accounts (bcrypt hashes, owner flag, last sign-in) |
| `settings` | global texts (English and Chinese) and limits |
| `audit_log` | who did what, when and from which address |
| `login_attempts` | sign-in and self-service throttling, pruned automatically |
| `prs` | mirrored GitHub PRs: metadata, description, cached files/patches, commits and sync timestamps |
| `pr_github_comments` | read-only GitHub comments, reviews and review comments for each PR |
| `pr_comments` | comments written on FreeDNS (`visible`/`hidden`), never posted back to GitHub |

Statuses: `pending` → `active` / `rejected` / `suspended` / `deleted`. Only `active` records appear in the
public list and in the exports. A rejected or deleted name can be requested again by the applicant: the
existing row is reset to `pending` with a new request code and the submitted records replace the old ones.

---

## 15. Troubleshooting

| Symptom | Cause and fix |
| --- | --- |
| “not installed yet” | `inc/config.php` is missing; run `install.php`. |
| Installer refuses to run | The `admins` table already has a row. Empty it in phpMyAdmin to reinstall. |
| `/zh/` shows a 404 | The `zh/` directory was not uploaded; re-upload the package. |
| Chinese pages show English texts | The `*_zh` settings are empty — fill them in under *Settings → Chinese pages*. |
| No zone on the request form | Add one under *Zones* (the request form refuses everything while no zone exists). |
| “The registered name itself needs at least one A, AAAA or CNAME record” | Every name needs a record of its own; a CNAME cannot be combined with A/AAAA/TXT on the same name. |
| “TXT records cannot be requested when the name is registered” | Add the TXT record on the manage page once the name is active. |
| “The name is reserved by the registry” | The name has an entry under *Reserved*; the applicant must tick the reserved-name option (and describe the use). |
| “not on the registry's reserved list” | The option was ticked for a name that is not reserved; untick it, or add the name under *Reserved* first. |
| Applicant cannot edit records | Self-service off in *Settings*, the name is not `ACTIVE`/`PENDING`, or sub-names are disabled for that zone. |
| Change approved but the name does not resolve | The zone was not reloaded after the export. |
| An applicant wants their own name servers | Not possible yet (PSL). Explain that the registry serves the records. |
| Sign-in fails | User names are case-sensitive. |
| Cannot reach the back office any more | The hidden entry is on and its secret address or pass phrase was lost: set `admin_gate_enabled` to `0` in the `settings` table (phpMyAdmin) and reload `/admin/login.php`. |
| `/admin/` answers 404 | That is the hidden entry doing its job: open the secret address from *Settings → Admin entry* (shown by `selftest.php` while signed in). |
| “Cloudflare refused …” while approving | With the strict policy the approval is not applied. The DNS page shows the API answer (`cf_sync_failed`); fix the record or the token and approve again. |
| Records missing in Cloudflare | Press **Sync everything now** on the DNS page, or check that the suffix has a zone id bound and the token may edit that zone. |
| Records that Cloudflare should not have | The registry only removes what it pushed; anything else has to be deleted in the Cloudflare dashboard. |
| Console says the account is not confirmed | Open the link in the confirmation mail; the sign-in page can send it again. |
| Console shows no names | The names were requested with another e-mail address; they can still be managed with the request code. |
| “not set up in the database yet” on the console | Import `upgrade-users.sql` (see the SQL block in `selftest.php`). |
| Everybody suddenly sees “Access restricted” | The rate limit runs while *Trust reverse-proxy headers* is off, so all visitors share Cloudflare's address: switch the header trust on under *Rate limits* (or clear the counters). |
| A visitor asks to be released | *Rate limits* → find the address → **Unblock**; put it on the whitelist if it is a known service. |
| WHOIS says “No match” for a name you know | Only `ACTIVE` names are published; a pending or suspended name answers “No match” on purpose. |
| WHOIS fails for `example.de` | That registry offers neither RDAP nor a reachable port 43 service; ask your host to allow outbound port 43, or look the domain up at its registry. |
| Nobody can sign in any more | Empty the `admins` table, re-run `install.php` (recovery mode), then delete the installer. |
| No notification mails | Configure SMTP under *Administration → Mail* and press **Send test message**: the page and the audit log (`mail_failed`) name the exact reason. Also check that port 465/587 is open. |
| “Authentication failed” on the test page | Use the client password / authorisation code of the mailbox, not the web password. |
| “refused the sender address” | Set the sender address to the authenticated mailbox (or an alias) under *Mail*. |
| Applicant never got a decision mail | Check the *E-mail the applicant…* switch on the Mail page, and that the request has an e-mail address. |
| Connect PowerDNS later | `export.php?zone=X&format=json` is a machine readable feed for a cron job. |

---

## 16. Notes on the code base

* Minimum PHP 7.4 (`str_contains` etc. are polyfilled), tested layout for PHP 8.1/8.2.
* No dependency on `mbstring`, `intl` or `json` beyond the PHP core (`mbstring` only improves truncation of
  multibyte text).
* Plain text output only; every page is one HTTP response without external assets.
* The application never writes outside its own directory and never runs shell commands.
* `redirect()` puts its argument into the `Location` header **verbatim**, so a page always passes a name of
  its own directory (`redirect('login.php')` from `account/`, `redirect('users.php')` from `admin/`). A
  relative target containing a directory (`redirect('account/login.php')` from `account/github.php`) would
  be resolved by the browser against the current directory and land on `/account/account/...`.
* For the same reason the GitHub callback is built with `lang_url('en', ...)`: it must be the one canonical
  address registered at GitHub, whatever language the visitor is reading.

---

## 17. Zerexa Domains (partner registrar, DNS and sign-in)

Zerexa Domains (`https://nic.fj.kg`) is integrated as a **partner**, not as another Cloudflare-style
publishing provider: FreeDNS registers names through the partner API (`/api/freednsmy/*`), and Zerexa DNS
hosts their records. The partner token is server-side only and lives in the `settings` table.

### Files

| File | Purpose |
| --- | --- |
| `inc/zerexa.php` | partner HTTP client, registration/idempotent lookup, DNS record sync, NS delegation, deletion, `fj.kg` lifetime ledger, root import and read-only connection check |
| `admin/zerexa.php` | partner token / root import / test / ledger (owner only) |
| `admin/zerexa-login.php` | "Continue with Zerexa" OAuth client configuration |
| `inc/zerexa-login.php`, `account/zerexa-callback.php` | OAuth 2.0 + PKCE sign-in and account linking |
| `upgrade-zerexa.sql` | `domains.provider_email`, `zerexa_once_grants`, `users.zerexa_*`, default settings |

### Enabling

1. Import `upgrade-zerexa.sql` (idempotent).
2. Open **Back office -> Zerexa domains**. The API base is `https://nic.fj.kg`, the partner id is
   `freednsmy`; paste the partner Bearer token, tick **Enable the Zerexa partner API integration**, save
   and press **Test the connection** (read-only: public suffix list + partner quota). This enables the
   partner API only; it does **not** open public registration.
3. Press **Import / update selected suffixes** with the roots you want. All 27 Zerexa roots are imported
   in the live deployment. Newly imported zones follow the public-registration switch in step 2: they are
   inserted closed while it is paused. Existing zones on another provider are never changed.
4. Optional per-root tweaks (open/closed, title) stay on the usual **Zones** page; the publisher is shown
   and changed on **DNS**.
5. Public signup has its own switch, **Offer Zerexa suffixes for new registrations**
   (`settings.zerexa_registration_open`, default `0`). The API switch and the public-registration switch
   are intentionally independent. When public registration is paused, every Zerexa suffix is excluded
   from the home/hero picker, suffix directory, availability probe, `instant_zones()`, the public API's
   `domain.create` and the legacy Flash request endpoint; direct reservation also refuses the zone under
   lock. The live deployment additionally keeps all 27 Zerexa `zones.is_open` flags at `0`, so older code
   paths that only read that column cannot accept a Zerexa request either. Existing pending names, the API
   token, imported roots and the `fj.kg` claims stay intact. Before opening it, run a real end-to-end
   partner registration, DNS record create/read-back and a public DNS lookup; then tick the public
   registration switch and confirm each wanted suffix is open on **Zones**.

**Operational status (2026-12-20):** Zerexa's partner `/register` and `/update` endpoints fail when a
name asks for Zerexa's own DNS because the upstream `Poweradmin POST timed out`; custom name servers do
not have that failure. Until Zerexa repairs that upstream service, the live deployment keeps the partner
API configured and public registration paused. The 46 pending requests (including 28 `fj.kg` claims) are
retained, not deleted. Do not enable the public switch merely to work around this upstream fault.

### Behaviour

* **Limits:** `fj.kg` is limited to **one registration per FreeDNS account for life**. The claim is
   written in `zerexa_once_grants` in the same transaction that reserves the name and is never cleared by
   deletion, rejection, an e-mail change or account closure (only an operator can remove a row directly in
   the database). Every other open Zerexa suffix is unlimited.
* **Public-registration gate:** `zerexa_registration_enabled()` requires both the partner connection
  (`zerexa_enabled`, a saved token) and the operator switch `zerexa_registration_open`. The switch defaults
  to off, is independent of saved tokens/root-import actions, and hides all Zerexa public entry points
  while leaving existing holders' console pages, retries and record operations on already-issued names
  unaffected.
* **Allowance:** Zerexa names do not consume the ordinary FreeDNS quota, daily/hourly allowance or
  renewal cycle (`expires_at` stays `NULL`). The per-IP anti-abuse brake still applies to non-merchants.
* **Owner e-mail:** the address Zerexa knows is frozen in `domains.provider_email` at registration; a
  later change of the holder's FreeDNS e-mail does not lock the registry out of the name.
* **Records:** A, AAAA, CNAME, TXT, MX, CAA and SRV; TTL 60–86400; at most 200 per name. MX/SRV carry the
  priority separately at Zerexa; CAA content is the complete `flag tag "value"` text. Apex CNAME is
  allowed and flattened by Zerexa. NS/SOA/PTR are not editable through this integration. No local
  `dns_records` mapping is kept — the remote API is the source of truth, and each sync verifies the
  read-back with retries because Zerexa DNS is eventually consistent.
* **Name servers:** `ns_apply` / `ns_clear` call partner `/update` directly instead of publishing NS
  records. Restoring Zerexa DNS republishes the records already stored in the console.
* **Delete/suspend:** deleting a name calls partner `/delete`; rejecting only removes names this registry
  created; suspension removes records and restores Zerexa DNS while leaving the registration in place.
* **Idempotence:** retries ask `/domain` first (unless a previous attempt already stored a provider
  marker), and a registration that timed out after succeeding is adopted rather than rejected.

### Sign in with Zerexa

Open **Back office -> Zerexa sign-in**. The operator must first ask Zerexa to create an OAuth client for
freedns.my with the exact redirect URI shown on the page
(`https://freedns.my/account/zerexa-callback.php`), scopes `openid profile email`, and issue both its
client id and client secret. The partner API id `freednsmy` is **not** an OAuth client id:
`/oauth/authorize` rejects it with `invalid_client`. Paste the issued client id and secret, save and press
**Check the Zerexa client**; do not enable the login switch until that check passes.

Once configured and enabled, the login page shows **Continue with Zerexa** (VC and classic interfaces).
The first sign-in creates a local active account when `zerexa_login_allow_signup` is on; an existing
account with the same **verified** e-mail is linked instead. Unverified e-mail addresses are refused.
Signing in through Zerexa does not require an invitation, matching GitHub/Cloudflare/NodeLoc/vc.ci, but
maintenance mode and `user_registration_open` are respected. Existing accounts can link/unlink under
**My account -> Linked accounts**; unlinking is refused when it would leave an account with no password
and no other linked sign-in method.

Without a client id and secret the button stays hidden and no callback can be started. As of 2026-12-20
Zerexa has not issued an OAuth client for freedns.my; the live deployment keeps `zerexa_login_enabled=0`,
no client id/secret, hides every sign-in entry, and preserves the complete configuration page and flow for
when those credentials are issued.

## 18. SpamList reporting for suspensions

When an operator or an abuse system suspends an account or a domain, the affected target is queued for
**SpamList** (`POST https://spamlist.my/api/v1/abuse`, see `inc/spamlist.php`):

* **Account suspended** (`admin/users.php` suspend/save, merchant suspend): queues the account's
  e-mail address.
* **Automatic account ban** (`account-ban.php` / abuse robot, which also cascades to every domain):
  queues the account's e-mail address **and all of its non-deleted domains**.
* **Domain suspended** (`admin/decision.php`, `admin/edit.php`, `admin/abuse-scan.php`, the abuse
  scanner and the abuse robot): queues that domain.
* Expiry suspensions (`renewal.php`), self-closed accounts (`close.php`) and ordinary edits do not
  report anything; those are not abuse decisions.

Setup on an existing installation:

1. Import `upgrade-spamlist.sql` (creates `spamlist_uploads`; the base `schema.sql` also includes it).
2. In the `settings` table set `spamlist_enabled=1`, `spamlist_api_key` to the SpamList API key
   (the key is intentionally **not** stored in the repository), `spamlist_api_url` to
   `https://spamlist.my/api/v1/abuse` and `spamlist_timeout` (default 20 seconds; use 30 on the
   shared server because SpamList writes can take ~10 seconds).
   Optional loopback fast path (same-server SpamList only): `spamlist_resolve=spamlist.my:443:127.0.0.1`
   plus a world-readable copy of the origin certificate in `spamlist_cafile`; TLS verification stays on.
3. Add the queue worker to cron (every minute; it takes a lock, so slow runs never overlap):
   ```
   * * * * * /www/server/php/82/bin/php /www/wwwroot/freedns.my/spamlist-worker.php 10 >> /www/wwwlogs/spamlist-worker.log 2>&1
   ```

Details:

* Suspension handlers only insert a **queued** row in `spamlist_uploads`; `spamlist-worker.php`
  (cron) does the network call. This is intentionally asynchronous because the SpamList write API can
  take 5–30 seconds: an admin suspension returns immediately and can never hit PHP-FPM's request
  timeout (the cause of the 2026-12-23 admin 502s during a bulk suspend). Run the worker manually with
  `php spamlist-worker.php 10` for immediate processing.
* Each target is submitted once with an `Idempotency-Key`. Successful uploads are recorded in
  `spamlist_uploads`; a later suspension of the same target is skipped. The worker retries failed rows
  automatically after two minutes (up to five attempts), and a new suspension re-queues a failed row
  immediately. Retries reuse the exact stored payload and key, so a request SpamList accepted before a
  timeout replay rather than duplicates.
* SpamList is pre-moderated: a submitted report starts **unreviewed** and its entity stays **pending**
  until a SpamList moderator confirms it. Confirmation is intentionally not automated here.
* Audit actions: `spamlist_report` / `spamlist_report_failed`; the upload table stores the SpamList
  report and entity ids, HTTP status and any error for follow-up.
