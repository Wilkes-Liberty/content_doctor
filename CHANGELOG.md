# Content Doctor changes

## 1.0.0-alpha3

Filtered results now link directly to each matching translation the reviewer can access. Opening a translation preserves the report filters.

Rebuild Drupal caches after updating. The update requires no new permissions or configuration. See [issue #1](https://git.drupalcode.org/project/content_doctor/-/work_items/1) for the remaining work.

## 1.0.0-alpha2

Filter diagnostics by severity, category and revision. Review assignments and rescans per translation. Extend checks with rule plugins. Field Guard restrictions apply to protected fields. Optional Entity Usage results are checked against accessible, current references.

The base module works without MCP, Sentinel or Audit Chain. On compatible
Drupal 11.4 sites, the optional read-only MCP tool requires MCP Sentinel.
The separate Audit Chain observer works without a connector. Both features
are disabled by default. See the [setup instructions](README.md).

### Upgrading from alpha1

Back up the site and test the upgrade on a copy. Run the normal Drupal
database updates and rebuild caches. Review any new permissions before
assigning them. No additional feature needs to be enabled on upgrade.

Review access to titles and individual fields. Rescan affected translations after changing diagnostic priorities or field access.

This is a prerelease for testing. Keep a matching database and code
snapshot for rollback. Remove new feature configuration and references
before removing supporting code.
