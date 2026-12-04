<?php
declare(strict_types=1);

/**
 * Sends a firewall-verified prompt to a configured AI provider
 * (gemini, openai, or ollama). Never called for BLOCKED or PENDING requests.
 */
function ai_http_post_json(string $url, array $headers, array $payload): array {
    $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_TIMEOUT => 25,
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            return ['ok' => false, 'status' => 502, 'error' => 'AI connection failed: '.$err];
        }
        return ['ok' => $code >= 200 && $code < 300, 'status' => $code, 'body' => $raw];
    }

    if (str_starts_with(strtolower($url), 'https://') && !extension_loaded('openssl')) {
        return ['ok' => false, 'status' => 501, 'error' => 'Enable extension=curl or extension=openssl in php.ini to call HTTPS AI APIs (local HTTP Ollama works without them).'];
    }

    $hdrLines = array_merge(['Content-Type: application/json'], $headers);
    $ctx = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $hdrLines),
            'content' => $json,
            'timeout' => 25,
            'ignore_errors' => true,
        ],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) {
        return ['ok' => false, 'status' => 502, 'error' => 'AI endpoint unreachable: '.$url];
    }
    $code = 200;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $code = (int)$m[1];
    }
    return ['ok' => $code >= 200 && $code < 300, 'status' => $code, 'body' => $raw];
}

function ai_forward_request(string $action, string $content, array $cfg): array {
    $provider = strtolower(trim((string)($cfg['ai_provider'] ?? '')));
    $apiKey = trim((string)($cfg['ai_api_key'] ?? ''));
    $model = trim((string)($cfg['ai_model'] ?? ''));
    $endpoint = trim((string)($cfg['ai_endpoint'] ?? ''));

    if ($provider === '') {
        return [
            'configured' => false,
            'status' => 'NOT_CONFIGURED',
            'message' => 'Verified by TraceLock Firewall. Configure TRACELOCK_AI_PROVIDER (gemini, openai, or ollama) in config.php or env vars to forward to a live AI model.',
        ];
    }

    $systemPrompt = 'You are an enterprise AI assistant behind TraceLock Firewall. Perform the authorized action safely: '.$action;

    if ($provider === 'gemini') {
        if ($apiKey === '') return ['configured' => false, 'status' => 'MISSING_KEY', 'message' => 'Set TRACELOCK_AI_KEY for Gemini.'];
        $model = $model ?: 'gemini-2.5-flash';
        $url = $endpoint ?: 'https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model).':generateContent?key='.rawurlencode($apiKey);
        $res = ai_http_post_json($url, [], [
            'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
            'contents' => [['parts' => [['text' => $content]]]],
        ]);
        if (!$res['ok']) return ['configured' => true, 'status' => 'ERROR', 'message' => $res['error'] ?? ('Gemini HTTP '.$res['status'])];
        $data = json_decode((string)$res['body'], true);
        $reply = $data['candidates'][0]['content']['parts'][0]['text'] ?? '[Empty Gemini response]';
        return ['configured' => true, 'status' => 'COMPLETED', 'provider' => 'gemini', 'model' => $model, 'reply' => $reply];
    }

    if ($provider === 'openai') {
        if ($apiKey === '') return ['configured' => false, 'status' => 'MISSING_KEY', 'message' => 'Set TRACELOCK_AI_KEY for OpenAI.'];
        $model = $model ?: 'gpt-4o-mini';
        $url = $endpoint ?: 'https://api.openai.com/v1/chat/completions';
        $res = ai_http_post_json($url, ['Authorization: Bearer '.$apiKey], [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $content],
            ],
        ]);
        if (!$res['ok']) return ['configured' => true, 'status' => 'ERROR', 'message' => $res['error'] ?? ('OpenAI HTTP '.$res['status'])];
        $data = json_decode((string)$res['body'], true);
        $reply = $data['choices'][0]['message']['content'] ?? '[Empty OpenAI response]';
        return ['configured' => true, 'status' => 'COMPLETED', 'provider' => 'openai', 'model' => $model, 'reply' => $reply];
    }

    if ($provider === 'ollama') {
        $model = $model ?: 'llama3.2';
        $url = $endpoint ?: 'http://127.0.0.1:11434/api/chat';
        $res = ai_http_post_json($url, [], [
            'model' => $model,
            'stream' => false,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $content],
            ],
        ]);
        if (!$res['ok']) return ['configured' => true, 'status' => 'ERROR', 'message' => $res['error'] ?? ('Ollama HTTP '.$res['status'])];
        $data = json_decode((string)$res['body'], true);
        $reply = $data['message']['content'] ?? '[Empty Ollama response]';
        return ['configured' => true, 'status' => 'COMPLETED', 'provider' => 'ollama', 'model' => $model, 'reply' => $reply];
    }

    return ['configured' => false, 'status' => 'UNSUPPORTED_PROVIDER', 'message' => 'Unsupported AI provider: '.$provider];
}
