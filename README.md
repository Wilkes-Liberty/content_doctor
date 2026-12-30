# Content Doctor

Content Doctor helps reviewers find scripts, embedded frames and other
markup in stored Drupal content. A scan identifies the affected fields and
suggests what to check. It never runs text filters, fetches embedded URLs
or displays the original code.

## Core compatibility and upgrades

Use a supported Drupal 11 release for new sites. The base module still
declares compatibility with Drupal 10.3 and later 10.x releases for sites
in transition. [Drupal 10 has reached end of life](https://www.drupal.org/project/drupal/releases/10.6.24).
A fresh install on that branch can fail dependency resolution.

Back up the database and files, run database updates and rebuild caches.
Review the priorities and run a new scan. Check a draft and its published
revision before granting editors access to replacement previews. See the [change history](CHANGELOG.md).

## Site builder walkthrough

With core Help enabled, open **Help → Reviewing stored content safely**
(`/admin/help/topic/content_doctor.setup`). The walkthrough explains setup,
access and verification. The instructions below also work without Help.

## Set review priorities

Grant **Manage Content Doctor priorities** only to people who set review
policy. This permission is separate from viewing findings, assigning a
review, preparing a draft or approving a scan.

Go to **Configuration → Content authoring → Content Doctor priorities**
(`/admin/config/content/content-doctor`) or use **Configure** on the
**Extend** page. To prioritize missing image alternatives, for example,
select **High** on the **Missing image alternative** row and save.
**Default** shows the original priority for each finding and removes its
saved override. The same choices apply to installed diagnostic rules.
Changing a priority leaves checks active and content unchanged. Ask
reviewers to rescan affected findings before approval.

Settings managed outside the form show their effective priority and stay
read-only. Saving preserves priorities for temporarily unavailable rules.
Export `content_doctor.settings` with the rest of your configuration if
your site manages settings through deployment.

## Start a review

1. Enable Content Doctor and grant **Review Content Doctor findings** to
   trusted reviewers. No roles receive permissions during installation.
2. Open **Content → Content Doctor**. Each page scans up to 25 accessible
   nodes and their published translations. Search by title or enter a default
   node revision ID. A title must match a published translation for the node
   to appear. You can review a published translation even if the original
   is unpublished. Unpublished translations, historical revisions and pending
   drafts stay off the report, even for reviewers who can see them elsewhere.
   Use a finding or priority filter to narrow each page further.
   If you select both filters, the same finding must match both.
3. Results group findings by priority for each node revision. When several
   translations match, choose a review link in **Languages**. With one
   match, use the title link. **Back to Content Doctor** keeps the filters
   and results page. A review shows all findings in the chosen translation,
   including source entity, revision, location and suggested next step.
   Approval covers the full scan.
   If the selected revision changed, reset the filter and repeat the search.
   Use the normal edit form for manual corrections.
4. Run diagnostics again after the reviewed revision is published.

The review follows saved references to [Paragraphs](https://www.drupal.org/project/paragraphs), Media and content blocks
in accessible fields, including stored Layout Builder overrides. It shows
the first visible path to a shared revision in the selected language. It
does not run block plugins, inspect unsaved layouts or change shared content.
If the scan reaches its limit of 32 references per translation, follow the
notice and ask an administrator to run a full inventory.
The command scans stored entities directly, so counts can differ from the
report when multiple hosts share an item or a reference is inaccessible.

### Optional access and usage checks

Content Doctor works with ordinary Drupal entity and field access. Neither
of these integrations requires the [Drupal MCP Connector](https://www.npmjs.com/package/drupal-mcp-connector) or a separate Content Doctor
submodule.

- [Field Guard](https://www.drupal.org/project/field_guard) 1.4.1 was tested
  on Drupal 11.4. Configure view restrictions in Field Guard and grant
  the required permissions explicitly to the appropriate roles. The report
  skips nodes with a hidden title, ID, language or revision. Reviews skip
  hidden text and reference fields, including nested Paragraphs. Guided
  conversion requires access to every candidate text field and the
  destination field, both at preview and when saving a draft. A saved
  layout requires both override access and permission to see the guarded
  layout field. If any bundle protects the title or revision, the
  corresponding search filter is unavailable across bundles, even for
  reviewers who can see individual values.
- In [Entity Usage](https://www.drupal.org/project/entity_usage), enable tracking for the relevant reference fields,
  update the index and grant **Access entity usage statistics** to trusted
  reviewers. Open an individual review to see a sample of other nodes
  using a flagged component. Tests covered Entity Usage 8.x-2.3 and 5.0.1,
  including references through nested Paragraphs. Content Doctor verifies
  the current revision, translation and visible reference path before
  linking to another review. The sample uses up to four index lookups
  with up to five rows each, and checks at most 32 additional references.
  Missing, outdated or inaccessible records can make this list incomplete.
  Versions without a bounded lookup skip this feature. The report and
  Drush skip these lookups.

Uninstalling Entity Usage removes the sample. Uninstalling Field Guard
removes its restrictions site-wide. Review permissions before removal and
check the report again as an ordinary reviewer.

### Findings and priorities

By default, high priority covers scripts, active attributes, base URLs, inline documents
and processing instructions. Check the site’s Content Security Policy before
replacing these with approved libraries. Medium covers embeds, insecure
links, missing alternatives and custom findings. Low covers styles and
outdated markup. Always inspect the context before assigning work.

The report inspects stored formatted text, summaries and long plain text.
It checks scripts, event attributes, embedded resources, styling, processing
instructions, outdated elements and attributes, insecure URLs and missing
image alternatives. Some intentional markup also triggers findings. An empty report does not certify safety,
accessibility or Content Security Policy compliance. Automated findings
flag stored markup for review. They do not execute, fetch or render the
original fragment. Use Drupal's text formats and output escaping independently.

## Record a review

This workflow is optional. Continue to use the normal editorial process
for corrections, approval of actual content and publication. Recording
findings never changes the node, creates a revision or grants access.

1. Give reviewers **Review Content Doctor findings** and **Record Content
   Doctor reviews**. Give a second reviewer the first permission and
   **Approve Content Doctor reviews**. Both must be able to view the same
   translation and findings. No role receives these permissions automatically.
2. Open the affected translation. Under **Diagnostic review**, choose
   **Assign to me**, then **Record a new scan**. Open a saved review link
   after a correction to record a new scan, even if nothing is flagged.
3. Share that review link through the normal editorial channel. A different
   reviewer must inspect and choose **Approve findings**. The button is
   unavailable for a partial scan, a changed revision, different visible
   results or a pending revision. An approval applies only to that scan.
   A subsequent claim opens a new review.
4. Choose **Release assignment** to return the item. A reviewer with
   permission to administer nodes can release a stalled assignment.
   Otherwise it expires seven days after assignment or the latest rescan.
5. If a change needs to be undone, restore an approved revision through
   the site's editorial workflow. Check the alias and translation, then
   open the current revision. As the assignee, choose **Record a scan after
   rollback**. This records a complete scan and your report of a rollback.
   It cannot restore content or verify the origin of a revision. Ask a
   different reviewer to check the result.

The review panel shows the last 20 actions for that translation, including
timestamps, revision IDs and counts of affected field values on scans.
The expiring store retains the current assignee ID, comparison digest and
history for up to 90 days after the last action. Deleting the node or
translation clears its entry. Uninstalling the module clears the collection.
After 90 days, reviewers who can view Audit Chain reports see a link to the
matching approval when that optional integration recorded it. Reviewers
without that permission see the same notice without a link. Sites without
Audit Chain see that the history has expired, with no broken links. Opening
the review or report does not write a new audit row. Reviewers see counts
recorded at the time of each scan, which can differ from their current view.
Restrict access accordingly. This is a working history with a limited
retention period.

Rebuild caches after updating. If you use [Tour](https://www.drupal.org/project/tour),
compare the [report tour](config/optional/tour.tour.content-doctor-report.yml)
and [review tour](config/optional/tour.tour.content-doctor-review.yml) with
your site configuration before importing updates. The report tour explains
how to open a specific translation. Keep any local edits you still need.
Without Tour, follow the steps above or open the Help topic.

## When a review has no replacement preview

Use **Embedded content** on the report to find frames, objects and embedded
resources on the current page. Finding and priority filters apply to those
locations. If you can create drafts, select **Guided preview available to me**
to see translations eligible for a replacement preview. Choose **Manual
review needed** for the others. Opening the review checks permissions,
approval and revisions again. The report never saves a plan or displays an
embedded URL.

Start with the locations in the findings table. Check each embed with its
owner and compare the data, controls and text alternative. A shared block
can appear on several pages, so confirm where a change will appear before
editing it. If you cannot edit the page, send the locations and recommendations
to the content owner.

### Replace an embedded 3D viewer

If the embed displays a 3D model, expand **Replacing an embedded 3D viewer?**
on the review page. This option appears for a direct embed when you can edit
the page and create at least one of the following Media types from
[3D Models](https://www.drupal.org/project/models_3d). Both types are optional.
Check for an existing item first. **Browse Media** opens the collection in a
new tab when you have access.

- **Create a 3D model** opens the single-file form from
  [3D Models Library](https://www.drupal.org/project/models_3d).
  Use a file approved for public access. Anyone with its URL can download it
  before the Media item is published.
- **Create a 3D scene** opens the assembly form from
  [3D Model Scenes](https://www.drupal.org/project/models_3d).
  This also requires permission to assemble scenes. Import a ZIP or select
  published OBJ or STL models in public storage. Viewers who can access a
  scene can retrieve all its parts, even hidden ones.

Add a text alternative and follow your site's approval process. Creating a
Media item leaves the reviewed page unchanged. Place the published item on
a draft of the page. Use a compatible Media field or choose **3D model from
Media** or **3D scene from Media** in Layout Builder. Test the viewer and
text alternative, remove the old embed from the draft and check the page
again. Repeat the review once the change is published.

This workflow uses editor-supplied files. Content Doctor never downloads
files from the embed or creates a Media item automatically. You can use
these forms without [Visualizations](https://www.drupal.org/project/visualizations).

## Guided visualization replacement

Install and enable [Visualizations](https://www.drupal.org/project/visualizations)
and Content Moderation. Enable [ArcGIS](https://www.drupal.org/project/arcgis)
for ArcGIS Online maps and scenes.

- Approve the public map or scene in **Configuration → Media → ArcGIS**.
- Add an empty Visualization field to the content type and place its
  formatter on the display. Configure a non-default, unpublished draft state
  with the machine name `draft`.
- Grant **Create Content Doctor drafts** along with report access to selected
  editors. They also need ordinary page and field access, access to the
  original text format and permission to transition to draft.

The guided path accepts one standalone iframe with an exact, unambiguous
match. It retains the destination as a link in the original field. Use a
direct ArcGIS Online Map Viewer link with only its `webmap` parameter or a
[Scene Viewer](https://doc.arcgis.com/en/arcgis-online/reference/use-url-parameters-scenes.htm)
link with only its `webscene` parameter. ArcGIS applications, viewer
parameters beyond the item ID and slide fragments require manual review.
Multiple frames, other active markup and pending revisions also require
manual review. On multilingual nodes, choose the translation to review.
Both the source and the Visualization field must be translatable. Only
that language changes. Finish or discard a pending draft before starting
another language. A previous comparison cannot authorize a different language.

Compare the published source summary and proposed draft side by side.
On narrow screens, the published summary appears first. Open the published
page separately to compare its layers and tools. Cancel if readers would
lose a feature they need. If the source changes, reload and review it again.

Enter a text alternative, preview the approved viewer and choose whether
to save a draft. Opening the visualization can contact its external
provider. The original frame is never loaded. The save checks current
permissions, approval and revision identity. Published content and its URL
must stay unchanged.
Review the new revision through the site's editorial workflow. Discard or
revert it there if needed.

### Allow an approved report

To offer guided replacement for an approved report, add
`content_doctor_report_sources` to its existing [Visualizations](https://www.drupal.org/project/visualizations) item
in `hook_visualizations_info()` or its alter hook. Supply a list of exact
public HTTPS frame URLs for the report. For example, an existing provider item
could use this definition.

```php
[
  'label' => t('Summary report'),
  'configuration' => ['report' => 'summary'],
  'content_doctor_report_sources' => [
    'https://reports.example.org/views/summary',
  ],
]
```

Register only public URLs that the replacement faithfully represents. The
registered block must enforce access, provide a text alternative and honor
on-request loading. The converter compares the full URL without fetching it.
If two items claim the URL, a reviewer must resolve the match manually.
ArcGIS Online URLs always use the native viewer check.

## Operator inventory

With Drush 12 or 13, run these commands from a trusted environment.

    drush content-doctor:scan
    drush content-doctor:scan --history

The first command inspects default revisions. The second includes historical
and unpublished revisions. Both scan nodes, custom blocks, paragraphs and
media when available, across translations. These are administrative commands
that bypass entity grants. Protect the output. Each JSON line contains a
field location, SHA-256 digest and finding codes. No raw field values are
written. This inventory does not modify content.

When Field Guard is enabled, the scanner still checks the active Drush
account against restrictions on the scanned field, entity ID, revision
and language. A missing grant can omit findings. Node titles are never
included in the inventory.

Limit a scan to one entity type, finding code or priority. A matching row
retains all its codes for context.

    drush content-doctor:scan --type=node --code=script --severity=high > findings.jsonl

The command loads up to 50 entities or revisions at a time. After each batch
it prints the last completed ID, the upper ID captured at the start of
that type and the active filters to standard error. If a scan stops,
repeat it with the options from the last message and append the output.
Use the actual IDs reported by your run. After resuming a single type,
start any remaining types separately.

    drush content-doctor:scan --type=node --after=1200 --through=2000 --code=script --severity=high >> findings.jsonl

Records from an unfinished batch can appear twice. Compare entity type,
revision, language, field, delta and property to remove them. With `--history`,
the ID is a revision ID, so keep that option when resuming. Content edited
behind the resume point is not checked again until the next full scan.
The upper ID bounds the run while new content arrives. A run is not a
database snapshot. Repeat the inventory after concurrent changes.

## Extend and test

Use the [empty link example](src/Plugin/ContentDoctorRule/EmptyLink.php)
as a starting point for an HTML check. Put a stateless plugin in your module's
`src/Plugin/ContentDoctorRule` directory. Implement `RuleInterface` and use
the `ContentDoctorRule` attribute with a unique machine name, a translatable
label and translatable advice. Rebuild caches after adding a plugin. The
inspector passes the parsed document to each rule once per HTML property.
Return true for a match. Leave the document unchanged, avoid network
requests and never retain a field value in a label, log or plugin.

The finding code is `rule_` plus the plugin ID. New rules start at medium
priority. To raise the example to high, import this optional configuration
as `content_doctor.settings.yml` through the normal configuration workflow.

    severity:
      rule_empty_link: high

Use `high`, `medium` or `low` for any finding code. Remove an override to
use its default again. Report and Drush filters use the same policy. A
priority change affecting a finding requires a fresh review. These checks
do not change the conversion eligibility rules. See [content_doctor.api.php](content_doctor.api.php)
for field-specific checks and guidance using the existing hooks.

Run PHPUnit against tests/src for the independent report and markup suite.
Run tests/integration/AccessPolicyTest.php with Paragraphs, Entity Usage
and their dependencies available to exercise translated usage on save.
Include Field Guard on a compatible site to check field restrictions,
grant changes and removal. These tests run without [MCP Sentinel](https://www.drupal.org/project/mcp_sentinel).
With both provider modules available, also run
tests/integration/MapDraftTest.php for approval withdrawal, preview,
revision isolation, alias preservation and duplicate prevention.
InventoryScaleTest, InventoryResumeTest and ReportTest cover thousand-node
batches, an interrupted Drush resume and 25-item report paging.

From tests/playwright, against a site with findings and an approved
visualization candidate, run the keyboard, 320px, Help, Tour and
reduced-motion checks:

    npm install
    CONTENT_DOCTOR_BASE_URL=http://127.0.0.1:8888 npm test

## Optional audit logging and governed reads

The base module works without the [Drupal MCP Connector](https://www.npmjs.com/package/drupal-mcp-connector), [MCP Sentinel](https://www.drupal.org/project/mcp_sentinel) or [Audit Chain](https://www.drupal.org/project/audit_chain).
Both integrations are off by default. Check your site’s requirements
for access, privacy and retention before enabling either one.

- Use [Audit Chain](modules/content_doctor_audit_chain/README.md) to record completed review actions.
  You can enable logging in Drupal without MCP.
- Use the [read-only MCP tool](modules/content_doctor_mcp/README.md) to inspect a published translation for diagnostic counts.
  Enable this only on approved sites with [MCP Sentinel](https://www.drupal.org/project/mcp_sentinel) governance, a
  verified identity, explicit read permissions and a site-specific tool mapping.

Neither integration grants permissions to existing roles.

## Maintainers

- [Jeremy Michael Cerda](https://www.drupal.org/u/jmcerda)
- [Wilkes & Liberty, LLC](https://wilkesliberty.com)

GPL-2.0-or-later. [Issue queue](https://git.drupalcode.org/project/content_doctor/-/work_items).
