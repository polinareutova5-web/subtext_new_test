# Student cabinet: Supabase cutover implementation

The student-facing pages in this repository now target Supabase Edge Functions. They no longer call the legacy Google Apps Script URL:

- `index.html` authenticates students with ID + password using `student-auth`.
- `lk.html` loads `supabase-client-config.js` and `subtext.js`.
- `subtext.js` sends authenticated requests to `student-api`.
- `teacher.html` and `teacher-login.html` intentionally remain on the legacy Apps Script API for the separate teacher-cabinet migration.

The public frontend configuration file contains placeholders only. It must be filled with the Supabase **Project URL** and **publishable/anon key**. Never put the service-role key in frontend code.

## Apply migrations

Apply migrations in numerical order:

```text
001_initial_schema.sql
002_legacy_compatibility.sql
003_catalog_schedule_booking.sql
004_course_aliases_and_indexes.sql
005_student_write_hardening.sql
006_student_shop_and_storage.sql
007_student_first_login_password.sql
008_student_auth_rate_limit.sql
```

Do not run the importer against production until the teacher/student/course ownership map is approved and a staging dry-run has been reviewed.

## Configure frontend

Edit `supabase-client-config.js`:

- `url`: Supabase Project URL.
- `anonKey`: Supabase publishable key (or legacy anon key).

These values are public client configuration. Do not paste a service-role secret here.

## Deploy Edge Functions

Install and authenticate the Supabase CLI, link the correct project, then deploy:

```bash
supabase link --project-ref YOUR_PROJECT_REF
supabase functions deploy student-auth --no-verify-jwt
supabase functions deploy student-api --no-verify-jwt
```

The functions validate the student's bearer token themselves. The student API uses the authenticated user's JWT for booking and purchase RPC calls, and uses the service role only inside the server function after verifying the token and resolving the student's own profile.

Set the production website origin as an Edge Function secret. Use the exact origin including scheme, without a trailing slash:

```bash
supabase secrets set ALLOWED_ORIGINS=https://YOUR-STUDENT-SITE.example
```

If the site uses more than one legitimate origin, use a comma-separated list.

## Student password provisioning

The `student-auth` function supports the server-side `set_password` action. It requires the `STUDENT_PASSWORD_ADMIN_TOKEN` secret and the `x-student-admin-token` header. Generate a long random token and keep it outside the repository:

```bash
supabase secrets set STUDENT_PASSWORD_ADMIN_TOKEN=YOUR_LONG_RANDOM_SECRET
```

A provisioned password is treated as temporary. The student must change it on first login. The database flag is checked by `student-api`, so hiding the password form in the browser is not the only enforcement. Login attempts are rate-limited by a database-backed counter using a hash of the IP + student ID, with an eight-attempt window and a 15-minute cooldown.

Do not commit a list of student passwords or the admin token. Passwords should be delivered to students privately.

## Support email notifications

Student support messages are stored in `support_messages` for every active teacher linked to that student, preserving the shared first-responder queue model. The function can also email `subtextschool@gmail.com`.

For email delivery, configure a Resend API key and a sender address on a domain verified in Resend:

```bash
supabase secrets set RESEND_API_KEY=YOUR_RESEND_API_KEY
supabase secrets set SUPPORT_EMAIL_FROM="Subtext <support@YOUR_VERIFIED_DOMAIN>"
```

Without these optional secrets, support messages are still saved in Supabase but no email is sent. Do not use the Resend onboarding sender for production delivery to arbitrary recipients.

**Teacher-cabinet integration caveat:** the existing teacher cabinet still reads its support queue and homework from Google Sheets. Moving student writes to Supabase means those new records will not automatically appear in the old teacher cabinet. Before enabling real students, either migrate the teacher support/homework views or build a controlled bridge. The student UI must not be pointed at production until this is resolved and tested.

## Current action coverage in student-api

Implemented: cabinet aggregate read, notifications read/mark-read, support read/send (including broadcast to each active teacher), individual and group slot reads/bookings, shop purchase RPC, and homework submission with private Storage upload (10 MiB cap).

The dashboard response is shaped to match the existing `subtext.js` expectations. Some legacy fields do not yet exist in the new schema (for example, live lesson join URLs and exact legacy timetable strings); they require import/schema mapping before parity can be claimed.

## Safe rollout checklist

- [ ] Set the real project URL and public key in `supabase-client-config.js`.
- [ ] Apply migrations 001–008 to the intended Supabase project.
- [ ] Deploy both Edge Functions and configure secrets.
- [ ] Import and verify student profiles and enrolments.
- [ ] Provision temporary passwords privately.
- [ ] Resolve the teacher-cabinet visibility bridge for support and homework.
- [ ] Test with two separate student accounts and two teachers.
- [ ] Verify no student can read another student's data or call another student's booking actions.
- [ ] Verify email delivery and support queue behavior.
- [ ] Only then publish this repository's student pages to its new hosting.
