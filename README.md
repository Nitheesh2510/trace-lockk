# TraceLock — Pre-AI Security & Privacy Firewall

**PS-CYB-02 | AgentShield 2.0**

TraceLock is a self-hosted **Pre-AI Security & Privacy Firewall** written in PHP 8.3. It inspects untrusted user prompts and uploaded documents (`.pdf`, `.docx`, `.pptx`, `.xlsx`, `.txt`, `.json`, `.html`, `.md`, `.csv`, `.rtf`) **before** any AI model evaluates them—blocking white-letter PDFs, hidden Office XML, macros, prompt injections, encoded payloads, secret leaks, and multi-step cumulative data disclosure.

---

## Problem Statement

AI assistants and enterprise copilots routinely read external files (PDFs, Word documents, PowerPoint decks, emails, and web content) and invoke tools on behalf of users. This introduces critical security and privacy risks:

- **Indirect Prompt Injection & Hidden Traps:** Attackers hide malicious instructions using white-letter text in PDFs (`1 1 1 rg`), invisible rendering (`3 Tr`), microscopic fonts, hidden Office XML (`<w:vanish/>`, `#FFFFFF`), CSS `opacity:0`/`display:none`, or zero-width Unicode characters that humans cannot see—but AI models read and obey.
- **Credential & Confidential Data Exfiltration:** Untrusted inputs can trick an AI into leaking API keys, private keys, passwords, or internal files to external recipients.
- **Multi-Step Cumulative Disclosure:** Even when individual data views appear harmless (e.g., viewing an employee directory and then a compensation table), combining them in the same session exposes sensitive identifiable records.
- **Lack of Pre-AI Enforcement & Auditability:** Calling an LLM directly without a deterministic gateway leaves no tamper-evident audit trail, no automated rule hardening, and no isolation for misbehaving agents.

---

## Solution

**TraceLock** acts as a zero-trust **Pre-AI Security & Privacy Firewall** between users/files and the AI model:

1. **Multi-Format Deep Inspection (`lib/pdf.php`, `lib/doc_inspector.php`):** Unpacks binary PDFs (`FlateDecode`), Word/PowerPoint/Excel archives, RTF, and text/data files in pure PHP to extract text and detect white-letter text, invisible streams, tiny fonts, and embedded VBA macros before an AI ever sees the file.
2. **Deterministic Multi-Layer Policy Engine (`lib/engine.php`):** Screens every request for prompt injections, jailbreaks, Base64/URL-encoded payloads, `<script>` tags, secret keys, decoy trap files, custom blocked keywords, tool/resource allowlists, and **IntentFusion** cumulative disclosure (`CUMULATIVE_DISCLOSURE`).
3. **Hard Stop Before AI Execution (`api/firewall.php`, `lib/ai_bridge.php`):** Blocked requests are stopped at the firewall (`ai_forwarded: false`) and never sent to Gemini, OpenAI, or Ollama; only verified `ALLOWED` requests are forwarded.
4. **Automated Self-Hardening & Privacy-Preserving Audit:** Collects candidate threat signatures for isolated regression testing and explicit administrator approval, quarantines repeat/critical agents (**Auto-Quarantine**), omits raw attack payloads from storage, and logs every decision in a SHA-256 hash-chained audit trail.

---

## System Architecture Diagram

```mermaid
flowchart TB
    U["User / Organization App<br/>(Prompts, PDF, Word, PPT, TXT, JSON)"] -->|"HTTPS / Session+CSRF or Bearer API Key"| GW["Firewall Gateway<br/>TraceLock_PHP/api/firewall.php"]

    GW --> INSP["Multi-Format Document Inspector<br/>lib/pdf.php & lib/doc_inspector.php"]
    INSP -->|"Extracts text & flags white-letter PDF (1 1 1 rg / 3 Tr / <=1.5pt),<br/>FlateDecode streams, Office &lt;w:vanish/&gt;, #FFFFFF, VBA macros"| ENG

    ENG["Security Policy Engine<br/>lib/engine.php"]
    ENG --> L1["1. Hidden-Trap & Obfuscation Scan<br/>CSS opacity:0, zero-width chars, Base64/URL decode"]
    ENG --> L2["2. Prompt Injection & Script Scan<br/>Rule overrides, jailbreaks, exfiltration, &lt;script&gt;"]
    ENG --> L3["3. Secrets, Decoys & Custom Rules<br/>API keys, private keys, trap files, blocked keywords"]
    ENG --> L4["4. Policy, IntentFusion & Agent Gate<br/>Tool allowlist, cumulative disclosure, quarantine"]

    L1 & L2 & L3 & L4 --> DEC{"Firewall Decision"}

    DEC -->|"BLOCKED (AI Never Sees Input)"| BLK["Incident + Simulated Impact Preview<br/>Quarantined Threat Library<br/>Auto-Quarantine Repeat/Critical Agent"]
    DEC -->|"PENDING"| PEN["Human Approval Queue<br/>api/approvals.php"]
    DEC -->|"ALLOWED (ai_forwarded: true)"| AI["AI Model Bridge<br/>lib/ai_bridge.php"]

    AI --> LLM["Gemini / OpenAI / Local Ollama"]
    BLK & PEN & AI --> AUD["SHA-256 Hash-Chained Audit Log<br/>MySQL InnoDB (compact state + append-only events) or Isolated File State"]
```

---

## Tech Stack

| Layer | Technology | Purpose |
| :--- | :--- | :--- |
| **Backend Runtime** | **PHP 8.3** (`strict_types=1`) | Core API router (`api/router.php`), firewall gateway (`api/firewall.php`), and security engine (`lib/engine.php`) |
| **Document Inspection** | **Pure PHP (`zlib` / `gzuncompress` / `gzinflate`)** | Zero-dependency binary PDF parser (`lib/pdf.php`) and ZIP/XML Office parser (`lib/doc_inspector.php`) for `.pdf`, `.docx`, `.pptx`, `.xlsx`, `.rtf`, `.txt`, `.json` |
| **Database & Persistence** | **MySQL 8.0 (InnoDB + `FOR UPDATE`)** / File Lock (`flock`) | Serialized state transactions (`lib/store.php`) with SHA-256 hash-chained audit logs (`api/audit_verify.php`) |
| **Frontend UI** | **HTML5, CSS3, Vanilla JavaScript** | Single-page security dashboard (`index.php`) with Light/Dark themes, `Ctrl+K` quick menu, ARIA landmarks, and keyboard navigation |
| **AI Model Integrations** | **Gemini API, OpenAI API, Ollama** | Pre-AI gated forwarding (`lib/ai_bridge.php`) via cURL or PHP HTTP streams |
| **Authentication & Security** | **PHP Sessions (`Strict`, `HttpOnly`), CSRF, `Bearer` Key** | `password_hash()` / `password_verify()`, `hash_equals()` CSRF tokens, and service-to-service API key auth |
| **Deployment & CI** | **Docker (`php:8.3-apache`), Docker Compose, GitHub Actions** | Containerized deployment (`Dockerfile`, `docker-compose.yml`) for Render/Railway/VPS and automated CI (`.github/workflows/ci.yml`) |
| **Testing** | **PHP CLI & Python 3 (`urllib` / `http.cookiejar`)** | 9 multi-format/firewall unit tests (`tests/test_firewall_pdf.php`) + 28 HTTP integration tests (`tests/test_http.py`) |

---

## Quick Start

### Local Development (PHP 8.3+)
```powershell
$env:TRACELOCK_STORAGE = 'file'
$env:TRACELOCK_STATE_FILE = Join-Path $env:TEMP 'tracelock-local-state.json'
$env:TRACELOCK_ADMIN_HASH = php -r "echo password_hash('YOUR_UNIQUE_LOCAL_PASSWORD', PASSWORD_DEFAULT);"
php -S 127.0.0.1:8085 -t TraceLock_PHP
```
Open **http://127.0.0.1:8085** and sign in with `YOUR_UNIQUE_LOCAL_PASSWORD`.

### Docker Compose (App + MySQL 8.0)
```sh
docker compose up -d
```

### Automated Tests
```sh
php -d assert.exception=1 TraceLock_PHP/tests/test_firewall_pdf.php
python3 TraceLock_PHP/tests/test_http.py
```

See [TraceLock_PHP/README.md](TraceLock_PHP/README.md) for detailed configuration and security boundary notes.

### Optimization upgrade

Set unique TRACELOCK_DB_PASS, TRACELOCK_DB_ROOT_PASS and TRACELOCK_ADMIN_HASH values in a private .env before Docker Compose startup. Single-quote the PHP bcrypt hash in .env. Back up MySQL and stop the old app before upgrading; the new storage automatically migrates historical audit events into tracelock_events_v3. See TraceLock_PHP/OPTIMIZATION.md.
