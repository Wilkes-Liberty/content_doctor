# Content Doctor Audit Chain

This optional module records completed diagnostic review actions.
Content Doctor runs independently. The integration requires Drupal 11.4 or a
compatible later 11.x release, Content Doctor and [Audit Chain](https://www.drupal.org/project/audit_chain)
1.14.2 or later. It works without [MCP Sentinel](https://www.drupal.org/project/mcp_sentinel) or the [Drupal MCP Connector](https://www.npmjs.com/package/drupal-mcp-connector). It adds no
permissions, roles, endpoints or scheduled jobs.

## Set up and verify

1. Install [Audit Chain](https://www.drupal.org/project/audit_chain) and its dependencies. Check its installation status,
   append availability, signing and metadata encryption settings. Review who
   can inspect audit records and how long the site retains them.
2. Enable **Content Doctor Audit Chain** on **Extend**. For a command-line
   installation, use `drush pm:install content_doctor_audit_chain`. Keep the existing
   Content Doctor grants. Use separate accounts for recording and approval.
3. Open a diagnostic review and assign the translation to yourself. Check
   that the `content_doctor` channel now contains one `review_claim` row.
   Refreshing the review should leave that count unchanged. Record a scan,
   then have the second reviewer approve it. Compare the operations and
   actor IDs with the actions below.

| Review action | Operation |
|---|---|
| Assign to me | `review_claim` |
| Record a new scan | `review_rescan` |
| Record a scan after rollback | `review_rollback_scan` |
| Release assignment | `review_release` |
| Approve findings | `review_approve` |

The rollback entry records a reviewer’s report of a prior rollback. It does
not restore a revision. Approval confirms findings and cannot publish
content. Views, access checks, inventory scans, denied actions and stale
requests produce no review audit entry.

The module sends the operation, entity type `node`, numeric node ID, revision ID and
translation code. Codes outside the accepted 1–12 character language format
are omitted. The integration excludes titles, field values, diagnostic
details, review stamps and assignment history. [Audit Chain](https://www.drupal.org/project/audit_chain) records its own
timestamp, user ID and available request information including IP address
and user agent. Its retention policy is independent of the expiring review
history. After that local history expires, the review page and matching
report row link to **Reports → Audit Chain** for accounts that may view
those reports. Accounts without that permission still see that the record
is kept in Audit Chain, without a link. Opening those pages does not write
another row.

## Failure handling and removal

The review is already saved when this observer calls [Audit Chain](https://www.drupal.org/project/audit_chain)’s ordinary
`log()` method. The site’s signing settings determine whether a row is
signed. If the write fails, the module tries to log a generic error on the
`content_doctor` channel. The saved review stands. There is no retry queue
or guarantee that every decision has a corresponding row. If both logging
services are unavailable, the review history may be the only record.
Check the history and restore the logging service before proceeding. Avoid
repeating the editorial action to replace missing evidence.

To stop new entries, uninstall only `content_doctor_audit_chain`. Confirm
that Content Doctor still records reviews and that the previous [Audit Chain](https://www.drupal.org/project/audit_chain)
rows remain intact.
