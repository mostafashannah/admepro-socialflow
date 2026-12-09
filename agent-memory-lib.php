<?php
// Personal memory for every AI agent (Pro, Sara, Yahia, Ziad, Mai, Karim).
// When someone corrects an agent or states a lasting preference, the agent adds
// [LESSON:"…"] to its reply; we save it and strip it. Every later call to that agent
// gets its lessons in the system prompt, so it gets smarter over time.
// Stored in client_memory with client_id = "agent:<name>", type = "agent_lesson"
// (shown and editable in Settings → AI Agents → Memory).

const AM_AGENTS = ['pro', 'sara', 'yahia', 'ziad', 'mai', 'karim'];

// Which agent is this call for? Taken from the system prompt's "You are <Name>".
function am_detect_agent($system): ?string {
    $txt = is_array($system) ? implode("\n", array_map(fn($b) => is_array($b) ? (string)($b['text'] ?? '') : (string)$b, $system)) : (string)$system;
    if (!preg_match('/\byou are\s+(?:\*\*)?(pro|sara|yahia|ziad|mai|karim)\b/i', mb_substr($txt, 0, 3000), $m)) return null;
    return strtolower($m[1]);
}

function am_lessons(PDO $pdo, string $agent, int $limit = 40): array {
    try {
        $st = $pdo->prepare("SELECT value FROM client_memory WHERE client_id = ? AND type = 'agent_lesson' ORDER BY updated_at DESC LIMIT " . (int)$limit);
        $st->execute(['agent:' . $agent]);
        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) { return []; }
}

// Adds the agent's lessons + the rule for writing new ones to the system prompt.
function am_inject(PDO $pdo, array $body): array {
    $agent = am_detect_agent($body['system'] ?? '');
    $inUser = false;
    if (!$agent && !empty($body['messages'][0]['content'])) {   // some agents (Sara's task replies) put their persona in the first user message
        $c = $body['messages'][0]['content'];
        $agent = am_detect_agent(is_array($c) ? array_values(array_filter($c, fn($b) => ($b['type'] ?? '') === 'text')) : (string)$c);
        $inUser = (bool)$agent;
    }
    if (!$agent) return [$body, null];
    $lessons = am_lessons($pdo, $agent);
    $block = "\n\n=== YOUR PERSONAL MEMORY (lessons you learned from the team — always follow them) ===\n"
        . ($lessons ? '- ' . implode("\n- ", $lessons) : '(none yet)')
        . "\n\nLEARNING RULE: if in this conversation someone corrects you, says you got something wrong, or states a lasting preference (\"always…\", \"never…\", \"don't…\", \"next time…\"), add ONE line at the very end of your reply: [LESSON:\"the lesson in one short sentence, general enough to reuse; name the client only if it is client-specific\"]. Don't repeat a lesson that is already in your memory. Never add a lesson for one-off task instructions.";
    if ($inUser && empty($body['system'])) $body['system'] = ltrim($block);
    elseif (is_array($body['system'] ?? null)) $body['system'][] = ['type' => 'text', 'text' => $block];
    else $body['system'] = (string)($body['system'] ?? '') . $block;
    return [$body, $agent];
}

function am_save(PDO $pdo, string $agent, string $lesson, string $source = ''): void {
    $lesson = trim(preg_replace('/\s+/', ' ', $lesson));
    if ($lesson === '' || mb_strlen($lesson) > 500 || !in_array($agent, AM_AGENTS, true)) return;
    try {
        $dup = $pdo->prepare("SELECT id FROM client_memory WHERE client_id = ? AND type = 'agent_lesson' AND value = ? LIMIT 1");
        $dup->execute(['agent:' . $agent, $lesson]);
        if ($dup->fetchColumn()) return;
        $pdo->prepare("INSERT INTO client_memory (id, client_id, client_name, `key`, value, type) VALUES (UUID(), ?, ?, ?, ?, 'agent_lesson')")
            ->execute(['agent:' . $agent, ucfirst($agent), 'lesson_' . date('Ymd_His') . '_' . bin2hex(random_bytes(2)), $lesson]);
    } catch (Throwable $e) { error_log('[agent-memory] save failed: ' . $e->getMessage()); }
}

// Pulls [LESSON:"…"] out of an Anthropic response (array), saves it, returns the cleaned response.
function am_capture(PDO $pdo, ?string $agent, array $resp): array {
    if (!$agent || empty($resp['content']) || !is_array($resp['content'])) return $resp;
    foreach ($resp['content'] as $i => $blk) {
        if (($blk['type'] ?? '') !== 'text' || !isset($blk['text'])) continue;
        $resp['content'][$i]['text'] = trim(preg_replace_callback('/\[LESSON:\s*"?([\s\S]*?)"?\]/', function ($m) use ($pdo, $agent) { am_save($pdo, $agent, $m[1]); return ''; }, $blk['text']));
    }
    return $resp;
}
