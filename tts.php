<?php
// Natural-sounding speech for Pro voice mode (used for Arabic, where browser voices sound robotic).
require_once 'config.php';
require_once __DIR__ . '/auth-lib.php';
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, apikey, Authorization");
if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") { http_response_code(200); exit; }
if (!authTeamOk(false)) { http_response_code(401); exit; }
$in = json_decode(file_get_contents('php://input'), true) ?: [];
$text = trim(mb_substr((string)($in['text'] ?? ''), 0, 3000));
if ($text === '' || !defined('OPENAI_API_KEY') || !OPENAI_API_KEY) { http_response_code(400); exit; }
$ar = preg_match('/[\x{0600}-\x{06FF}]/u', $text);
$ch = curl_init('https://api.openai.com/v1/audio/speech');
curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . OPENAI_API_KEY],
    CURLOPT_POSTFIELDS => json_encode(['model' => 'gpt-4o-mini-tts', 'voice' => (in_array($in['voice'] ?? '', ['onyx','nova','shimmer','ash','sage','echo','coral'], true) ? $in['voice'] : 'onyx'), 'input' => $text, 'response_format' => 'mp3',
        'instructions' => (($in['voice'] ?? 'onyx') === 'onyx' ? 'You are Pro, the same calm, warm, confident male voice every time. ' : 'Keep the same voice and character every time. ') . ($ar ? 'Speak natural Egyptian Arabic, friendly and clear, steady pace and tone.' : 'Speak natural English, friendly and clear, steady pace and tone.')])]);
$audio = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
if ($code !== 200 || !$audio) { http_response_code(502); exit; }
try { require_once __DIR__ . '/usage-lib.php'; usage_record_tts($text, 'gpt-4o-mini-tts', 'pro-voice'); } catch (Throwable $e) {}
header('Content-Type: audio/mpeg');
echo $audio;
