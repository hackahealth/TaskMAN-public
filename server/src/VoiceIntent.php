<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 2.2 voice-first: a spoken (transcribed) sentence becomes the right action —
 *   question → short answer from documents, decisions and memory (ask_project + recall);
 *   "remember …" → a memory; anything else → a task (project from #CODE / code / name).
 * Used by the Bale/Telegram bot for voice notes and by the voice_command tool (app, Gemini Live, any AI).
 * Replies are short and speakable: no tables, at most ~3 sentences.
 */
final class VoiceIntent
{
    private const Q_START = ['آیا', 'چه', 'چی', 'چرا', 'کی', 'کجا', 'کدام', 'کدوم', 'چند', 'چقدر', 'چطور', 'چگونه', 'وضعیت', 'بگو', 'بپرس',
        'what', 'when', 'where', 'who', 'which', 'how', 'why', 'is', 'are', 'did', 'does', 'status'];
    private const NOTE_START = ['یادت باشه', 'یادم باشه', 'به خاطر بسپار', 'بخاطر بسپار', 'یادداشت کن', 'ثبت کن که', 'remember', 'note that'];

    /** Pure: question | memory | task. */
    public static function classify(string $text): string
    {
        $t = trim(mb_strtolower(Search::normalize($text)));
        foreach (self::NOTE_START as $p) {
            if (str_starts_with($t, $p)) {
                return 'memory';
            }
        }
        if (preg_match('/[؟?]\s*$/u', $t)) {
            return 'question';
        }
        $first = explode(' ', $t)[0] ?? '';
        if (in_array($first, self::Q_START, true) || preg_match('/(چیه|چیست|کیه|کجاست|چنده|چطوره|شد\s*یا\s*نه)\s*$/u', $t)) {
            return 'question';
        }
        return 'task';
    }

    /** Remove the "remember …" lead words. */
    private static function stripLead(string $text): string
    {
        $t = trim($text);
        foreach (self::NOTE_START as $p) {
            if (str_starts_with(mb_strtolower(Search::normalize($t)), $p)) {
                return trim(mb_substr($t, mb_strlen($p)), " :،,\t\n");
            }
        }
        return $t;
    }

    public static function handle(Actor $a, string $text, ?string $pid, array $projects, string $source = 'voice'): array
    {
        $intent = self::classify($text);
        if ($pid === null && $projects) {
            $v = Bot::voiceTask($text, $projects);
            $pid = $v['project_id'];
        }
        if ($intent === 'question') {
            $lines = [];
            if ($pid !== null) {
                foreach (MemoryEngine::recall($a, $text, ['project_id' => $pid, 'limit' => 2, 'max_chars' => 240])['memories'] as $m) {
                    $lines[] = '🧠 ' . $m['content'];
                }
            }
            try {
                $r = Insights::ask($a, ['question' => $text, 'project_id' => $pid, 'limit' => 3]);
                foreach ($r['sources'] as $h) {
                    if ($h['type'] === 'memory') {
                        continue;
                    }
                    $s = $h['source'];
                    $ref = $h['type'] === 'document' ? '📄 ' . ($s['doc_code'] ?: basename((string)$s['path'])) : '✅ ' . ($s['title'] ?? 'تسک');
                    $lines[] = $ref . ': ' . mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$h['passage']) ?? ''), 0, 220);
                }
            } catch (HttpError) {
            }
            $lines = array_slice($lines, 0, 3);
            return ['intent' => 'question', 'project_id' => $pid,
                'reply' => $lines ? implode("\n", $lines) : 'در اسناد، تصمیم‌ها و حافظهٔ پروژه جوابی برای این پرسش پیدا نکردم.'];
        }
        if ($intent === 'memory') {
            $content = self::stripLead($text);
            $r = Memories::remember($a, ['content' => $content, 'project_id' => $pid, 'kind' => 'note', 'tags' => [$source]]);
            return ['intent' => 'memory', 'project_id' => $pid, 'memory_id' => $r['memory_id'],
                'reply' => ($r['action'] === 'duplicate' ? 'این را از قبل به خاطر داشتم.' : 'به خاطر سپردم.') . ' «' . mb_substr($content, 0, 120) . '»'];
        }
        $v = Bot::voiceTask($text, $projects);
        $r = Tasks::create($a, ['title' => $v['title'], 'description' => $v['description'], 'project_id' => $pid]);
        if (empty($r['task_id'])) {
            return ['intent' => 'task', 'project_id' => $pid, 'duplicate_of' => $r['duplicate_of'] ?? null,
                'reply' => 'کاری با همین عنوان از قبل باز است: «' . ($r['title'] ?? $v['title']) . '»'];
        }
        return ['intent' => 'task', 'project_id' => $pid, 'task_id' => $r['task_id'], 'title' => $v['title'],
            'reply' => 'کار ثبت شد: «' . $v['title'] . '»'];
    }

    public static function tools(): array
    {
        return [
            'voice_command' => [
                'description' => 'Voice-first: give what the user SAID (transcript, Persian or English). TaskMAN decides: a question '
                    . 'gets a short speakable answer from documents, decisions and memory; "یادت باشه …" is remembered; anything '
                    . 'else becomes a task (project from #CODE, code or name). Use in voice conversations (e.g. Gemini Live): '
                    . 'read the reply aloud, keep answers short, no tables.',
                'input' => ['type' => 'object', 'properties' => (object)[
                    'text' => ['type' => 'string', 'description' => 'The transcript.'],
                    'project_id' => ['type' => 'string', 'description' => 'Project (optional; found from the text when omitted).'],
                    'intent' => ['type' => 'string', 'enum' => ['auto', 'question', 'task', 'memory'], 'description' => 'Force an intent (default auto).'],
                ], 'required' => ['text']],
                'read' => false,
                'run' => function (Actor $a, array $i) {
                    $a->require('write');
                    $text = Util::str($i, 'text', 4000, true);
                    $pid = Util::id($i, 'project_id', false);
                    if ($pid !== null) {
                        Projects::get($a, $pid);
                    }
                    if (($i['intent'] ?? 'auto') === 'question' && self::classify($text) !== 'question') {
                        $text = rtrim($text) . '؟';
                    } elseif (($i['intent'] ?? 'auto') === 'memory' && self::classify($text) !== 'memory') {
                        $text = 'یادت باشه ' . $text;
                    }
                    $projects = [];
                    if ($pid === null) {
                        foreach (Projects::list($a, false) as $p) {
                            $projects[] = ['id' => $p['id'], 'name' => $p['name'], 'code' => $p['code'] ?? null, 'client_code' => $p['client_code'] ?? null];
                        }
                    }
                    if (($i['intent'] ?? 'auto') === 'task') {
                        $v = Bot::voiceTask($text, $projects);
                        $r = Tasks::create($a, ['title' => $v['title'], 'description' => $v['description'], 'project_id' => $pid ?? $v['project_id']]);
                        return ['intent' => 'task', 'task_id' => $r['task_id'] ?? null, 'reply' => 'کار ثبت شد: «' . $v['title'] . '»'];
                    }
                    return self::handle($a, $text, $pid, $projects, 'voice');
                },
            ],
        ];
    }
}
