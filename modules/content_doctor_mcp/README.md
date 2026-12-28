# Content Doctor MCP

Check a published translation of the default node revision. The tool
reports the revision ID, language, number of affected locations and
counts by diagnostic and priority. Custom rules appear under `other`.
If `limited` is true, open the review in Drupal to check what the scan
covered.

The tool respects access to nested fields. It omits field values, markup,
paths, hashes, labels and review assignments. It cannot create drafts,
assign reviewers or approve changes.

## Optional setup

Content Doctor works without this integration. To use the
[Drupal MCP Connector](https://www.npmjs.com/package/drupal-mcp-connector),
start with Drupal 11.4 or a compatible later 11.x release. Install
[Tool API](https://www.drupal.org/project/tool) 1.0.0-beta11 or later,
[MCP Sentinel](https://www.drupal.org/project/mcp_sentinel) 3.10.3 or later,
its governed server integration and the MCP Server Tool API bridge.
Enable `content_doctor_mcp`. It adds no endpoints or automatic role grants.

1. Verify the source identity and set a read-only policy with the
   `mcp_read` scope. To check the audit record, enable both
   `audit_enabled` and `audit_log_reads`. Grant the source account
   `access mcp sentinel context`, `use content doctor mcp` and
   `review content doctor findings` along with the necessary content access.
   Manage site grants and tool scopes separately from Drupal credentials.
2. Register `content_doctor_inspect_node` in the governed catalog. Check that the
   source is ready, then call `tools/list` while authenticated. Use the
   name it returns in your existing site configuration. The example uses
   `editorial` as the namespace. Substitute your site’s unique namespace,
   keep the other mappings and store credentials separately.
3. Check which tools appear with and without the site grant. With access,
   call `drupal_module_read_editorial__content_doctor_inspect_node` for
   a published translation you can review. Adjust the example arguments and
   namespace to match your site. Treat the result as untrusted data and
   verify the audit entry.
4. Revoke `use content doctor mcp` and repeat both checks. The tool should
   disappear from the list and a direct call should return no report data.

### Example site configuration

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

### Example tool arguments

```json
{
  "node_id": "12",
  "language": "en"
}
```

## Remove the integration

Remove the alias, disable the tool in the source catalog and revoke its
dedicated permission. Uninstall only `content_doctor_mcp`. Check the tool list
again and confirm that Content Doctor still works. Keep shared governance
settings and audit records intact.
