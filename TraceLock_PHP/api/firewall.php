<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/auth.php';
require_once __DIR__.'/../lib/store.php';
require_once __DIR__.'/../lib/engine.php';
require_once __DIR__.'/../lib/doc_inspector.php';
require_once __DIR__.'/../lib/ai_bridge.php';

function fw_respond(array $data, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    exit;
}

$cfg = require __DIR__.'/../config.php';
$authHeader = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
$configuredKey = (string)($cfg['api_key'] ?? '');
$serviceAuthOk = false;
if ($configuredKey !== '' && preg_match('/^Bearer\s+(\S+)$/i', $authHeader, $m)) {
    $serviceAuthOk = hash_equals($configuredKey, $m[1]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fw_respond(['error' => 'Method not allowed'], 405);
if (!$serviceAuthOk) {
    start_auth();
    if (!is_admin()) fw_respond(['error' => 'Administrator sign-in or valid Bearer API key required'], 401);
    if (!csrf_ok((string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) fw_respond(['error' => 'CSRF validation failed'], 403);
}
if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 5 * 1024 * 1024) fw_respond(['error' => 'Request too large (max 5 MB)'], 413);

try {
    $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    $isMultipart = str_contains($contentType, 'multipart/form-data');

    $pdfFlags = [];
    $pdfDetails = [];
    $fileMeta = null;

    if ($isMultipart) {
        $action = (string)($_POST['action'] ?? 'summarize');
        $source = (string)($_POST['source'] ?? 'pdf');
        $agentId = (string)($_POST['agent_id'] ?? 'workspace-assistant-01');
        $autoHarden = ($_POST['auto_harden'] ?? '1') !== '0';
        $autoQuarantine = ($_POST['auto_quarantine'] ?? '1') !== '0';
        $content = (string)($_POST['content'] ?? '');

        if (!empty($_FILES['file']) && is_array($_FILES['file'])) {
            $err = (int)($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($err !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException('File upload failed (error code '.$err.')');
            }
            $name = (string)($_FILES['file']['name'] ?? 'upload');
            $tmpPath = (string)($_FILES['file']['tmp_name'] ?? '');
            $size = (int)($_FILES['file']['size'] ?? 0);
            if ($size <= 0 || $size > 5 * 1024 * 1024 || !is_uploaded_file($tmpPath)) {
                throw new InvalidArgumentException('Uploaded file must be between 1 byte and 5 MB');
            }
            $rawBytes = (string)file_get_contents($tmpPath);
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $doc = inspect_uploaded_file($rawBytes, $ext, $name);
            $pdfFlags = $doc['file_flags'];
            $pdfDetails = $doc['details'];
            $extracted = $doc['extracted_text'];
            if ($extracted === '' && !$pdfFlags) {
                $extracted = '[Binary '.$doc['type'].' file with no extractable ASCII text]';
            }
            $content = trim($content !== '' ? $content."\n".$extracted : $extracted);
            if ($doc['type'] === 'pdf') {
                $source = 'pdf';
            } elseif (!in_array($source, ['pdf', 'webpage', 'email', 'external', 'user'], true)) {
                $source = 'external';
            }
            $fileMeta = ['name' => $name, 'type' => $doc['type'], 'size' => $size, 'extracted_chars' => strlen($extracted)];
        }
        $body = [
            'action' => $action,
            'source' => $source,
            'agent_id' => $agentId,
            'content' => substr($content, 0, 50000),
            'recipient' => (string)($_POST['recipient'] ?? ''),
            'resource' => (string)($_POST['resource'] ?? ''),
            'session' => $_POST['session'] ?? null,
            'view' => (string)($_POST['view'] ?? ''),
        ];
        if ($body['session'] === null || $body['session'] === '') unset($body['session']);
    } else {
        $body = json_decode((string)file_get_contents('php://input'), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($body)) throw new InvalidArgumentException('JSON object required');
        $autoHarden = (bool)($body['auto_harden'] ?? true);
        $autoQuarantine = (bool)($body['auto_quarantine'] ?? true);

        if (!empty($body['pdf_base64']) && is_string($body['pdf_base64'])) {
            $rawBytes = base64_decode($body['pdf_base64'], true);
            if ($rawBytes === false || !is_pdf_binary($rawBytes)) {
                throw new InvalidArgumentException('Invalid base64 PDF payload');
            }
            $pdf = inspect_pdf($rawBytes);
            $pdfFlags = $pdf['pdf_flags'];
            $pdfDetails = $pdf['details'];
            $extracted = $pdf['extracted_text'];
            $existing = (string)($body['content'] ?? '');
            $body['content'] = substr(trim($existing !== '' ? $existing."\n".$extracted : $extracted), 0, 50000);
            $body['source'] = 'pdf';
            $fileMeta = ['name' => (string)($body['filename'] ?? 'payload.pdf'), 'type' => 'pdf', 'size' => strlen($rawBytes), 'extracted_chars' => strlen($extracted)];
        }
    }

    // Service credentials do not authenticate end-user intent.
    if ($serviceAuthOk) {
        if (($body['source'] ?? $body['source_context'] ?? 'user') === 'user') $body['source'] = 'external';
        $body['agent_id'] = 'service-'.substr(hash('sha256',$configuredKey),0,20);
    }
    $req = request_from($body);
    $req['pdf_flags'] = $pdfFlags;
    $req['pdf_details'] = $pdfDetails;

    $result = state_tx($cfg, static function (array &$s) use ($req, $autoHarden, $autoQuarantine): array {
        return run_firewall($s, $req, [
            'auto_harden' => $autoHarden,
            'auto_quarantine' => $autoQuarantine,
        ]);
    });
    if ($fileMeta !== null) {
        $result['file'] = $fileMeta;
    }
    if (!empty($result['ai_forwarded'])) {
        $result['ai_response'] = ai_forward_request($req['action'], $req['content'], $cfg);
    }
    fw_respond($result);
} catch (InvalidArgumentException | JsonException $e) {
    fw_respond(['error' => 'Invalid request: '.$e->getMessage()], 400);
} catch (Throwable $e) {
    error_log('TraceLock Firewall: '.get_class($e));
    fw_respond(['error' => 'Security service unavailable; no operation authorized.'], 503);
}
