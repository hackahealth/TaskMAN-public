<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Guide.php';
$prompts = TaskMan\Guide::prompts();
$root = dirname(__DIR__, 2).'/integrations/local-runner/prompts/';
foreach (['triage','revisions','commitments','briefs','memory_audit','review','overdue','execute'] as $role) {
    $prompt = $prompts['scheduler_'.$role] ?? [];
    if (empty($prompt['title']) || !str_contains($prompt['text'] ?? '', (string)file_get_contents($root.$role.'.md'))
        || !str_contains($prompt['text'], 'outside that runner')) {
        throw new RuntimeException('Missing or diverged shared scheduler mission: '.$role);
    }
}
if (!str_contains($prompts['process_all']['description'], 'Legacy manual')) {
    throw new RuntimeException('Combined legacy workflow must not be recommended for schedulers');
}
echo "SHARED SCHEDULER PROMPTS OK\n";
