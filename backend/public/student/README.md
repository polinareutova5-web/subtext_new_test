# Student UI staging copy

This folder is an isolated migration copy of the existing student UI. The root `index.html`, `lk.html` and `subtext.js` remain unchanged, so the current production-facing files are not switched.

## What changed

- `index.html`: same markup and styling; login and first-password-change requests use the PHP API and same-origin session/CSRF cookies.
- `lk.html`: same cabinet markup and styling; loads the staging `subtext.js` and no longer loads Supabase configuration.
- `subtext.js`: rendering and interaction code copied from the existing cabinet; only the API/session adapter and initial auth guard are changed.
- `contest.html`: copied unchanged; its existing contest integration still uses the legacy Apps Script service.
- `teacher-portal.html`: explains that the teacher portal remains separate until its compatibility/authentication phase.

The staging UI calls `../api/index.php`. Deploy this folder only alongside the PHP API in a separate staging document root/subdomain. Do not replace the current production site with this copy until all course data is staged, the teacher compatibility bridge is complete, visual regression checks pass, and the owner explicitly approves cutover.

No production HTML, CSS, DNS, Apps Script deployment, or live database was changed.
