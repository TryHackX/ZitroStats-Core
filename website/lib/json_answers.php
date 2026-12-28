<?php
// The JSON answers to the scripts of the pages: the status, an ETag (304 when the browser has the answer already), gzip.
declare(strict_types=1);

// $age: how long a browser keeps an answer with an ETag, in seconds
function api_json_headers(int $code, string $etag = '', int $age = 300): void
{
    header('Vary: Accept-Encoding');
    if ($etag !== '') {
        $etag = '"' . $etag . '"';
        header('ETag: ' . $etag);
        header('Cache-Control: public, max-age=' . $age);
        if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
            http_response_code(304);
            exit;
        }
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    if (!ini_get('zlib.output_compression') && strpos((string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') !== false) {
        ob_start('ob_gzhandler', 32768);
    }
}

// 304 when the browser already has this answer: checked before the answer is read or parsed
function api_not_modified(string $etag, int $age = 300): void
{
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === '"' . $etag . '"') api_out(304, null, $etag, $age);
}

function api_out(int $code, $data, string $etag = '', int $age = 300): void
{
    api_json_headers($code, $etag, $age);
    echo is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}
