# Student password authentication

The student login uses the existing student ID as the username and a separately
provisioned password. The browser never receives the Supabase service-role key.

## Edge Function

Deploy `student-auth` after creating the Supabase project:

```sh
supabase functions deploy student-auth
```

Configure these Edge Function secrets in the Supabase dashboard or with the
Supabase CLI:

- `SUPABASE_URL` — project URL.
- `SUPABASE_ANON_KEY` — publishable/anon key used for the password sign-in.
- `SUPABASE_SERVICE_ROLE_KEY` — server-only key used to look up student records
  and provision Auth users. Never put this key in frontend code or Git.
- `STUDENT_PASSWORD_ADMIN_TOKEN` — a long, randomly generated secret used only
  by the platform owner to issue or reset student passwords.

The function uses a deterministic, non-deliverable internal email derived from
the student's legacy ID to map ID + password onto Supabase Auth. The email is
not displayed to students and is not used for email delivery.

## Set or reset a student's password

Send a server-side POST request to the deployed function:

```json
{
  "action": "set_password",
  "id": "EXISTING_STUDENT_ID",
  "password": "A-long-unique-password"
}
```

Include the `x-student-admin-token` header with the configured admin token.
This action creates the Supabase Auth identity on first use, links it to
`student_profiles.auth_user_id`, or updates the password for an existing
linked identity. Passwords must be 10–128 characters. Do not put the admin
token in the website's JavaScript or send it to students.

## Student sign-in

Send a POST request with:

```json
{
  "action": "login",
  "id": "EXISTING_STUDENT_ID",
  "password": "student-password"
}
```

A successful response contains a Supabase access token and refresh token.
The client should use these tokens for authenticated student API requests.
Incorrect IDs and passwords receive the same error message.

## Rollout requirements

- Student profile rows must be imported before passwords can be provisioned.
- Provision each student with an individual temporary password and deliver it
  through a private channel. The current function supports owner-issued password
  resets; a forced first-login password-change screen still needs to be added
  to the student frontend before rollout.
- Add rate limiting / abuse monitoring at the API or hosting layer before
  public launch. Supabase Auth's own rate limits also apply.
- The existing Apps Script student API still trusts a raw ID. Do not consider
  the migration secure until student-facing requests have been moved to the
  authenticated API and the old ID-only route is no longer used.
- Teacher login is intentionally unchanged in this phase.
