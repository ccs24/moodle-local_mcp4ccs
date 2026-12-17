# Changes

## 0.3.0 (2026121701)

- MCP is for trainers and consultants only. New capability `local/mcp4ccs:read` (course; teacher,
  editing teacher, manager). Users who hold it in any course see all MCP tools, WRITE tools included;
  Moodle permissions decide what they can do. Everybody else sees only `mcp4ccs_whoami`.
- The `mcp4ccs_*` content tools require `local/mcp4ccs:read` in the course they are called for.
- Removed: the allow-list of `local_mcp` tools for participants and its setting `allowedtools`.
- New tool `mcp4ccs_whoami`: the connected account, its courses, roles and groups.
- `mcp4ccs_data_read`, `mcp4ccs_wiki_read` and `mcp4ccs_file_read` return the same `not_found` error for
  missing and for inaccessible items.

## 0.2.1 (2026121700)

- Fixed: sites that first installed 0.0.1 never got the `local_mcp4ccs_extract` table, so the
  `extract_pending` task failed with a database error and `mcp4ccs_file_list` / `mcp4ccs_file_read`
  returned `internal_error`. The table is now created by an upgrade step.
