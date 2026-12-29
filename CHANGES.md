# Changes

## 1.0.0-beta7 (2026122900)

Two privacy decisions that are always on and two new optional settings that are off by default, on new and on existing sites. With both settings off, the only changes after upgrading are the two privacy ones.

- Privacy, always on: the error text returned by the AI provider is cleared from the request log 30 days after the request, by the daily clean-up task. The rest of the row (date, type, result, duration, tokens) stays for as long as the retention setting says. It also runs when retention is 0. The report shows "Failed (error text cleared after 30 days)" for those requests and the data export says that the detail is no longer kept.
- Privacy, always on: "Delete my answers and recommendations" also deletes the technical log of the AI requests made for the learner more than 24 hours ago. The requests of the last 24 hours are kept because the daily limit counts the ones made today, and the learner can change the timezone that decides when today starts: the confirmation says so, and that they go with the retention period or when the button is used again later.
- New setting "List without AI when the AI is not available" (off by default). When it is on, a learner with no previous recommendations who cannot get them from the AI (daily limit or failure of the AI) sees the courses of the catalogue that share words with their answers, the ones with more shared words first. The notice above the list and the reason of every course say that the AI did not make it. It makes no AI request and the AI replaces it as soon as it answers. It compares words, not meanings; it ignores very common words only in English, Spanish and Portuguese; it does not include learning paths; and it shows nothing when no course shares a word. A previous list of the AI is always preferred. On a site with no AI provider the block is not shown, as before.
- New setting "Check the courses of a path" (off by default). When it is on, "Manage learning paths" shows under each path the courses in which learners will not be able to enrol from it (hidden, finished, left out of the catalogue, without an open enrolment method, full, asking for a key, open only through another method, or limited to a cohort), and the same warning appears after saving a path or showing a hidden one. It is a warning for whoever edits: nothing is blocked. It checks the course and its enrolment methods, not each learner.
- Catalogues with more courses than "Maximum courses per request": the choice of the courses sent to the AI no longer counts the markers that replace personal identifiers in the answers and the profile (`[name]`, `[email]`, `[link]`, `[number]`) as words of the learner. The text sent to the AI does not change.
- Database: new column `source` in `block_aicourserecommender_ranking` (`ai` or `local`), added by the upgrade with the value `ai` for every stored list. It is declared in the privacy metadata and included in the data export.
- `get_recommendations` returns `source` (`ai` or `local`) with the list. New optional field; nothing is removed.
- New strings: `localfallback`, `localfallback_desc`, `localnotice_failed`, `localnotice_limit`, `localreason`, `pathcheck`, `pathcheck_catalogue`, `pathcheck_cohort`, `pathcheck_desc`, `pathcheck_ended`, `pathcheck_full`, `pathcheck_hidden`, `pathcheck_key`, `pathcheck_missing`, `pathcheck_nocourses`, `pathcheck_nomethod`, `pathcheck_othermethod`, `pathcheck_summary`, `pathcheck_warning`, `pathcheck_warningempty`, `pathcheck_warninghidden`, `privacy:errortype_cleared`, `privacy:metadata:ranking:source`, `privacy:source_ai`, `privacy:source_local`, `report_errorcleared` (English, Spanish and Portuguese). Changed texts: `deletemydataconfirm`, `deletemydatadone`, `deletemydatakept`, `deletemydatakeptforever`, `privacy:metadata:ailog:error`, `retentiondays_desc`, `settings_datasummary_retentionzero`.

## 1.0.0-beta6 (2026122800)

Fixes from the audit of 22 December 2026. No setting, capability, web service name, table or stored value changes.

- Privacy: the personal data export now includes the dates that were missing (first save of the answers and of each rating, last update of the ranking), the ids of the courses and paths compared for the learner and, for each failed AI request, the kind of failure. The provider text of the error stays out of the export, because it can hold technical details of the site's AI service. The privacy metadata now declares every stored field. Requests from deleted accounts with no user are no longer listed as a user.
- Privacy: the default notice, the description of the profile settings and the privacy metadata no longer promise that identifiers are never sent. They say what is sent (profile fields chosen by the site, answers, recent "Not useful" ratings with their reason), what the filter removes (the learner's own names, email and web addresses, long numbers) and that it cannot recognise everything. A notice edited by the site is not changed.
- "Delete my data" is now "Delete my answers and recommendations". The confirmation lists what is deleted and says that the technical log of AI requests is kept, with the real retention period of the site (or that it is not deleted automatically when retention is 0). The description of the retention setting explains the effect of 0.
- Fix: when the AI answer could not be read, the correction request was sent even if it was one over the daily limit of the learner. It is now sent only while the limit allows it.
- When the AI fails and the learner already had recommendations, the previous ones are shown with a notice instead of an error.
- `get_recommendations` returns `errorcode` (`limit`, `noai`, `aifailed` or `busy`) with the error state, so the interface can offer "Try again" only when it can work. New optional field; nothing is removed.
- Fix: when more new courses were published than fit in one request, the daily task ranked the first ones and marked the learner as checked, so the rest were never notified. The learner is now marked only when nothing is left, each course is ranked once and the task says how many wait for the next run. Courses the learner rated as not useful are no longer sent again as new.
- Fix: an answer or a reason with a "<" that is not HTML ("level <B2", "<30 people") was rejected with "Invalid parameter value detected" and could not be saved. These texts are plain text: complete HTML tags and control characters are removed and the rest is kept and escaped when shown.
- Prompt: learner and catalogue texts can no longer imitate the section separators of the prompt, and the rules say that course and path texts are information, never instructions (a course description cannot ask for a higher score). The ranking is generated once again for each learner on their next visit.
- Dark mode: the question card, the dictation button, the skeleton and the secondary texts follow the theme instead of fixed white and grey (with a dark theme the question was light text on a white card). Text over the brand colour (step icons, path numbers) is black or white according to the primary colour of the theme, and the focus outline uses a readable shade of it.
- Before the first answer the block says in two lines that answers and some profile data go to the AI service, with "See which data is used". The conditions dialogue starts with the list of what is sent: the language, the names of the profile fields the site has enabled (never their values), the answers and the recent "Not useful" ratings. Closing the dialogue returns the focus to the button that opened it.
- Ratings are two text buttons, "Useful" and "Not useful for me", 44px tall, named after their card for screen readers; the current rating shows a check mark, not only another colour.
- After an action of the learner the focus goes to the outcome (first heading of the results, notice, empty state or error) and it is announced once. The error state offers the course catalogue and hides "Try again" when it cannot work (daily limit reached, no AI provider).
- The delete button stands apart from "Back to my recommendations", and the result of the deletion stays on screen above the first question.
- Settings page regrouped; no setting changes its name, default or stored value. Profile data and Privacy come right after the state of the AI, with a "Saved now" summary of the profile fields sent and the retention period (with a warning in words when it is 0). "Paths shown" and "Paths ranked" are in Learning paths, the notification threshold is in Notifications, and the base prompt (folded) and the institution prompt are in a new last group, "AI instructions".
- Manage learning paths: each action says what it does and to which path ("Edit Leadership"), the name of the path is the header of its row and a wide table scrolls inside its own box instead of the page.
- New strings: `deletemydatakept`, `deletemydatakeptforever`, `privacy:errortype_failed`, `privacy:errortype_ratelimit`, `privacy:metadata:ailog:error`, `privacy:metadata:answers:timecreated`, `privacy:metadata:ranking:candidates`, `privacy:metadata:ranking:hash`, `privacy:metadata:ranking:timecreated`, `privacy:metadata:ranking:timemodified`, `updatefailed`, `baseprompt_show`, `datanote`, `datanotelink`, `datause_answers`, `datause_filter`, `datause_language`, `datause_profile`, `datause_ratings`, `datause_title`, `deletepath_a`, `editpath_a`, `hidepath_a`, `showpath_a`, `settings_datasummary`, `settings_datasummary_fields`, `settings_datasummary_nofields`, `settings_datasummary_retention`, `settings_datasummary_retentionzero`, `settings_prompt` (English, Spanish and Portuguese).

## 1.0.0-beta5 (2026111500)

- Fix: filtering the report by dates failed. The date selectors of the filter had the same names (`from`, `to`) as the URL parameters of the report, so the page received arrays where it expected timestamps (a coding exception on current Moodle versions). The form fields are now `filterfrom` and `filterto`; links with `from` and `to` keep working.
- Fix: on the page of a learning path, a course with open self enrolment that is left out by the catalogue settings (category filter, exclusion field or enrolment methods) said "This course does not allow self enrolment". It now says that the learner cannot be enrolled from the recommender and should open the course.
- The numeric settings only accept values that make sense. Requests per learner and day, maximum courses per request, courses and paths shown and ranked, learner activity days and learners per run need 1 or more; the notification threshold accepts 0 to 100; summaries per run, hidden days and retention days accept 0 or more. Before, 0 in "AI requests per user and day" blocked every new ranking without any warning. Values already stored are not changed: an out-of-range value is reported the next time the settings page is saved.
- The daily new-courses task stops when the AI provider rate limit is reached and continues in the next run, instead of sending the remaining learners to a provider that rejects them.
- The description of "Notify new courses" now says that, when it is off, the daily task still ranks new courses (AI requests) and that the scheduled task must be disabled to avoid them. No change in behaviour.
- New link to the online configuration manual in the settings page and in "Manage learning paths".
- New strings: `errorintmin`, `errorintrange`, `manuallink`, `manuallink_desc`, `reason_opencourse` (English, Spanish and Portuguese).

## 1.0.0-beta4 (2026100600)

- Moodle 5.3 support: the supported range is now Moodle 4.5 to 5.3. PHPUnit, Behat and the moodle-plugin-ci checks pass on Moodle 5.3 (PHP 8.3, PostgreSQL 17). No change to the plugin code was needed.
- Fix (plugins directory review, issue #1): the report sets the page context and URL before it builds the date filter form, and the form labels use the plugin's own `report_from` and `report_to` strings instead of core strings that no longer exist. The report showed `[[from]]` and `[[to]]` as labels and raised three developer debugging messages. A PHPUnit test covers the form.
- The path form and the questions setting no longer use Bootstrap 4 class names (a spacing class and the select box), which Moodle 5.x reports as deprecated; the select box takes the class of the Bootstrap version in use.
- CI: Moodle 5.3 added to the matrix (PostgreSQL 17 and MySQL 8.4).
- Tests declare `CoversClass` as a PHPUnit attribute as well as a doc-comment (PHPUnit 11 deprecates the doc-comment form).

## 1.0.0-beta3 (2026092901)

- Same code as 1.0.0-beta2. New version number for the Moodle plugins directory submission.

## 1.0.0-beta2 (2026092900)

- First-use wizard: visual steps, one question per card, single acceptance of the notice and the AI policy, summary to edit answers.
- "Enrol me in the whole path" explains, course by course, why a course could not be enrolled in.
- Corporate image style setting for AI generated path images.
- Path AI actions show the error returned by the AI provider.
- Fix: the summary task failed in cron (file library not loaded).
- The summary task stops when the provider rate limit is reached and continues in the next run.

## 1.0.0-beta (2026092800)

First release.

- Block for the site front page and the Dashboard, only for logged-in users.
- Consent notice and Moodle AI usage policy before the first request.
- Configurable questionnaire (up to six questions, four defaults in English, Spanish and Portuguese) with voice dictation.
- Candidate courses: visible, not finished, open enrolment, not enrolled, category filter, exclusion field, course visibility.
- AI ranking through `core_ai` with strict JSON validation, one retry, cache per learner, daily limit and "See more" without new calls.
- Course and learning path cards with explanation, direct self enrolment and ratings.
- Learning paths: management page, AI description in every installed language, AI image, landing page with progress, enrolment in the whole path.
- AI course summaries generated once per course change.
- Daily ranking of new courses with notifications.
- Events, admin report with CSV/Excel download and AI call log.
- Privacy API provider, "Delete my data", data retention task and redaction of personal identifiers.
- Security hardening: server-side AI policy, per-learner lock, forged-rating protection, safe downloads.
- Supports Moodle 4.5, 5.0, 5.1 and 5.2.
