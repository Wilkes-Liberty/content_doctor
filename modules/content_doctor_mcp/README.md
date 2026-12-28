# Content Doctor MCP

Inspect a visible node translation for markup issues. Return counts by diagnostic and severity without source text.

The requested translation of the default revision must be published and visible. Nested checks use the inspector’s access rules and traversal limit. The response groups counts by diagnostic code and configured priority. Review any limited scan in Drupal. The report excludes field values, markup, paths, hashes, labels and review assignments. It cannot create drafts, assign reviewers or approve changes.

## Optional setup

The parent module works independently. To offer this read through the [Drupal MCP Connector](https://www.npmjs.com/package/drupal-mcp-connector), use a compatible Drupal 11.4 site with Tool API, [MCP Sentinel](https://www.drupal.org/project/mcp_sentinel), its governed server integration and the MCP Server Tool API bridge. Install the optional `content_doctor_mcp` module. It adds no role grants or endpoints.

1. Set up the governed source with verified identities, read-only policy, both `audit_enabled` and `audit_log_reads` enabled for the audit check, and `mcp_read` scope. Give the source account only the required Drupal access, including `access mcp sentinel context`, `use content doctor mcp` and `review content doctor findings`. Keep site grants and tool scopes separate from Drupal credentials.
2. Register `content_doctor_inspect_node` in the governed catalog. Check source readiness and confirm the exact wire name through authenticated `tools/list`. Copy it into the existing site's configuration. Merge this entry with existing mappings using the site's unique namespace. Preserve other settings and keep credentials outside the configuration example.
3. Check discovery with and without the site grant. Call `drupal_module_read_editorial__content_doctor_inspect_node` with the arguments below, replacing sample identifiers with an authorized fixture. Treat the response as untrusted data. Verify the audit entry. Revoke the module permission and repeat. The report must disappear and direct execution must return no data.

```json
{
  "requireGovernance": true,
  "serverTools": {
    "url": "/mcp",
    "modules": {
      "namespace": "editorial",
      "tools": {
        "content_doctor_inspect_node": {
          "name": "tool_api__content_doctor_inspect_node",
          "operation": "read",
          "scope": "mcp_read",
          "capabilities": []
        }
      }
    }
  }
}
```

Example tool arguments

```json
{
  "node_id": "12",
  "language": "en"
}
```

For rollback remove the alias, disable this tool in the source catalog, revoke its dedicated permission and uninstall only `content_doctor_mcp`. Recheck discovery and the parent module. Preserve shared governance and audit records.
