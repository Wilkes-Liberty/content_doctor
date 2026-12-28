# Content Doctor

I use Content Doctor to find stored markup and review repairs without running
text filters, fetching embedded URLs or displaying the original code.

## Site builder walkthrough

With core Help enabled, open **Help → Reviewing stored content safely**
(`/admin/help/topic/content_doctor.setup`). The walkthrough explains setup,
access and verification. The instructions below also work without Help.

## Start a review

1. Enable Content Doctor and grant **Review Content Doctor findings** to
   trusted reviewers. No roles receive permissions during installation.
2. Open **Content → Content Doctor**. Each page scans up to 25 accessible
   nodes, their viewable translations and directly referenced paragraphs. Narrow the title search or select a
   finding. The finding filter applies within each page of results.
3. Open a review to see affected fields, item numbers, languages and suggested
   next steps. Use the normal edit form for manual corrections.
4. Run diagnostics again after the reviewed revision is published.

The report inspects stored formatted text, summaries and long plain text.
It checks scripts, event attributes, embedded resources, styling, processing
instructions, insecure URLs and missing image alternatives. Some legitimate
content triggers findings. An empty report does not certify safety or
accessibility. Use Drupal's text formats and output escaping independently.

## Guided map replacement

To enable map previews, install and enable
[Visualizations](https://www.drupal.org/project/visualizations),
[ArcGIS](https://www.drupal.org/project/arcgis) and Content Moderation.

- Approve the public map in **Configuration → Media → ArcGIS**.
- Add an empty Visualization field to the content type and place its
  formatter on the display. Configure a non-default, unpublished draft state
  with the machine name draft.
- Grant **Create Content Doctor drafts** along with report access to selected
  editors. They also need ordinary page and field access, access to the
  original text format and permission to transition to draft.

The guided path accepts one standalone iframe pointing directly to an
approved web map. It retains the destination as a link in the original field.
Applications, custom query parameters, multiple frames, other active markup,
translations and pending revisions require manual review.

Compare the published source summary and proposed draft side by side.
On narrow screens, the published summary appears first. Open the published
page separately to compare its layers and tools. Cancel if readers would
lose a feature they need. If the source changes, reload and review it again.

Enter a text alternative, preview the approved viewer and choose whether to
save a draft. Opening the map contacts the external provider. The original
frame is never loaded. The save checks current permissions, approval and
revision identity. Published content and its URL must stay unchanged.
Review the new revision through the site's editorial workflow. Discard or
revert it there if needed.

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

## Extend and test

See content_doctor.api.php for adding site rules and guidance. Keep checks
local and return stable codes. Never include a field value in a label or log.

Run PHPUnit against tests/src for the independent report and markup suite.
With both provider modules available, also run
tests/integration/MapDraftTest.php for approval withdrawal, preview,
revision isolation, alias preservation and duplicate prevention.

## Maintainers

- [Jeremy Michael Cerda](https://www.drupal.org/u/jmcerda)
- [Wilkes & Liberty, LLC](https://wilkesliberty.com)

GPL-2.0-or-later. [Issue queue](https://git.drupalcode.org/project/content_doctor/-/work_items).
