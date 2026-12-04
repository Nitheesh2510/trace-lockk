<?php
// Fill in locally; do not commit populated credentials.
return [
 'storage' => getenv('TRACELOCK_STORAGE') ?: 'mysql',
 'db_host' => getenv('TRACELOCK_DB_HOST') ?: 'YOUR_MYSQL_HOST',
 'db_name' => getenv('TRACELOCK_DB_NAME') ?: 'YOUR_DATABASE_NAME',
 'db_user' => getenv('TRACELOCK_DB_USER') ?: 'YOUR_DATABASE_USER',
 'db_pass' => getenv('TRACELOCK_DB_PASS') ?: '',
 // Generate with: php -r 'echo password_hash("YOUR_LONG_PASSWORD", PASSWORD_DEFAULT), PHP_EOL;'
 'admin_password_hash' => getenv('TRACELOCK_ADMIN_HASH') ?: '',
 // File storage is only for local development; must be outside document root.
 'state_file' => getenv('TRACELOCK_STATE_FILE') ?: sys_get_temp_dir().'/tracelock-local-state.json',
 // Optional server-to-server Bearer API key for organization apps (leave empty to require browser session)
 'api_key' => getenv('TRACELOCK_API_KEY') ?: '',
 // Optional live AI model forwarding (gemini, openai, or ollama) when firewall ALLOWS a request
 'ai_provider' => getenv('TRACELOCK_AI_PROVIDER') ?: '',
 'ai_api_key' => getenv('TRACELOCK_AI_KEY') ?: '',
 'ai_model' => getenv('TRACELOCK_AI_MODEL') ?: '',
 'ai_endpoint' => getenv('TRACELOCK_AI_ENDPOINT') ?: '',
];
