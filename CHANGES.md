# Changes

## 0.2.1 (2026121700)

- Fixed: sites that first installed 0.0.1 never got the `local_mcp4ccs_extract` table, so the
  `extract_pending` task failed with a database error and `mcp4ccs_file_list` / `mcp4ccs_file_read`
  returned `internal_error`. The table is now created by an upgrade step.
