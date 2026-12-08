<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // library
// One rule for every lead phone (app form, WhatsApp Pro, …). Returns ['ok'=>true,'phone'=>'+20…'] or ['ok'=>false,'error'=>…].
// Egypt: 01X XXXX XXXX / 1X… / +20 1X… → +201XXXXXXXXX (X after 1 = 0,1,2,5). Saudi: 05… / 5… / +966 5… → +9665XXXXXXXX.
// Other countries: full number with the country code (8–15 digits).
function lead_phone_check(string $raw): array {
    $d = preg_replace('/\D/', '', $raw);
    if ($d === '') return ['ok' => false, 'error' => 'The phone number is missing.'];
    if (str_starts_with($d, '00')) $d = substr($d, 2);
    if (preg_match('/^01[0125]\d{8}$/', $d)) $d = '2' . $d;
    elseif (preg_match('/^1[0125]\d{8}$/', $d)) $d = '20' . $d;
    elseif (preg_match('/^05\d{8}$/', $d)) $d = '966' . substr($d, 1);
    elseif (preg_match('/^5\d{8}$/', $d)) $d = '966' . $d;
    if (in_array($d, ['201000370140', '201000531842'], true)) return ['ok' => false, 'error' => "That's one of admepro's own numbers, not the lead's."];
    if (str_starts_with($d, '20')) return preg_match('/^201[0125]\d{8}$/', $d) ? ['ok' => true, 'phone' => '+' . $d]
        : ['ok' => false, 'error' => "\"$raw\" isn't a valid Egyptian mobile. It must be 11 digits starting 010, 011, 012 or 015 (or +20 then 10 digits)."];
    if (str_starts_with($d, '966')) return preg_match('/^9665\d{8}$/', $d) ? ['ok' => true, 'phone' => '+' . $d]
        : ['ok' => false, 'error' => "\"$raw\" isn't a valid Saudi mobile. It must be 05XXXXXXXX (or +966 5 then 8 digits)."];
    if ($d[0] === '0' || strlen($d) < 8 || strlen($d) > 15) return ['ok' => false, 'error' => "\"$raw\" isn't a full phone number. Write it with the country code, e.g. +20 10 1234 5678 or +966 55 123 4567."];
    return ['ok' => true, 'phone' => '+' . $d];
}
