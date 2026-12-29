<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only
// Every minute: checks Higgsfield jobs started from WhatsApp Pro and sends the finished image/video back on WhatsApp.
// Crontab:  * * * * * php /var/www/socialflow/higgsfield-wa-cron.php >> /var/log/sf-higgsfield.log 2>&1
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/higgsfield-lib.php';
require_once __DIR__ . '/pro-lib.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$jobs = $pdo->query("SELECT * FROM hf_jobs WHERE status = 'pending' ORDER BY created_at LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
foreach ($jobs as $j) {
    $name = $j['agent'] === 'ziad' ? 'Ziad' : 'Yahia'; $what = $j['kind'] === 'video' ? 'video' : 'image';
    $s = hf_status($j['status_url']);
    $old = time() - strtotime($j['created_at']) > 30 * 60;
    if ($s['status'] === 'completed' && $s['url']) {
        $up = $pdo->prepare("UPDATE hf_jobs SET status = 'done', result_url = ?, finished_at = NOW() WHERE id = ? AND status = 'pending'"); $up->execute([$s['url'], $j['id']]);
        if (!$up->rowCount()) continue;   // the run of the minute before already sent it
        $saved = '';
        if ($j['task_title'] !== '') {
            $t = $pdo->prepare("SELECT id, title FROM posts WHERE title LIKE ? ORDER BY (stage IN ('published','cancelled')), created_at DESC LIMIT 1");
            $t->execute(['%' . $j['task_title'] . '%']);
            if ($task = $t->fetch(PDO::FETCH_ASSOC)) {
                $pdo->prepare("INSERT INTO comments (id, post_id, content, author_name, author_email, audience) VALUES (UUID(), ?, ?, ?, ?, 'internal')")
                    ->execute([$task['id'], ucfirst($what) . " (Higgsfield): {$s['url']}\nPrompt: {$j['prompt']}", $name, $j['agent'] . '@ai.socialflow']);
                $saved = "\nSaved on the task \"{$task['title']}\".";
            }
        }
        if ($j['phone']) sendWhatsAppReply($j['phone'], "*$name:* your $what is ready\n{$s['url']}$saved");
    } elseif ($s['status'] === 'failed' || ($s['status'] === 'completed' && !$s['url']) || $old) {
        $err = $old && $s['status'] !== 'failed' ? 'took longer than 30 minutes' : ($s['error'] ?: 'no media in the reply');
        $up = $pdo->prepare("UPDATE hf_jobs SET status = 'failed', error = ?, finished_at = NOW() WHERE id = ? AND status = 'pending'"); $up->execute([$err, $j['id']]);
        if (!$up->rowCount()) continue;
        if ($j['phone']) sendWhatsAppReply($j['phone'], "*$name:* couldn't make the $what — $err.");
    }
}
