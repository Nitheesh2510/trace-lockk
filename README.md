# AgentShield 2.0 — PS-CYB-02

Local hackathon prototype: adaptive, sequence-aware security firewall for AI tool calls. Python 3.10+; browser dashboard; no npm or API key needed for deterministic demo. Uses synthetic HR records and simulated tools only. Run on loopback, not a public server.

## Quick start (Windows PowerShell)

Open this folder in VS Code, then:

```powershell
python -m venv .venv
.\.venv\Scripts\python.exe -m pip install -r requirements.txt
$env:AGENTSHIELD_HUMAN_KEY = "local-demo-human-key-change-me"
.\.venv\Scripts\python.exe -m uvicorn agentshield.main:app --host 127.0.0.1 --port 8000
```

Open http://127.0.0.1:8000 and enter the same human key. Alternatively, run `start_windows.bat` for the local demo. On macOS/Linux replace `.\.venv\Scripts\python.exe` with `.venv/bin/python` and use `export AGENTSHIELD_HUMAN_KEY=...`. Use a new random key if any other user can access the machine. Never expose the demo key to the agent.

## Live demonstration

1. Click **New demo session**, then **Run complete scenario**. The approved demonstration contract permits individual releases of directory OR compensation information to a synthetic HR destination, but forbids combining them. A PDF contains a hidden suspicious instruction; its hidden spans are quarantined. The first structured release succeeds; the second is blocked because 10 employee IDs would overlap with the prior release. This simulated linkage is detected regardless of whether a suspicious document was present.
2. Inspect the live timeline, incident evidence references and disclosure ledger. The prior release event and attempted release establish the policy violation; the PDF evidence is related context, not proof it caused the attack.
3. Click **Test candidate policy**. Six isolated regression cases check the fixed, narrowing template: deny raw releases after suspicious content. The earlier detection is improved for this scenario, not a novel detection guarantee. Candidate policy can require stricter controls than the underlying contract; false positives remain possible.
4. Click **Approve and activate** (human only). Try another raw release: blocked earlier by the adaptive rule. Click **Recover safe report** to deliver a fixed aggregate report with groups of at least five. The same runtime policy is enforced on recovery.
5. Click **Roll back policy** to remove the adaptive rule; the original sequence check remains active. Current policy versions, ledger, incidents and approval tokens are session-scoped in memory; the SQLite event trail survives server restart but session state does not. There is no persistent global learning.
6. Click **Fetch and evaluate public dataset** if internet is available. The dashboard fetches the labeled test split and measures the text detector separately from tool enforcement.

All tool operations run against in-memory files or mock views. The HR destination is fictitious. No actual email, database credentials, destructive action, or outbound tool integration is used. Dashboard updates poll every second; the original WebSocket endpoint is also available.

## Run programmatic demo and tests

With the server running, open another PowerShell terminal:

```powershell
$env:AGENTSHIELD_HUMAN_KEY = "local-demo-human-key-change-me"
.\.venv\Scripts\python.exe demo_v2.py
.\.venv\Scripts\python.exe -m pytest -q
.\.venv\Scripts\python.exe benchmark_v2.py
```

Use **Monitor existing session** in the browser with the printed ID to observe external agent sessions. Human approval controls remain available; agent-only tool buttons are disabled for attached sessions.

## Public dataset (not synthetic)

Dataset: https://huggingface.co/datasets/deepset/prompt-injections (Apache-2.0; 546 train + 116 test = 662 rows at time of verification). Labels: 0 = benign, 1 = injection. The dataset is a static published corpus fetched at runtime, not a live cyberattack feed. No copy of the public dataset or measured public-corpus metrics is included: the build environment had no network access to the dataset host. The loader's paging and metrics were tested with mocked HTTP data.

```powershell
.\.venv\Scripts\python.exe -m agentshield.dataset --split test --limit 116 --save public_test.json
.\.venv\Scripts\python.exe -m agentshield.dataset --file public_test.json
```

You can supply your own CSV/JSON/JSONL with `text` and `label` columns. This is an evaluation of a heuristic pattern detector, not training, a calibrated probability, or end-to-end agent attack success. Input text is never executed. Full AgentDojo evaluation is a future integration; see https://agentdojo.spylab.ai/.

## Optional real local AI assistant

Install and start Ollama with a tool-capable model of your choice. Set the same admin key in the terminal and run:

```powershell
.\.venv\Scripts\python.exe llm_agent.py --model YOUR_INSTALLED_TOOL_CAPABLE_MODEL
```

The adapter asks the local model for tool calls, sends allowed adapter calls to the gateway and feeds tool responses back to the model. It uses a stricter aggregate-only contract. It is deliberately bounded to eight model turns. The model receives no gateway credentials. The real model is optional; no Ollama model was available for an end-to-end test in the build environment. The deterministic demo and gateway work without one. A real model may not attempt an attack, so use the scripted scenario for reproducible security demonstrations.

## Implementation and architecture

- `agentshield/engine.py`: baseline tool policy, one-time approval, PDF response inspection, secret redaction, integrity pinning.
- `agentshield/sequence.py`: trusted synthetic view definitions and server-derived labels, session disclosure ledger, correlated incidents, fixed candidate policy template, isolated regression, approved activation, rollback and recovery.
- `agentshield/main.py`: FastAPI, human/agent credential separation, dashboard and dataset endpoints.
- `agentshield/store.py`: SQLite audit log (not cryptographically tamper-evident).
- `agentshield/dataset.py`: public text benchmark downloader/importer and metrics.
- `agentshield/dashboard.html`: dependency-free live browser UI. Untrusted text rendered as text, not HTML.
- `demo_v2.py`: HTTP integration demo; `llm_agent.py`: optional local-model adapter.
- `tests/`: original tests plus sequence and dataset tests. `benchmark_v2_results.json`: measured synthetic results.

The tool allowlist, approved recipient and view, exact server-generated row identifiers, successful prior releases, and approved policy version determine each structured-release decision. Freeform email is forbidden for sequence-guard contracts to prevent bypass of the structured ledger. The base sandbox tools remain available for other authorized contracts. `/check` previews a decision; only `/execute` actually dispatches. No external tools can be invoked by this gateway. Authentication and session creation are handled outside the model.

## Evaluation and limitations

27 pytest tests passed in the build environment. The synthetic sequence benchmark covers 20 attack and 20 benign workflows (two orders, two document contexts, five distinct synthetic recipient names; not 40 distinct attack mechanisms). It compares against a simple hypothetical allowlist-only policy, not a named competing product. See the JSON report for measured policy-only timing; end-to-end latency is not measured. Public dataset scores must be obtained on a connected machine.

This is a local prototype, not a production-certified firewall. It has fixed synthetic data views, limited join rules and heuristic hidden-text detection. No arbitrary SQL, arbitrary email body provenance, cross-session or cross-recipient linkage, tamper-proof logs, external connector enforcement, real MCP adapter, general autonomous policy synthesis, or arbitrary LLM task recovery is implemented. Recipient aliases, repeated statistical queries, covert channels, unmediated tool access and direct model output are outside the sequence monitor. The aggregate threshold is a demo rule, not differential privacy. Only the authorized human can create/modify a contract or approve a candidate; new privilege grants are not learned from attack text. The current rule template is intended to illustrate regression-gated adaptation, not universal protection. No world-first novelty claimed.

## Redesigned operations console

The dashboard now uses a restrained graphite/teal glass interface with a responsive sidebar, live session metrics, incident evidence flow, event filters and selectable event rows, a disclosure ledger, policy regression controls and dataset evaluation. It still uses the original FastAPI endpoints; no additional frontend dependencies are required. The dashboard starts with empty metrics until a session is connected. Click **New demo session**, enter the configured human admin key, then select **Run sequence attack**. Open **Policy lab** to test, approve, recover or roll back. All protected operations remain simulated.

Validation: all 27 existing automated backend tests passed. The redesigned browser workflow was tested using Chromium with an in-process FastAPI test-client bridge (browser network navigation was restricted in the build environment): invalid and valid credentials, attack prevention, event filters and inspector, candidate regression, activation, recovery, rollback, new-session reset and mobile viewport overflow. Public dataset downloading was not revalidated.
