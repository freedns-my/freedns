# Instant publication: handling an uncertain result

A database commit cannot make a DNS provider call atomic. Instant registration
now records the attempt before sending it. The external request runs outside any
SQL transaction. A second retry for that reservation does not send it again
while its result is unknown.

* A definite provider refusal with no reported changes leaves the reservation
  pending. Correct the operator configuration before retrying.
* A confirmed name conflict on a new, unmapped reservation discards **only the
  local reservation**; it does not delete someone else's upstream DNS. An
  existing allocation or mapping is retained for review.
* An interrupted attempt, a reported partial change, or an acknowledgement
  whose local mapping could not be committed remains pending with the internal
  note `[instant:unconfirmed]`. The API returns `publish_uncertain`. This is
  not evidence that the provider either succeeded or failed.
* In the existing administrator domain review screen, compare the **exact
  reservation, holder, intended records, provider allocation and mapping** with
  the provider. If nothing was applied and the reservation still matches, clear
  the marker from the internal note to permit a retry. If anything was applied,
  reconcile it first; do not discard or resubmit the name blindly.

No schema migration is required for these changes. Registrations that require an
expiry still require the installation's renewal columns: a missing expiry
column must not turn a time-limited entitlement into a permanent one.

## API and dynamic DNS edits

The personal and OAuth APIs compare the record set they read before editing.
If another request changes that set before dispatch they return a conflict;
clients should fetch the current set before editing again. This guards concurrent
server requests, not a cached index from a previous client request.

API and DDNS record changes commit locally only after the configured adapter
acknowledges the desired set. A definite refusal leaves the previous set in place.
A partial reply, an exception after dispatch or a failed local mapping commit is
**not success**: check the provider before retrying. An operator edit that arrives
during the provider call is never undone to restore an older local snapshot. No
distributed transaction is implied.

DDNS returns `nochg` for an already stored address, not an uncommitted update.
A new address submitted during the update interval returns HTTP 429 with
`Retry-After`. An ambiguous multi-address apex RRset should be managed in
the console rather than collapsed by a router's single-address update.

## Ownership transitions

PUSH, confirmed transfer tickets, marketplace transfers and explicit operator
reassignments keep the domain's DNS records, delegation, provider reference and
renewal settings. They rotate the legacy request code, invalidate the prior DDNS
token and remove old read-only shares in the same local transaction. Old open
hand-offs and market listings are no longer actionable. The recipient can issue
new DDNS credentials and invitations through their own console. An account
changing its own email address is not an ownership transfer.

A fresh registration reusing an eligible local tombstone does not inherit the
previous registrant's request code, DDNS token, invitation grants, review details or
delegation. Evidence of an upstream allocation or mapping requires operator
review first. The Flash manual-application form retains its line protocol and
manual-review flow.


### Cloudflare record settings

Cloudflare publishes the numeric TTL of DNS-only records and preserves its
`1` (Auto) sentinel. An individual A, AAAA or CNAME may opt into the proxy;
the existing administrator's domain-wide switch still forces it on for all
eligible records. Other record types remain DNS-only. Cloudflare, not this
registry, controls the effective TTL of a proxied record
([provider TTL policy](https://developers.cloudflare.com/dns/manage-dns-records/reference/ttl/)).

On a TTL-only change the adapter updates the existing managed record, not a
duplicate. With no list permission, it can read a known record by its mapped
ID. If it can neither list nor read an existing record, or a conflicting
record belongs to an unmapped ID, it reports the problem instead of guessing
the old settings. No database migration or credential rotation is needed.
This does not change the separate numeric TTL policy of other DNS providers.

Offline adapter test: `php -d disable_functions=curl_init tools/tests/cloudflare-record-settings.php`.


### Fresh MySQL installations

`change_requests.pending_domain` is an indexed **virtual** generated column.
The unique index still allows only one pending proposal per domain and any
number of resolved proposals. MySQL rejects a delete cascade on a base column
of a **stored** generated column ([MySQL reference](https://dev.mysql.com/doc/refman/8.0/en/create-table-generated-columns.html));
the original fresh-install schema therefore stopped at this table on MySQL 8.
The domain foreign key and its cascade remain in place. Fresh installs and
instructions that add a missing column use the compatible declaration. No
migration is required for an existing, working MariaDB installation.
