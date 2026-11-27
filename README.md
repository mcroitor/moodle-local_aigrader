# Essay AI Grader (`local_essay_ai_grader`)

AI-assisted essay grading and rubric suggestion plugin for **Moodle 5.1** (`MOODLE_501_STABLE`).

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
| **Moodle** | `5.1` (`MOODLE_501_STABLE`, `$plugin->requires = 2025071100`, web root `/var/www/html/public`) |
| **PHP** | `8.4` with extensions `curl`, `exif`, `gd`, `intl`, `mbstring`, `mysqli`, `opcache`, `soap`, `sodium`, `xml`, `zip` |
| **Database** | MariaDB `12.2.x` (utf8mb4) or equivalent Moodle-supported DB |
| **AI Subsystem** | At least one enabled Moodle `core_ai` provider supporting `generate_text` (e.g., Ollama, OpenAI, Azure AI) |
| **Plugin Release** | `1.1.0` (`2026111900`, `MATURITY_BETA`) |

---

## Installation

### Option A: Docker Quickstart (Recommended)

The repository includes production-like (`compose.yaml`) and local bind-mount (`compose.dev.yaml`) Docker setups for Moodle 5.1, MariaDB 12.2, Nginx 1.29, and PHP 8.4-FPM.

1. Review `.env` in the repository root (ensure `NGINX_PORT` matches the port in `MOODLE_WWW`, e.g., `NGINX_PORT=80` and `MOODLE_WWW=http://localhost`).
2. Start the stack:

```bash
docker compose -f compose.dev.yaml up --build -d
```

3. Watch initialization logs until `init` finishes installing Moodle 5.1 and running `admin/cli/upgrade.php`:

```bash
docker compose -f compose.dev.yaml logs -f init
```

4. Open `http://localhost` (or your configured `MOODLE_WWW`) and sign in with `MOODLE_ADMIN_USER` / `MOODLE_ADMIN_PASSWORD` from `.env`.

> See [`ADMIN_GUIDE.md`](../../docs/ADMIN_GUIDE.md) for full details on Docker secrets, local bind mounts, and connecting host Ollama.

### Option B: Manual Installation into Existing Moodle 5.1

1. Copy `local_aigrader/local/essay_ai_grader` to `<moodle_root>/public/local/essay_ai_grader`.
2. Run Moodle's CLI upgrade (or visit **Site Administration > Notifications**):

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
2. Add and enable a provider instance (for example **Ollama**, **OpenAI**, or **Azure AI**):
   - **Ollama (local host with Docker):** Set server URL to `http://host.docker.internal:11434` (enabled via `extra_hosts: host.docker.internal:host-gateway` in `compose*.yaml`) and specify your pulled model (e.g., `llama3.1`, `qwen2.5`, or `mistral`).
   - **OpenAI / Azure AI:** Enter your API key, endpoint (for Azure), and model name.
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

To execute queued ad-hoc tasks immediately inside the Docker `moodle` container:

```bash
docker compose -f compose.dev.yaml exec moodle php /var/www/html/admin/cli/adhoc_task.php --execute
```

Failed LLM requests are automatically retried by Moodle's ad-hoc task runner (up to 3 attempts) before marking the attempt slot status as `failed`.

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

Or inside the Docker container:

```bash
docker compose -f compose.dev.yaml exec moodle php /var/www/html/admin/tool/phpunit/cli/init.php
docker compose -f compose.dev.yaml exec moodle /var/www/html/vendor/bin/phpunit --configuration /var/www/html/phpunit.xml --testsuite local_essay_ai_grader_testsuite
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

---

## Further Documentation

- **[Administrator Guide](../../docs/ADMIN_GUIDE.md):** Docker deployment, `.env` secrets, Ollama networking, global settings, audit log export, and GDPR registry.
- **[Teacher Guide](../../docs/TEACHER_GUIDE.md):** Writing rubrics, using **Suggest Rubric** and **Grade with AI**, bulk grading, status badges, and FAQ.
