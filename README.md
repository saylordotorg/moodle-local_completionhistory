# Saylor SIS Integration (`local_completionhistory`)

[![Moodle Plugin CI](https://github.com/saylordotorg/moodle-local_completionhistory/actions/workflows/moodle-plugin-ci.yml/badge.svg)](https://github.com/saylordotorg/moodle-local_completionhistory/actions/workflows/moodle-plugin-ci.yml)

The Moodle half of the link between this site and the Saylor SIS. It exposes a deliberately narrow
server-to-server surface — nineteen web service functions covering account provisioning, enrolment
and unenrolment, single sign-on, initial password setup, whitelisted profile corrections,
certificates, courses and programmes — and it keeps the records that surface reports on: a durable
academic-history ledger with grade snapshots, exam-attempt audit data, course-replacement mappings,
and a transactional outbox the SIS drains.

## Why the component is still `local_completionhistory`

The ledger came first and named the plugin; the integration is now the larger half, so the
**displayed** name is "Saylor SIS Integration". The frankenstyle component deliberately did not
follow it, and the repository is named for the component, following Moodle's
`moodle-<frankenstyle>` convention so hosts and tooling can derive one from the other.

In Moodle a component name is not a label. It is the key for nine database tables, twelve
capabilities, nineteen web service functions, every `config_plugins` row, and the observer, hook and
task registrations — and there is no supported way to change it. A renamed component is a *new*
plugin: Moodle runs `db/install.xml`, creates empty tables, and offers to uninstall the old plugin,
which drops the academic ledger. `db/upgrade.php` cannot bridge the gap, because it is keyed to the
old component too.

So the name stays until there is an independent reason to migrate the data — splitting the ledger
from the integration would be one. Renaming for the label alone would put the record of record, the
production web service token, and twelve capability grants at risk to fix a word.

Two names inside the plugin did not follow the display name either, and both say so where they
live: the `'Completion History SIS'` external service in `db/services.php` — renaming that key
deletes the production token on the next upgrade, so it is a token rotation rather than an edit —
and the `completionhistory:*` capability strings, whose grants have been missed twice and fail
silently.

## Requirements

- Moodle 4.5 through 5.2 — every one of these is exercised in CI, at the lowest and highest PHP version that Moodle release supports, on PostgreSQL and MariaDB (see `.github/workflows/moodle-plugin-ci.yml`)
- PHP 8.1+ (8.2+ for Moodle 5.0 and 5.1, 8.3+ for Moodle 5.2, as Moodle itself requires)
- Optional for the core ledger: `enrol_programs` and Moodle Workplace certificate tooling
- No longer required: `enrol_programs`. Since 0.7.0 provisioning creates the account only, and programme membership is a fact the SIS owns

## Installation and upgrade

1. Install this directory as `local/completionhistory`.
2. Visit **Site administration > Notifications** or run the standard Moodle CLI upgrade.
3. Review the settings under **Plugins > Local plugins > Saylor SIS Integration**.
4. If the SIS service is used, update its dedicated role for the capabilities described below. New integration capabilities intentionally have no archetype grants.
5. Verify the grant took, from the Moodle root:

   ```bash
   php local/completionhistory/cli/check_service_capabilities.php
   ```

   This is not optional politeness. Step 4 has been missed twice, and because the capabilities are `'archetypes' => []` the site reports nothing: the upgrade succeeds, the service is registered, the token is valid, and every call returns `nopermissions`. On 2026-08-24 only the *write* endpoints were ungranted, so the reads kept working and the outage surfaced two days later as a student who could not open a course she had just enrolled in.

Database and cached service/event changes are applied through `db/install.xml`, `db/install.php`, and `db/upgrade.php`. Do not deploy updated files without completing the Moodle upgrade.

## Configuration

| Setting | Default | Description |
|---|---:|---|
| Enable plugin | On | Master switch, enforced by browser, AJAX, task, observer, and external entry points |
| Auto-capture completions | On | Capture `course_completed` events |
| Capture grade snapshots | On | Store the course-total grade with an achievement |
| Backfill batch size | 1000 | Completion rows scanned per backfill batch |
| Enable purge audit | On | Record relevant completion purge events |
| Enable user achievements page | On | Show the learner-facing achievement page |
| Artifact storage mode | None | Controls certificate/artifact references |
| Replacement notification | Badge | Learner-facing replacement-course behavior |
| Anonymize on user deletion | Off | Automatically anonymize academic records on the core deletion event |
| Enable SIS outbox | Off | Create denormalized achievement messages for SIS synchronization |
| Source site | Site URL | Stable source identifier included in SIS achievement payloads |

### A final exam in parts

A program course's final exam can be split across several quizzes, one per unit, say (Course exam
configuration → Part 2 quiz, Part 3 quiz, and so on). The program final quiz is part 1 and the others are parts
2, 3 and so on. Every part is tracked: the observer and the exam backfill record its attempts, each
attempt row carries its `exam_part` (0 for an exam that is one quiz), and attempt numbers and the
attempt limit count each part's attempts on their own. Saving the parts gives attempts already
recorded their part and renumbers them. `get_flagged_attempts` returns `exam_part`, so the SIS can
take a best attempt per part. The feed pages on an attempt's submission time, so attempts the SIS has
already read pick up a changed part on its next full re-read (its weekly restart sweep, or a restart
sync), not on the next incremental one: set the parts before a course's attempts are read where you can. Granting fresh attempts (`grant_exam_attempts`) still overrides part 1
only.

### Question banks, course contents and exam takers (0.14.0)

Three reads for the SIS, all in the **Completion History SIS** service:

- `get_question_bank` pages through the question banks of given courses: the course's own bank (the
  course context before Moodle 5.0, question bank activities from 5.0) and any quiz's own bank. One row
  per question bank entry, as its latest version: entry id, version and status, name, type, category
  path (as Moodle's XML export writes it), plain question text and default mark. **No answers, feedback
  or hints.** Question text is exam content, so this read needs `local/completionhistory:readquestionbank`
  as well as `:integrate`: grant it to the SIS role after the upgrade, or the live check reports the
  service account as partly provisioned.
- `get_course_contents` returns given courses' sections and activities: type, name, link, visibility,
  restrictions, completion tracking, whether graded, and when added. No learner data.
- `get_exam_takers` returns the name and email of given users, **only those with a recorded exam
  attempt**, so the SIS can name entrance-exam takers who have not applied. Any other account is left
  out.

### Course management (0.15.0)

Four functions let the SIS Courses page create, edit, hide and delete courses, all in the
**Completion History SIS** service and all needing `local/completionhistory:managecourses` as well
as `:integrate`:

- `create_course` makes a course from a full name, short name, idnumber, category, visibility and
  plain-text summary, with the site's default course settings. The idnumber is required, because the
  SIS files programs, completions and exams under it.
- `update_course` changes only the fields it is sent. Hiding a course is `visible = false`, which
  keeps every enrolment, grade and attempt.
- `get_course_usage` counts what has used a course: enrolments of any status, grades, quiz
  attempts, course completions, and this plugin's ledger and exam attempt rows. Counts only.
- `delete_course` deletes a course **only when all of those are zero**, checked at the moment of
  the delete. The caller must also send the course's idnumber (or its short name when it has none),
  so a wrong id cannot delete a different course. A course anyone has used can only be hidden.

Until `:managecourses` is granted to the SIS role, the live check reports the service account as
partly provisioned. To leave course management off on a site, pass
`--optional=local/completionhistory:managecourses`.

### Activity completion (0.16.0)

`get_activity_completion` sends the SIS each learner's completion state in each activity: one row per
`course_modules_completion` record, with the course module id, module type, state (0 incomplete,
1 complete, 2 passed, 3 failed), whether a teacher overrode it, the activity's current tracking mode
and when the state changed. It is the detail behind `get_course_progress`'s percentage. It sends no
names: the SIS joins each row to the activity it read from `get_course_contents`.

It is in the **Completion History SIS** service and needs only `:integrate`, so nothing new has to be
granted after the upgrade. It pages on (`timemodified`, `id`) and holds back the last two minutes,
like the progress feed. Moodle deletes completion rows when a course is reset or an activity's
completion rules are unlocked and changed. A deleted row leaves no trace a cursor can follow, so the
SIS reconciles those on its periodic full re-read.

### Review links and site administrators (0.17.0)

`get_flagged_attempts` now sends `quiz_attemptid` on each exam attempt: Moodle's `quiz_attempts.id`,
so the SIS can link staff straight to that attempt's review page (`mod/quiz/review.php`). It is
resolved on (quiz, user, timefinish = timetaken), the same key `get_question_attempts` uses, and is
null when the quiz attempt no longer exists. Moodle still decides who may open the review.

`get_user_activity` now sends `siteadmin` (1 or 0) for each user. The SIS refuses to sign a Moodle
site administrator in to a student record, and a passkey sign-in has no Moodle token to learn that
from, so it reads it here.

No schema change and no new capability: both functions are already in the **Completion History SIS**
service under `:integrate`.

### Course activity dates (0.18.0)

The SIS staff record requests `get_user_inprogress_courses` with `includedates=1`. Each course
then includes two Unix timestamps. `timestarted` is the earlier of the learner's first course
view in the retained standard log and Moodle's recorded completion start, using whichever is
available. Visits made through “Log in as” are excluded from the first-view lookup. `timeaccess`
is the learner's last access to that course in `user_lastaccess`. Zero means the date is unknown.

Omitting `includedates` preserves the original response and skips the log lookup.

### Course certificate revocation (0.19.0)

The **Completion History SIS** service adds `local_completionhistory_revoke_course_certificate`.
On the primary degree site, run the Moodle upgrade and grant the integration role
`local/completionhistory:revokecertificates` in addition to `local/completionhistory:integrate`.
The account needs access to each relevant course (`moodle/course:view` for a service account
without enrolment), `tool/certificate:issue` and access to the learner's tenant.
Limit course permissions to the courses where staff may revoke certificates.
Keep the account on learn.saylor.org read-only. Sites that intentionally withhold the new grant
from an integration account can run the capability check with
`--optional=local/completionhistory:revokecertificates`.

The caller supplies the achievement UUID, original Moodle user and course IDs and certificate
code. The plugin resolves the issue locally and calls the certificate manager's revoke operation.
Its observer records the withdrawal and queues the updated achievement for the SIS. A retry can
confirm an earlier withdrawal from the revision history without affecting a replacement certificate.
No schema change or token rotation is needed.

## Security model

The bundled **Completion History SIS** external service keeps its original name, which is now neither the component nor the displayed plugin name. That is deliberate: Moodle matches services on their name and deletes any it cannot find, tokens first, so renaming it is a token rotation rather than an edit — see the note in `db/services.php`. It is disabled and restricted to explicitly authorized users by default. Use a dedicated, non-human service account and a dedicated system role. Do not use an administrator account or grant broad core capabilities to the service account.

`local/completionhistory:integrate` permits the curated integration reads and outbox acknowledgements. Grant the following additional capabilities only when that operation is required:

| Capability | Purpose | Default grant |
|---|---|---|
| `local/completionhistory:viewcertificates` | Read a learner's issued certificates | None |
| `local/completionhistory:revokecertificates` | Revoke the certificate linked to a matching course achievement on the primary degree site | None |
| `local/completionhistory:provisionusers` | Create learner accounts | None |
| `local/completionhistory:resetpasswords` | Complete the one-time initial password flow | None |
| `local/completionhistory:createloginkeys` | Mint short-lived learner SSO keys | None |
| `local/completionhistory:updateprofiles` | Change the six whitelisted learner contact fields, and write the SIS field mapping (ID number, other standard fields, custom profile fields) to learner accounts | None |
| `local/completionhistory:enrolusers` | Create manual learner enrolments, and suspend the ones it created | None |
| `local/completionhistory:grantattempts` | Give a learner a fresh set of program final exam attempts through a per-user quiz override (SIS course reset, SIS-264) | None |
| `local/completionhistory:readquestionbank` | Read course question banks: question names, categories, plain question text and marks, never answers or feedback (`get_question_bank`, SIS-271) | None |
| `local/completionhistory:managecourses` | Create, edit and hide courses, and delete a course nobody has used (`create_course`, `update_course`, `get_course_usage`, `delete_course`) | None |
| `local/completionhistory:runbackfill` | Queue a backfill or grade refresh for cron and read its result (`request_backfill`, `get_backfill_run`); also opens the **Backfills** admin page | None |

The initial-password endpoint is not a general reset API: it accepts only active, confirmed local manual-auth learner accounts created by this integration, carrying both Moodle's force-change marker and a plugin marker bound to their original credential. It enforces the site password policy and consumes both markers after one successful call. Changing a password through Moodle also invalidates the plugin marker. Email identity lookups reject duplicate/ambiguous addresses.

Security upgrade: accounts created before 0.8.2 have no verifiable initial-setup marker. Pending welcome links for those accounts must use Moodle's **Forgot password** flow instead. The upgrade deliberately does not authorise existing force-change accounts: that preference is also used for ordinary administrative password resets.

SSO keys are IP-bound, single-use, scoped to this plugin, and valid for 60 seconds. Both minting and consumption refuse administrators, managers, teachers, and other staff-role accounts, including student-based roles with effective staff permissions granted in a course or activity. The consumer will not replace an already authenticated session belonging to another user.

Browser mutations require POST plus a valid session key. SIS-only functions are not AJAX-callable. Bulk external requests and snapshot responses have defensive ceilings. Use HTTPS, restrict and rotate web-service tokens, and apply network restrictions supported by the hosting platform.

## Privacy

The Privacy API provider declares and exports achievement snapshots, program associations, exam attempts, outbox copies, purge-audit data, and saved table preferences. It also declares the Saylor SIS as an external data location.

On an approved erasure request, direct identifiers are removed from achievements and exam attempts, queued/sent outbox copies are rewritten, delivery errors are cleared, and user-specific purge-audit rows are deleted. Course, date, grade, and assessment data remain as anonymized institutional academic records. The automatic core `user_deleted` behavior is controlled separately by the **Anonymize on user deletion** setting and should be chosen according to institutional retention policy.

Deduplication uses a plugin-specific 256-bit secret and HMAC-SHA-256 so a retained hash cannot be reversed by enumerating Moodle user IDs. The secret is generated on installation/upgrade and is not exposed as an admin setting.

Data already delivered to an external SIS is outside Moodle's erasure boundary and must be handled under that system's retention and data-subject procedures.

## Backfill and audit

Run commands from the Moodle root:

```bash
php local/completionhistory/cli/backfill_achievements.php --dry-run
php local/completionhistory/cli/backfill_achievements.php --verbose
php local/completionhistory/cli/backfill_achievements.php --userid=42
php local/completionhistory/cli/audit_achievements.php
php local/completionhistory/cli/reconcile_anonymization.php --dryrun
```

### Without a command line

A hosted site may give you no shell. **Site administration > Plugins > Local plugins > Backfills** (capability `local/completionhistory:runbackfill`) runs the same jobs through cron, and the SIS can ask for them with `local_completionhistory_request_backfill` and read the result with `local_completionhistory_get_backfill_run`:

| Job | What it does |
|---|---|
| Missing completions | Ledger rows for completions that have none (`backfill_achievements.php`, every completion rather than one batch) |
| Missing exam attempts | Finished attempts on tracked exam quizzes that were never recorded (`backfill_exam_attempts.php`). The SIS needs a full exam re-scan afterwards |
| Refresh grades and pass flags | The newest ledger row for each learner and course brought into line with the gradebook course total, through the same correction history as a regrade. Run it after setting a course's **Grade to pass**: Moodle does not regrade for a new pass mark, so nothing else revises earlier completions |

**Preview** counts without writing; **Run** writes. A job runs on the next cron run, one at a time per job: asking again while it is queued or running shows the existing run.

The completion-ledger reconciliation task runs daily. Outbox processing and deleted-user reconciliation tasks ship disabled and must be enabled deliberately in Scheduled tasks.

## Checking the integration after a deploy

Two checks keep the capability story honest, because it is told in three places that drift apart: the `require_capability` calls in `classes/external/`, the `capabilities` metadata in `db/services.php`, and the grant table above.

```bash
# On the site, after the upgrade. Does the service account still hold what it needs?
php local/completionhistory/cli/check_service_capabilities.php

# On the source tree, no database needed. Do the three sources agree?
php local/completionhistory/tests/static/check_service_capability_declarations.php
```

Every script in `tests/static/` runs against the source tree alone and is part of CI. `check_phpdoc_params.php` fails on any function whose docblock does not document exactly its parameters — the check Moodle's PHPDoc tool would make, without needing an installed Moodle.

The live check reads the capabilities the upgrade **registered**, not the ones on disk, and reports any disagreement between the two in either direction — a function declared but not registered, one still served after being removed, or a changed capability list. Editing `db/services.php` without bumping `version.php` re-registers nothing and leaves the site enforcing a definition no file describes any more. It also flags a disabled service, an enabled service no account can call, a suspended service account, a token whose account is missing from a restricted service's authorised list, and an account with no usable `webservice/*:use` transport.

Other installed plugins may explicitly contribute functions to this service, such as the proctoring SIS summaries. The check accepts those only when the contributing plugin's current `db/services.php` declares that exact function for `completionhistory_sis`; attaching a function in the database alone does not authorise it.

**A narrow service account is not a broken one.** The security model above grants each capability only when the operation is required, so coverage is judged one function at a time:

| the account holds | verdict |
|---|---|
| none of a function's capabilities | not provisioned for it — reported, not failed |
| all of them | fine |
| some but not all | **failure** — it reaches the endpoint and is refused at the last check |

That middle case is the shape of both outages. A site that grants only `viewcertificates` passes cleanly; an account that holds `:integrate` but not `:enrolusers` does not. Where a gap in an otherwise fully-provisioned account is deliberate, name it once:

```bash
php local/completionhistory/cli/check_service_capabilities.php     --optional=local/completionhistory:resetpasswords
```

and it is reported as withheld instead of failed.

Neither check grants anything. An account can hold a capability through any of several roles, so the repair has no single right answer a script could pick; the live check prints the role each account actually holds and the statement to run.

## Stored data

| Table | Purpose |
|---|---|
| `local_completionhistory_achievement` | Durable achievement and identity/course snapshots |
| `local_completionhistory_ach_program` | Program snapshots associated with an achievement |
| `local_completionhistory_ach_revision` | Correction history: the previous and new value of every revised grade, exam-context or certificate column |
| `local_completionhistory_exam_attempt` | Per-attempt academic/proctoring history |
| `local_completionhistory_course_exam_config` | Admin exam-track configuration |
| `local_completionhistory_exam_part` | The further quizzes of a program final exam split into parts |
| `local_completionhistory_course_map` | Retired-to-replacement course mappings |
| `local_completionhistory_flag_def` | Admin-defined attempt review rules |
| `local_completionhistory_purge_audit` | Operational purge history |
| `local_completionhistory_outbox` | Denormalized SIS synchronization messages |

Achievement capture is transactional with program snapshots and the optional outbox row. A deterministic keyed event digest makes observer and backfill processing idempotent. Academic snapshots intentionally do not use foreign keys to live user, course, or program records because they must survive source-record retirement.

**The ledger is append-only in its identity, not in every column.** A row is captured once per completion and is never deleted when source data changes, and it keeps its `ledgeruuid`, user, course and completion time for life. But Moodle can learn something new about a completion afterwards — a teacher regrades the exam, a certificate is issued or revoked, a backfill identifies the completing attempt — and a ledger that refused to reflect that would simply be wrong forever. So the grade, exam-context and certificate columns may be revised, and every revision is recorded in `local_completionhistory_ach_revision` with the previous value, the new value, the reason and the trigger (`ledger_service::revise_achievement()`). The figure originally captured is always recoverable from that history, and it is included in a learner's privacy export. Anonymization on erasure is the one change deliberately kept out of the history, since a history of the erased identity would defeat the erasure; it also blanks the certificate values in existing revision rows.

## Other capabilities

| Capability | Default |
|---|---|
| `local/completionhistory:viewown` | Authenticated user, student, teacher, manager |
| `local/completionhistory:viewall` | Manager |
| `local/completionhistory:manage` | Manager |
| `local/completionhistory:managecoursemap` | Manager |
| `local/completionhistory:integrate` | None |

## Known limitations

- The optional purge hook must be dispatched by the component performing the purge; scheduled reconciliation remains the safety net.
- Stable artifact retention depends on the originating certificate/file subsystem.
- Snapshot catalog/program APIs deliberately fail rather than return an unbounded or silently truncated response on unusually large sites; such deployments need a paginated integration contract.
- This plugin retains anonymized academic records by design. Institutions must validate that policy against their legal and records-management obligations.

## License

GNU GPL v3 or later — <https://www.gnu.org/copyleft/gpl.html>
