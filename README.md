# Essay AI Grader (`local_essay_ai_grader`)

AI-assisted essay grading and rubric suggestion plugin for **Moodle 5.1 and later**.

`local_essay_ai_grader` helps teachers draft constructive, rubric-aligned feedback and generate grading guidelines while keeping every grading decision strictly under human control.

---

## Key Features & Architecture

- **Human-in-the-loop by design:** The AI assistant generates only a formatted draft comment (including *Strengths* and *Areas for Improvement*) and an advisory score badge (`X/Y`). The numerical grade input (`q{qubaid}:{slot}_-mark`) is **never** auto-filled or saved without explicit teacher review.
- **Moodle Core AI (`core_ai`) integration:** All LLM calls go exclusively through Moodle's built-in AI subsystem (`\core\di::get(\core_ai\manager::class)` and `\core_ai\aiactions\generate_text`), allowing administrators to switch between Ollama, OpenAI, Azure AI, or other `core_ai` providers without modifying plugin code.
- **Server-side Question Engine integration:** Student answers, question text, `graderinfo` rubrics, and scaled maximum marks are loaded server-side via `\question_engine::load_questions_usage_by_activity($qubaid)` rather than trusting client-side DOM text.
- **Rubric fallback & PII redaction:** Uses question-level *Information for graders* (`graderinfo`) when present and falls back to the site-wide default rubric when blank or empty HTML. Optionally strips emails, phone numbers, and student ID markers before sending prompts to AI.
- **Suggest Rubric:** Adds a **Suggest Rubric** button to the Essay question editing form to draft `graderinfo` criteria from the question prompt and default mark.
- **Asynchronous Bulk Grading:** Queues Moodle ad-hoc tasks (`\local_essay_ai_grader\task\grade_essay_adhoc_task`) from Quiz reports to process ungraded essays in background cron workers with progress polling and retry support.
- **Lifecycle Tracking & Audit Logging:** Tracks per-attempt review states (`awaiting_review`, `queued`, `ai_drafted`, `teacher_finalized`, `failed`), transitions automatically via `\mod_quiz\event\question_manually_graded`, enforces optional hourly teacher quotas, supports sandbox preview mode, and records audit logs in `local_essay_ai_logs`.
- **GDPR Privacy API:** Implements `\core_privacy\local\metadata\provider`, `\core_privacy\local\request\plugin\provider`, and `\core_privacy\local\request\core_userlist_provider` for `core_ai` data transmission and `local_essay_ai_logs` export/deletion.

---

## Requirements

| Component | Version / Requirement |
| :--- | :--- |
| **Moodle** | Minimum 5.1 (`$plugin->requires = 2025071100`); also tested with Moodle 5.3 |
| **PHP and database** | Versions and extensions required by your Moodle installation |
| **AI Subsystem** | At least one enabled Moodle `core_ai` provider supporting `generate_text` |
| **Plugin Release** | `1.1.0` (`2026111900`, `MATURITY_BETA`) |

---

## Installation

1. Copy the plugin files (including `version.php`) into the `local/essay_ai_grader` directory under your Moodle installation's web root. Depending on the installation layout, this may be `<moodle_root>/public/local/essay_ai_grader` or `<moodle_root>/local/essay_ai_grader`.
2. From the Moodle installation root, run the CLI upgrade (or visit **Site Administration > Notifications**):

```bash
php admin/cli/upgrade.php --non-interactive
```

3. Purge Moodle caches if needed:

```bash
php admin/cli/purge_caches.php
```

---

## Configuring AI Providers (`core_ai`)

This plugin does **not** store API keys or provider endpoints directly. Configure AI providers in Moodle core:

1. Go to **Site Administration > General > AI > AI providers** (`/admin/settings.php?section=aiprovider`).
2. Add and enable a compatible provider instance, and configure its connection and credentials as required by that provider.
3. Inside the provider's action settings, enable **Generate text** (`generate_text`).
4. Review plugin behavior under **Site Administration > Plugins > Local plugins > Essay AI Grader**:
   - Default fallback rubric
   - Grading & rubric suggestion prompt templates (`{{question}}`, `{{rubric}}`, `{{answer}}`, `{{maxscore}}`)
   - Student PII stripping (`enable_pii_stripping`)
   - Sandbox preview mode (`sandbox_mode`)
   - Per-teacher hourly request quota (`max_requests_per_hour`)

---

## Cron & Ad-hoc Tasks for Bulk Grading

Bulk essay grading queues `\local_essay_ai_grader\task\grade_essay_adhoc_task` background jobs so slow LLM requests never block HTTP requests.

Ensure Moodle's cron runs regularly (typically every minute in production):

```bash
php admin/cli/cron.php
```

Failed tasks are retried by Moodle's ad-hoc task runner. Where supported by Moodle, the plugin configures a maximum of three attempts; an exhausted task is marked as `failed`.

---

## Capabilities & Web Services

### Capabilities (`db/access.php`)

| Capability | Context Level | Default Roles | Purpose |
| :--- | :--- | :--- | :--- |
| `local/essay_ai_grader:grade` | `CONTEXT_COURSE` | Teacher, Editing teacher, Manager | Use **Grade with AI**, **Suggest Rubric**, and **Bulk AI Assistant** |
| `local/essay_ai_grader:viewlogs` | `CONTEXT_SYSTEM` | Manager | View and export AI grading audit logs at `/local/essay_ai_grader/index.php` |

### AJAX External Functions (`db/services.php`)

- `local_essay_ai_grader_grade_essay` — Server-side Question Engine loading, prompt assembly, LLM call, HTML sanitization, audit logging, and status update.
- `local_essay_ai_grader_suggest_rubric` — Generates suggested `graderinfo` guidelines from question text and default mark.
- `local_essay_ai_grader_get_available_models` — Lists configured `core_ai` provider instances.
- `local_essay_ai_grader_queue_bulk_grading` — Finds ungraded essay slots in a quiz and queues deduplicated ad-hoc tasks.
- `local_essay_ai_grader_get_bulk_status` — Polls aggregated lifecycle status counts for a quiz.

---

## Running Automated Tests

### PHPUnit Suite

Unit and integration tests cover prompt building, PII redaction, response parsing, XSS sanitization, `core_ai_provider` DI/mocking, external web services, capability checks, bulk ad-hoc tasks, event observers, quotas, hooks, and GDPR privacy export/deletion:

- `tests/prompt_builder_test.php`
- `tests/response_parser_test.php`
- `tests/ai_provider_test.php`
- `tests/external_services_test.php`

Run the plugin testsuite (after initializing Moodle's PHPUnit environment):

```bash
vendor/bin/phpunit --testsuite local_essay_ai_grader_testsuite
```

### Behat Acceptance Scenarios

Browser acceptance scenarios are defined in:

- `tests/behat/grade_essay.feature`
- `tests/behat/suggest_rubric.feature`

Running `@local_essay_ai_grader` scenarios requires a configured Behat database and Selenium/WebDriver browser service:

```bash
php admin/tool/behat/cli/init.php
vendor/bin/behat --config /path/to/behatdata/behatrun/behat/behat.yml --tags=@local_essay_ai_grader
```
