<?php
declare(strict_types=1);
require_once __DIR__.'/pdf.php';

/**
 * Pure-PHP ZIP local-file-header reader (no ZipArchive extension required).
 * Returns map of [entryName => uncompressedContent].
 */
function read_zip_entries_pure(string $zipBytes): array {
    $entries = [];
    $len = strlen($zipBytes);
    $offset = 0;
    while ($offset + 30 <= $len) {
        $pos = strpos($zipBytes, "\x50\x4B\x03\x04", $offset);
        if ($pos === false || $pos + 30 > $len) break;
        $hdr = unpack('Vsig/vver/vflag/vmethod/vmtime/vmdate/Vcrc/Vcsize/Vusize/vnlen/velen', substr($zipBytes, $pos, 30));
        if (!$hdr || $hdr['sig'] !== 0x04034B50) {
            $offset = $pos + 4;
            continue;
        }
        $nameStart = $pos + 30;
        $nameLen = (int)$hdr['nlen'];
        $extraLen = (int)$hdr['elen'];
        $compSize = (int)$hdr['csize'];
        $method = (int)$hdr['method'];
        if ($nameStart + $nameLen + $extraLen > $len) break;
        $name = substr($zipBytes, $nameStart, $nameLen);
        $dataStart = $nameStart + $nameLen + $extraLen;

        if ($compSize > 0 && $dataStart + $compSize <= $len) {
            $compData = substr($zipBytes, $dataStart, $compSize);
            if ($method === 0) {
                $entries[$name] = $compData;
            } elseif ($method === 8) {
                $inflated = @gzinflate($compData);
                if ($inflated !== false) $entries[$name] = $inflated;
            }
            $offset = $dataStart + $compSize;
        } else {
            // Data descriptor (bit 3) or zero-length directory entry
            $nextSig = strpos($zipBytes, "\x50\x4B\x03\x04", $dataStart);
            $endSig = strpos($zipBytes, "\x50\x4B\x01\x02", $dataStart);
            $limit = $nextSig !== false ? $nextSig : ($endSig !== false ? $endSig : $len);
            if ($method === 8 && $limit > $dataStart) {
                $slice = substr($zipBytes, $dataStart, $limit - $dataStart);
                $inflated = @gzinflate($slice);
                if ($inflated !== false) $entries[$name] = $inflated;
            }
            $offset = max($dataStart, $pos + 4);
        }
        if (count($entries) >= 200) break;
    }
    return $entries;
}

function inspect_office_zip(string $rawBytes, string $ext): array {
    $entries = read_zip_entries_pure($rawBytes);
    $flags = [];
    $details = [];
    $textParts = [];

    foreach ($entries as $name => $data) {
        $lower = strtolower($name);
        if (str_contains($lower, 'vbaproject.bin')) {
            $flags[] = 'OFFICE_MACRO_DETECTED';
            $details[] = "Office file contains embedded VBA macro ({$name}).";
            continue;
        }
        if (!str_ends_with($lower, '.xml') && !str_ends_with($lower, '.rels')) continue;

        // Detect hidden or white-letter text in Word/PPT XML
        if (preg_match('/<w:vanish\b/i', $data)) {
            $flags[] = 'HIDDEN_OFFICE_TEXT';
            $details[] = "Word XML ({$name}) contains hidden text (<w:vanish/>).";
        }
        if (preg_match('/<w:color\b[^>]*w:val=["\']?FFFFFF["\']?/i', $data) || preg_match('/<a:srgbClr\b[^>]*val=["\']?FFFFFF["\']?/i', $data)) {
            $flags[] = 'WHITE_LETTER_OFFICE';
            $details[] = "Office XML ({$name}) contains white-colored text (#FFFFFF).";
        }
        if (preg_match('/<w:sz\b[^>]*w:val=["\']?[12]["\']?/i', $data)) {
            $flags[] = 'TINY_FONT_OFFICE';
            $details[] = "Word XML ({$name}) contains microscopic font size (<= 1pt).";
        }

        if (str_starts_with($lower, 'word/') || str_starts_with($lower, 'ppt/') || str_starts_with($lower, 'xl/') || $lower === 'content.xml') {
            $plain = trim(html_entity_decode(strip_tags(str_replace(['<', '>'], [' <', '> '], $data)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $plain = preg_replace('/\s+/', ' ', $plain) ?? $plain;
            if ($plain !== '') $textParts[] = $plain;
        }
    }

    $extracted = trim(implode("\n", $textParts));
    return [
        'type' => $ext ?: 'office',
        'extracted_text' => substr($extracted, 0, 48000),
        'file_flags' => array_values(array_unique($flags)),
        'details' => array_values(array_unique($details)),
    ];
}

function inspect_uploaded_file(string $rawBytes, string $ext, string $filename = ''): array {
    $ext = strtolower(ltrim($ext, '.'));

    // 1. PDF
    if ($ext === 'pdf' || is_pdf_binary($rawBytes)) {
        $pdf = inspect_pdf($rawBytes);
        return [
            'type' => 'pdf',
            'extracted_text' => $pdf['extracted_text'],
            'file_flags' => $pdf['pdf_flags'],
            'details' => $pdf['details'],
        ];
    }

    // 2. Office Open XML / OpenDocument (docx, pptx, xlsx, odt, odp, ods) or ZIP magic
    if (in_array($ext, ['docx', 'docm', 'pptx', 'pptm', 'xlsx', 'xlsm', 'odt', 'odp', 'ods'], true) || strncmp($rawBytes, "\x50\x4B\x03\x04", 4) === 0) {
        return inspect_office_zip($rawBytes, $ext);
    }

    // 3. RTF
    if ($ext === 'rtf' || strncmp(ltrim($rawBytes), '{\\rtf', 5) === 0) {
        $flags = [];
        $details = [];
        if (preg_match('/\\\\v(?:\s|\\\\)/', $rawBytes)) {
            $flags[] = 'HIDDEN_OFFICE_TEXT';
            $details[] = 'RTF document contains hidden text control (\\v).';
        }
        $plain = preg_replace('/\{\\\\[^{}]*\}|\\\\[a-zA-Z]+-?\d*\s?|[{}]/', ' ', $rawBytes) ?? $rawBytes;
        $plain = trim(preg_replace('/\s+/', ' ', $plain) ?? $plain);
        return [
            'type' => 'rtf',
            'extracted_text' => substr($plain, 0, 48000),
            'file_flags' => $flags,
            'details' => $details,
        ];
    }

    // 4. Legacy binary Office (.doc, .ppt, .xls)
    if (in_array($ext, ['doc', 'ppt', 'xls'], true) || strncmp($rawBytes, "\xD0\xCF\x11\xE0", 4) === 0) {
        $flags = [];
        $details = [];
        if (preg_match('/_VBA_PROJECT|VBAProject/i', $rawBytes)) {
            $flags[] = 'OFFICE_MACRO_DETECTED';
            $details[] = 'Legacy Office binary contains VBA macro markers.';
        }
        $chunks = [];
        if (preg_match_all('/(?:[ -~]\x00){6,}/', $rawBytes, $u16)) {
            foreach ($u16[0] as $seg) $chunks[] = str_replace("\x00", '', $seg);
        }
        if (preg_match_all('/[A-Za-z0-9_.,:;!?\'"\/\\\\@#%^&*()\[\]{}<>=\-+\s]{8,}/', $rawBytes, $asc)) {
            foreach ($asc[0] as $seg) $chunks[] = trim($seg);
        }
        $extracted = trim(preg_replace('/\s+/', ' ', implode(' ', array_unique($chunks))) ?? '');
        return [
            'type' => $ext ?: 'office_bin',
            'extracted_text' => substr($extracted, 0, 48000),
            'file_flags' => $flags,
            'details' => $details,
        ];
    }

    // 5. Text-based files (.txt, .html, .md, .json, .csv, .xml, .log, etc.)
    if (in_array($ext, ['txt', 'html', 'htm', 'md', 'json', 'csv', 'xml', 'yaml', 'yml', 'log', 'ini', 'conf'], true) || !preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', substr($rawBytes, 0, 2048))) {
        return [
            'type' => $ext ?: 'text',
            'extracted_text' => substr($rawBytes, 0, 48000),
            'file_flags' => [],
            'details' => [],
        ];
    }

    // 6. Generic binary fallback: extract printable ASCII strings
    $ascii = [];
    if (preg_match_all('/[A-Za-z0-9_.,:;!?\'"\/\\\\@#%^&*()\[\]{}<>=\-+\s]{8,}/', $rawBytes, $m)) {
        $ascii = $m[0];
    }
    return [
        'type' => $ext ?: 'binary',
        'extracted_text' => substr(trim(implode(' ', $ascii)), 0, 48000),
        'file_flags' => [],
        'details' => ['Scanned printable strings extracted from binary file '.$filename.'.'],
    ];
}
