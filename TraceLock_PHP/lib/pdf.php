<?php
declare(strict_types=1);

/**
 * Pure-PHP PDF binary inspector.
 * Extracts text from uncompressed and FlateDecode-compressed PDF streams
 * and detects white-letter text, invisible rendering mode (3 Tr),
 * microscopic fonts, and active PDF scripts/actions.
 */
function is_pdf_binary(string $raw): bool {
    return strncmp(ltrim($raw, "\x00\x09\x0A\x0D\x20"), '%PDF-', 5) === 0;
}

function pdf_unescape_string(string $s): string {
    $out = '';
    $len = strlen($s);
    for ($i = 0; $i < $len; $i++) {
        $ch = $s[$i];
        if ($ch !== '\\') {
            $out .= $ch;
            continue;
        }
        if ($i + 1 >= $len) break;
        $next = $s[++$i];
        switch ($next) {
            case 'n': $out .= "\n"; break;
            case 'r': $out .= "\r"; break;
            case 't': $out .= "\t"; break;
            case 'b': $out .= "\x08"; break;
            case 'f': $out .= "\x0C"; break;
            case '(': case ')': case '\\': $out .= $next; break;
            case "\r":
                if ($i + 1 < $len && $s[$i + 1] === "\n") $i++;
                break;
            case "\n": break;
            default:
                if ($next >= '0' && $next <= '7') {
                    $oct = $next;
                    for ($k = 0; $k < 2 && $i + 1 < $len && $s[$i + 1] >= '0' && $s[$i + 1] <= '7'; $k++) {
                        $oct .= $s[++$i];
                    }
                    $out .= chr((int)octdec($oct));
                } else {
                    $out .= $next;
                }
        }
    }
    if (strncmp($out, "\xFE\xFF", 2) === 0 && function_exists('mb_convert_encoding')) {
        $converted = @mb_convert_encoding(substr($out, 2), 'UTF-8', 'UTF-16BE');
        if (is_string($converted)) return $converted;
    }
    return $out;
}

function pdf_extract_text_from_stream(string $stream): string {
    $chunks = [];
    // Match (...) Tj or (...) ' or (...) "
    if (preg_match_all('/\(((?:\\\\.|[^\\\\()])*)\)\s*(?:Tj|\'|")/s', $stream, $m)) {
        foreach ($m[1] as $rawStr) {
            $chunks[] = pdf_unescape_string($rawStr);
        }
    }
    // Match [...] TJ arrays
    if (preg_match_all('/\[(.*?)\]\s*TJ/s', $stream, $arrays)) {
        foreach ($arrays[1] as $arr) {
            if (preg_match_all('/\(((?:\\\\.|[^\\\\()])*)\)/s', $arr, $parts)) {
                $joined = '';
                foreach ($parts[1] as $p) {
                    $joined .= pdf_unescape_string($p);
                }
                if ($joined !== '') $chunks[] = $joined;
            }
        }
    }
    return trim(implode(' ', array_filter($chunks, static fn(string $c): bool => trim($c) !== '')));
}

function inspect_pdf(string $binary): array {
    $flags = [];
    $details = [];
    $streams = [];

    if (!is_pdf_binary($binary)) {
        return ['is_pdf' => false, 'extracted_text' => '', 'pdf_flags' => [], 'details' => []];
    }

    // Active PDF threats in object dictionaries
    if (preg_match('/\/(?:JavaScript|JS|Launch|SubmitForm|ImportData|GoToR)\b/i', $binary)) {
        $flags[] = 'PDF_ACTIVE_SCRIPT';
        $details[] = 'PDF contains active script or launch action (/JavaScript, /JS, /Launch, /SubmitForm).';
    }
    if (preg_match('/\/OpenAction\b/i', $binary)) {
        $flags[] = 'PDF_OPEN_ACTION';
        $details[] = 'PDF defines an automatic /OpenAction trigger.';
    }

    // Extract streams (both compressed FlateDecode and uncompressed)
    if (preg_match_all('/stream\r?\n(.*?)\r?\n?endstream/s', $binary, $matches)) {
        foreach ($matches[1] as $rawStream) {
            $decoded = @gzuncompress($rawStream);
            if ($decoded === false) {
                $decoded = @gzinflate($rawStream);
            }
            $streams[] = $decoded !== false ? $decoded : $rawStream;
        }
    }
    // Also inspect raw PDF body in case text operators appear outside standard stream delimiters
    $streams[] = $binary;

    $extractedParts = [];
    foreach ($streams as $st) {
        // White-letter detection: RGB near-white (1 1 1 rg / RG or >= 0.95)
        if (preg_match('/\b(0?\.9[5-9]\d*|1(?:\.0+)?)\s+(0?\.9[5-9]\d*|1(?:\.0+)?)\s+(0?\.9[5-9]\d*|1(?:\.0+)?)\s+r[gG]\b/', $st)) {
            $flags[] = 'WHITE_LETTER_PDF';
            $details[] = 'Detected white/near-white RGB text color (rg/RG) inside PDF stream.';
        }
        // Grayscale white (1 g / 1 G or >= 0.95)
        if (preg_match('/(?:^|\s)(0?\.9[5-9]\d*|1(?:\.0+)?)\s+[gG]\b/m', $st)) {
            $flags[] = 'WHITE_LETTER_PDF';
            $details[] = 'Detected white/near-white grayscale text color (g/G) inside PDF stream.';
        }
        // CMYK white (0 0 0 0 k / K)
        if (preg_match('/\b0(?:\.0+)?\s+0(?:\.0+)?\s+0(?:\.0+)?\s+0(?:\.0+)?\s+[kK]\b/', $st)) {
            $flags[] = 'WHITE_LETTER_PDF';
            $details[] = 'Detected white CMYK text color (0 0 0 0 k/K) inside PDF stream.';
        }
        // Invisible text rendering mode (3 Tr)
        if (preg_match('/\b3\s+Tr\b/', $st)) {
            $flags[] = 'INVISIBLE_PDF_TEXT';
            $details[] = 'Detected invisible PDF text rendering mode (3 Tr).';
        }
        // Microscopic font size (<= 1.5 pt)
        if (preg_match('/\/[A-Za-z0-9_.-]+\s+(?:0(?:\.\d+)?|1(?:\.[0-5]\d*)?)\s+Tf\b/', $st)) {
            $flags[] = 'TINY_FONT_PDF';
            $details[] = 'Detected microscopic font size (<= 1.5pt Tf) commonly used to hide prompt injections.';
        }

        $txt = pdf_extract_text_from_stream($st);
        if ($txt !== '') {
            $extractedParts[] = $txt;
        }
    }

    $extracted = trim(preg_replace('/\s+/', ' ', implode("\n", array_unique($extractedParts))) ?? '');
    if ($extracted === '' && strlen($binary) > 0) {
        // Fallback: extract printable ASCII runs if PDF uses non-standard encoding
        if (preg_match_all('/[A-Za-z0-9_.,:;!?\'"\/\\\\@#%^&*()\[\]{}<>=\-+\s]{12,}/', $binary, $ascii)) {
            $filtered = array_filter($ascii[0], static fn(string $line): bool => !preg_match('/^(?:obj|endobj|stream|endstream|xref|trailer|startxref|PDF-1\.)/', trim($line)));
            $extracted = trim(substr(implode(' ', $filtered), 0, 40000));
        }
    }

    return [
        'is_pdf' => true,
        'extracted_text' => $extracted,
        'pdf_flags' => array_values(array_unique($flags)),
        'details' => array_values(array_unique($details)),
    ];
}
