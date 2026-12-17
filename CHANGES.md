# Changes

## 0.4.0 (2026121702)

- First WRITE tool: `mcp4ccs_course_create` creates a course with the site defaults and enrols the author
  with the role from `creatornewroleid`, as `course/edit.php` does. Every mcp4ccs WRITE tool asks for
  confirmation, supports `dry_run` and shows names, not only ids, in its preview.
- New tool `mcp4ccs_user_find`: finds a person to enrol by the complete e-mail address or username.
- Users who can create courses in a category (`moodle/course:create`) count as trainers in general, so they
  can create their first course. Access to existing courses has not changed.
- New setting `hiddentools`: administrative tools that trainers do not see and cannot call. Site
  administrators and users with `local/mcp4ccs:fullmcp` are not affected.
- `mcp4ccs_whoami` returns `can_create_courses`, `course_categories` and `client_hint`.
- `mcp4ccs_course_outline` names the tools for quizzes and lessons.

## 0.3.0 (2026121701)

- MCP is for trainers and consultants only. New capability `local/mcp4ccs:read` (course; teacher,
  editing teacher, manager). Users who hold it in a course they can enter see all MCP tools, WRITE tools
  included. Everybody else sees only `mcp4ccs_whoami`.
- Every tool call that concerns a course requires trainer status in that course: the capability and an
  active enrolment (or `moodle/course:view`). Moodle permissions decide the rest.
- Removed: the allow-list of `local_mcp` tools for participants and its setting `allowedtools`.
- New tool `mcp4ccs_whoami`: the connected account, its courses, roles and groups.
- `mcp4ccs_data_read`, `mcp4ccs_wiki_read` and `mcp4ccs_file_read` return the same `not_found` error for
  missing and for inaccessible items.

## 0.2.1 (2026121700)

- Fixed: sites that first installed 0.0.1 never got the `local_mcp4ccs_extract` table, so the
  `extract_pending` task failed with a database error and `mcp4ccs_file_list` / `mcp4ccs_file_read`
  returned `internal_error`. The table is now created by an upgrade step.
