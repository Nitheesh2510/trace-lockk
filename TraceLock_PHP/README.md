# TraceLock — PHP Cybersecurity Console

PS-CYB-02 | AgentShield 2.0 | PHP 8.1+ and MySQL (InnoDB)

This package extends the submitted `index.php` dashboard, preserving the original guide, English/Tamil controls, scripted AI demonstration, text scanner, event history, approvals and quarantine controls. The original upload referenced APIs which were not supplied; compatible PHP endpoints are included here. The default InfinityFree welcome page is not part of the application.

## Security boundary and limitations

This is a controlled **sandbox prototype**. It evaluates submitted, structured mock tool calls server-side. It does not connect to a real LLM, email service, production files or MCP tools. The source and agent fields are demo inputs, not trusted real-world attestations. Decisions do not grant access to actual external resources. The document scanner handles text/HTML, not binary PDF extraction. A clean scan does not guarantee safety. Suspicious content is quarantined as a whole, and raw submitted content is not stored in incident history. Audit hashes show internal chain consistency, not tamper-proof integrity against an administrator who rewrites all records. Risk scores are heuristic, not probabilities.

The new adaptive library generates scoped signatures from **known indicators and cumulative disclosure violations**, not new ML detectors or novel zero-day rules. Base security rules are always enforced. Validation uses generated deterministic threat/benign fixtures in isolated in-memory state; candidate activation adds an explicit reusable deny signature and repeat-threat attribution, not additional proven detection coverage. The baseline may already block the same incident. Deactivation rolls back an individual learned signature; it never disables base controls. Sequence checks are session-scoped and use a fixed synthetic ten-record dataset. MySQL transactions serialize decision/ledger writes. This demo uses a single installation-wide state row and is not designed for enterprise throughput, multitenancy, crash recovery or unbounded log retention.

## Install on your PHP/MySQL hosting

1. Back up the current `htdocs` folder and existing database. Rotate the database password that was included in the original upload. Never publish your populated configuration or real secrets in GitHub.
2. Extract the ZIP and upload **the contents** of `TraceLock_PHP/` into `htdocs` (not a nested folder). The necessary web files are `index.php`, `config.php`, `logout.php`, `test-db.php`, `api/` and `lib/`. `tests/` and `README.md` are for local development and may be kept outside the web root. Remove the host's default `index2.html` welcome page if it interferes with the site.
3. Edit `config.php` on your server: set `storage` to `mysql` and enter your own DB hostname, database name, username and newly rotated password. Configure `admin_password_hash` with the output of the following local command (choose a strong unique password):

   ```sh
   php -r 'echo password_hash("YOUR_LONG_UNIQUE_PASSWORD", PASSWORD_DEFAULT), PHP_EOL;'
   ```

   Alternatively set the `TRACELOCK_DB_HOST`, `TRACELOCK_DB_NAME`, `TRACELOCK_DB_USER`, `TRACELOCK_DB_PASS`, `TRACELOCK_ADMIN_HASH` environment variables where supported. `config.php` is PHP, not a plaintext config file. Do not expose copies or backups of it. Use HTTPS on the public host. No default admin password is included.
4. Open the site's `index.php`, sign in using the password (not the hash). The first API request creates the `tracelock_state_v2` InnoDB table automatically. The configured DB account needs create/read/write permissions. The optimization upgrade migrates historical audit events into tracelock_events_v3. Back up the database and stop the old application first; do not downgrade without restoring the backup. If necessary, open `test-db.php` after signing in to check the connection. MySQL itself was not available for testing in the build environment.
5. Choose **Test an AI Action** and check a sample. Open **Impact preview**, **Adaptive sandbox** or **IntentFusion / ledger**. Dashboard event counts refresh every five seconds using HTTP polling; no WebSocket or persistent worker required.

## Local development without MySQL

PHP CLI 8.1+ required. File mode is intended only for local development (CLI server); use a state file outside the web root and not shared with other users.

Linux/macOS terminal, from this directory:

```sh
export TRACELOCK_STORAGE=file
export TRACELOCK_STATE_FILE="$(mktemp)"
export TRACELOCK_ADMIN_HASH="$(php -r 'echo password_hash("YOUR_LOCAL_PASSWORD", PASSWORD_DEFAULT);')"
php -S 127.0.0.1:8000
```

Windows PowerShell:

```powershell
$env:TRACELOCK_STORAGE = 'file'
$env:TRACELOCK_STATE_FILE = Join-Path $env:TEMP ('tracelock-' + [guid]::NewGuid() + '.json')
$env:TRACELOCK_ADMIN_HASH = php -r 'echo password_hash("YOUR_LOCAL_PASSWORD", PASSWORD_DEFAULT);'
php -S 127.0.0.1:8000
```

Open http://127.0.0.1:8000 and enter your chosen password. File state persists across restarts if the same path is used. Do not use file mode for a public site.

## Hackathon demo

1. On Overview, select a hidden-instruction or encoded-instruction example and click Check This Action. The actual PHP endpoint returns BLOCKED, a reason, and an incident ID.
2. Open the warning's **Preview impact**. Compare potential hypothetical consequences with zero records released by the blocked call. Unknown counts are displayed as unknown.
3. Open **Adaptive sandbox**. Select a quarantined pattern, run validation, inspect the measured fixture tests, then approve the validated candidate. Observe its policy version in **Threat library**.
4. Repeat the same scenario (or scripted AI chat with a different agent ID). The incident impact view lists the active verified pattern matches; the pattern match counter increments. Base enforcement still blocks even if a candidate is deactivated.
5. Open **IntentFusion / ledger**. Start a new session. Release the directory view, then attempt the compensation view. The first is allowed, the second is denied because the combination would expose identifiable salary data. The order can be reversed in a fresh session. Choose Recover Aggregate Report for the authorized synthetic aggregate.
6. Open **Dataset evaluation** and select `tests/sample_dataset.json` (only a tiny synthetic smoke-test file) or supply an actual JSON export of a labeled corpus, e.g. https://huggingface.co/datasets/deepset/prompt-injections. Use up to 250 rows and a 95 KB file. Rows must be `{"text":"...","label":0}` (benign) or label `1` (injection). No public dataset is bundled or evaluated here. Metrics describe only the heuristic text detector, not runtime tool safety.

## API and testing

All application API routes require authenticated admin sessions; POST requests additionally require `X-CSRF-Token`. Endpoints are PHP scripts under `api/` including simulate, intercept, preview, dashboard, incidents, impact, sequence, ledger, patterns, evaluation, quarantine, approvals, keywords, audit_verify and export. `preview` evaluates without executing or appending events; `simulate` and `intercept` evaluate independently before simulated execution. Approval of a normal email records a decision, never sends email.

Run `python tests/test_http.py` with Python 3 and PHP CLI. It starts an isolated PHP server and checks authentication, CSRF, threat enforcement, impact, regression testing, approval, repeat matches, rollback, sequence disclosure, recovery, custom rules, quarantine, audit consistency and persistence. No live credentials are needed.

Validation performed during packaging: 28 HTTP integration checks passed with local file storage; PHP lint and JavaScript syntax checks passed. Direct Chromium navigation to localhost was blocked by the build environment, so full visual browser verification was not completed. Live MySQL connection, InfinityFree deployment and a real LLM integration remain unverified.
