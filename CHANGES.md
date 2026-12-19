# Changes

## 0.12.0 (2026121900)

- Wiki as a knowledge base. `mcp4ccs_wiki_list` returns a table of contents: for each page the summary (first
  paragraph, up to 300 characters), the titles of the wiki pages it links to (and missing ones), its length
  and last change; paginated (`offset`, `limit`, default 100 pages) and filtered by `groupid`.
- New `mcp4ccs_wiki_search`: words in page titles and text, ignoring case and Polish diacritics; title hits
  first, then the number of hits; a fragment of about 200 characters around the first hit. No index: up to
  500 pages per call.
- `mcp4ccs_wiki_read` reads up to 10 pages at once (`pages`: titles or pageids) and returns Markdown by
  default (headings, lists, tables, bold, italic, links, wiki links as `[[Title]]`), at most 30 000
  characters per call. `format: html` keeps the former output. The source format of a page is now
  `source_format` (was `format` with `include_html`).
- `mcp4ccs_wiki_save_page` accepts Markdown (`content_format: markdown`), stored as HTML through
  `markdown_to_html()`; `[[Title]]` links keep working.
- `mcp4ccs_course_outline` points wiki readers to the search (`read_with.hint`).
- `mcp4ccs_course_create` forces the course language to `pl` by default when the pack is installed and the
  creator may force a language; new `lang` parameter.

## 0.11.0 (2026121805)

- New `mcp4ccs_deepengage_create`: adds DeepEngage (e-mail reminders) to a course section, always hidden,
  with the trigger `section_available`. Section by number or name; timers as `{value, unit}` in hours or
  days; templates by id or exact subject, in order. The preview shows the course, section, timers, template
  subjects, statistics mode, the number of learners to remind and that reminders start only after unhiding.
- The DeepEngage tools need mod_deepengage 0.1.2 (2026121800) or later, which holds reminders back while the
  activity or its section is hidden. With an older module both tools are left out and `tools_health` stays ok.
- `mcp4ccs_deepengage_templates` lists every template with `language_fallback: true` when none fits the
  course language.
- `mcp4ccs_course_outline` marks DeepEngage with `content_note` instead of `read_with`.
- Activity creation tools can take the section by name and fix the visibility (used by DeepEngage only).

## 0.10.0 (2026121804)

- New `mcp4ccs_deepengage_templates`: the DeepEngage e-mail templates that fit the course language (or all
  of them with `all_languages`): id, name, subject, language and the first 300 characters of the body as
  plain text. Trainers of the course only. Registered only when mod_deepengage is installed and enabled.
- The provider leaves out every tool with a static `available()` that returns false, so `tools_health`
  counts the same tools as `tools/list` with and without optional modules.
- `mcp4ccs_deepengage_create` is not added: mod_deepengage 0.1.1 sends reminders from a hidden activity
  and from a hidden section (see `deepengage_reminders_test`). It waits for a module fix.

## 0.9.0 (2026121803)

- New `mcp4ccs_scorm_read`: SCORM structure from the parsed imsmanifest.xml (organizations and SCOs in order)
  and the text of the HTML files of the package, without scripts and styles, paginated. External and AICC
  packages return the description and the source only. JavaScript data of authoring tools is not read.
- New `mcp4ccs_lesson_read`: a whole Lesson in one call, pages in navigation order with text, answers,
  responses, scores, correct answers and jumps named by page title.
- `mcp4ccs_h5p_read` keeps only text for a person: fields are chosen by the semantics.json of each library
  (packaged or deployed); select, boolean, number and UI strings are dropped. Without semantics a list of
  technical keys is skipped. With `include_answers`, correct answers are marked `[correct]`.
- `mcp4ccs_course_outline` points SCORM and Lesson activities to the new tools.
- Headings keep their letter case in text returned by mcp4ccs tools.

## 0.8.0 (2026121802)

- `mcp4ccs_whoami` returns `tools_health` to trainers: the mcp4ccs tools expected on this site, how many
  local_mcp registered in the current request and, for each missing tool, the error class and a short
  message without file paths. It shows the failure of M12, which only reached the server error log.
- The provider builds each tool on its own, so a tool that fails to build no longer removes the others.
- SPEC: guidance for skills that build courses through the connector, and the postponed plan tool with
  the reasons.

## 0.7.0 (2026121801)

- New WRITE tool `mcp4ccs_data_create`: a Database activity with fields of the types text, textarea,
  number, url, date, menu, radiobutton, checkbox and multimenu, added as on the fields page. Default
  templates, optional approval of entries.
- New WRITE tool `mcp4ccs_data_add_entry`: one entry by the path of the entry form, with checks of required
  fields, numbers, addresses, dates and options, and the group rules of the form.
- New WRITE tool `mcp4ccs_wiki_create`: a collaborative or individual Wiki with HTML pages, optionally with
  the content of the start page.
- New WRITE tool `mcp4ccs_wiki_save_page`: creates a page or saves a new version of it. Edits need the
  version that was read (`page_changed` otherwise) and are refused while another person edits the page
  (`page_locked`). In individual wikis only the caller's own wiki is written.
- `mcp4ccs_wiki_read` returns the page version and, with `include_html`, the HTML source.
- `mcp4ccs_folder_create` tells the model that files go as Base64 and should stay within a few MB.

## 0.6.0 (2026121800)

- New WRITE tool `mcp4ccs_folder_create`: a Folder with files, in the file format of `resource_create_activity`.
- New WRITE tool `mcp4ccs_supervideo_create`: a Super Video activity for a Vimeo (also private links) or
  YouTube address, optionally complete after watching a percentage. Registered only with `mod_supervideo`.
- New WRITE tool `mcp4ccs_course_completion_set`: the activities required to complete the course. Replaces
  the activity conditions only; refused while the conditions are locked by completion data.
- Every `mcp4ccs_*` tool with a course parameter accepts `shortname` instead of `courseid` and shows the
  course (`id`, `shortname`, `fullname`) in its result.
- `mcp4ccs_grading_queue`: the groups of each participant that the grader may see.
- Hidden tools: the default list always applies. New settings `hiddentools_extra` (more hidden tools) and
  `hiddentools_shown` (default tools to show) replace `hiddentools`, which the upgrade migrates.

## 0.5.0 (2026121703)

- New WRITE tool `mcp4ccs_rubric_create`: creates the rubric of an assignment and makes it the grading
  method. Never replaces an existing rubric or marking guide. The preview shows the criteria, the points and
  how Moodle turns them into the assignment grade.
- New WRITE tool `mcp4ccs_rubric_grade`: grades a submission with the rubric through `assign::save_grade()`,
  the path of the grading form, with or without marking workflow. Refuses when the submission has changed
  since it was read (`expected_timemodified`). The preview shows the grade it replaces.
- New tool `mcp4ccs_grading_queue`: submissions that need grading in all assignments of a course, oldest
  first, with the grading method and marking workflow, respecting separate groups.
- `create_course` and `bulk_create_courses` from `local_mcp` are hidden from trainers by default, because
  they do not enrol the author. Sites that already saved `hiddentools` must add both names by hand.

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
