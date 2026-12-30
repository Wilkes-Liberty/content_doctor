# Content Doctor changes

## 1.0.0

[Content Doctor](https://www.drupal.org/project/content_doctor) checks
stored content without executing embedded code. Reviewers can filter
findings and compare a supported replacement before saving an unpublished
draft. A review or approval never publishes a revision. Nested components
and ambiguous replacements still need an editor's judgment.

### Upgrade and verify

- Rebuild Drupal caches. Existing priority overrides remain in place.
  Grant **Manage Content Doctor priorities** separately to people who
  manage [review priorities](README.md#set-review-priorities).
- After changing a rule or priority, rescan an affected translation and
  check its findings before approving the review. For a guided replacement,
  verify that the published revision, other translations and alias remain
  unchanged while the draft is under review.
- The optional [Audit Chain](https://www.drupal.org/project/audit_chain)
  integration and [read-only tools](modules/content_doctor_mcp/README.md)
  can be enabled independently. Core review features need neither.

## [1.0.0-beta4](https://www.drupal.org/project/content_doctor/releases/1.0.0-beta4)

Released 2026-12-29.

Administrators can assign review priorities under **Configuration →
Content authoring → Content Doctor priorities**. Grant **Manage Content
Doctor priorities** separately from review access. Existing overrides
remain in place. Changing a priority requires a fresh review of affected
findings.

Rebuild Drupal caches after updating. No new modules or database updates
are required.

## [1.0.0-beta3](https://www.drupal.org/project/content_doctor/releases/1.0.0-beta3)

Released 2026-12-29.

Reviewers can filter the report by embedded content. Editors with draft
permissions can separate eligible previews from manual reviews.

Manual review instructions now follow the findings and the reviewer's
editing permissions. For embedded viewers, eligible editors can browse
Media or open the optional [3D Models](https://www.drupal.org/project/models_3d)
forms in a separate tab. Opening a form leaves the reviewed page unchanged.

## 1.0.0-beta2

Released 2026-12-29.

The module help page, the Content Doctor tab under Content and the review
tour work again. The `content-doctor:scan` command is also available through
Drupal core's command line (`vendor/bin/dr`), so a scan does not need Drush.

After the 90-day local review history expires, the review page and the
report row link to the [Audit Chain](https://www.drupal.org/project/audit_chain) approval when that optional integration
recorded it.

Help and node deletion hooks now live in a hook class. Drupal 10.3 still
finds them through the procedural wrappers. Validation choices are named as
Drupal 11.4 expects.

Rebuild Drupal caches after updating. There are no database updates, new
permissions or configuration changes.

## 1.0.0-beta1

After the 90-day local review history expires, the review page and matching
report row point to the [Audit Chain](https://www.drupal.org/project/audit_chain) approval when that optional integration
recorded it. Reviewers without permission to view [Audit Chain](https://www.drupal.org/project/audit_chain) reports see
the notice without a link. Sites without [Audit Chain](https://www.drupal.org/project/audit_chain) see that the history
expired. Viewing a review does not append a new audit row.

Title searches and page counts exclude unpublished translations. Reviewers
can open published translations even when the original is unpublished.
The operator inventory still includes unpublished default revisions.
Help, the optional review tour and the report styles cover cancellation,
keyboard focus, reduced motion and narrow viewports. Site priority
overrides survive later configuration changes.

A thousand-node inventory stays in 50-item batches, and an interrupted
Drush scan resumes from the last completed ID. The report pages 25
accessible nodes at a time and keeps filters on the next page. Populated
priority overrides survive a double configuration export and import,
uninstall and a later restore. Nodes keep their revision IDs through
those steps.

Rebuild Drupal caches after updating. No new permissions or configuration
are required. Remaining checks include a live
[Drupal MCP Connector](https://www.npmjs.com/package/drupal-mcp-connector)
session, screen reader tests on physical devices and the Drupal.org
packaging pipeline. See the
[Drupal.org work items](https://git.drupalcode.org/project/content_doctor/-/work_items).

## 1.0.0-alpha3

When several translations match your filters, choose the one you want to
review under **Languages**. For a single match, follow the title link.
**Back to Content Doctor** returns you to the same page and filters.

Rebuild Drupal caches after updating. No new permissions or configuration
are required. See [issue #1](https://git.drupalcode.org/project/content_doctor/-/work_items/1)
for the remaining checks.

If you installed the optional [Tour](https://www.drupal.org/project/tour)
for the report, compare your saved tips with the updated
[report tour](config/optional/tour.tour.content-doctor-report.yml).
Apply the new wording through your usual configuration workflow so you
can keep any local changes.

## 1.0.0-alpha2

Filter findings by priority, category and revision. Assign a translation
for review, record another scan or add checks with rule plugins.
[Field Guard](https://www.drupal.org/project/field_guard) restrictions
apply to protected fields. When [Entity Usage](https://www.drupal.org/project/entity_usage)
is available, reviewers can see a sample of current references they can access.

On compatible Drupal 11.4 sites, you can enable a read-only tool with
[MCP Sentinel](https://www.drupal.org/project/mcp_sentinel) or record
changes independently with [Audit Chain](https://www.drupal.org/project/audit_chain).
Both integrations are off by default. See the [setup instructions](README.md).

### Upgrading from alpha1

Back up the site and test the upgrade on a copy. Run the normal Drupal
database updates and rebuild caches. Review any new permissions before
assigning them. No additional feature needs to be enabled on upgrade.

Review access to titles and individual fields. Rescan affected translations after changing diagnostic priorities or field access.

This is a prerelease for testing. Keep a matching database and code
snapshot for rollback. Remove new feature configuration and references
before removing supporting code.
