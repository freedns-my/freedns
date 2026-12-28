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
