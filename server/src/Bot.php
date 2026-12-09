<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * Bale and Telegram bots (same Bot API). A person links their chat once with a code from the app (Settings → ربات),
 * then the bot:
 *  - sends the daily report;
 *  - turns any message into an Inbox item («#CODE متن» puts it straight into that project), voice notes and files
 *    included (voice notes get an AI task to transcribe and split into tasks; 2.1: with an owner-configured speech-to-text
 *    connection the voice is transcribed at once and the task gets the transcript, project from #CODE / code / name);
 *  - answers /report (گزارش), /tasks (کارها), /projects (پروژه‌ها), /ask <سؤال> (پرسش از اسناد پروژه‌ها);
 *  - 1.7: /today, /overdue, /mine (numbered lists, kept per person in settings botlist.<personId>), /done N, /snooze N [days],
 *    /health (admin); task notices carry inline buttons (done / one day later / open) handled as callback_query.
 * Telegram is reached through the relay (Cloudflare Worker) when the server cannot reach api.telegram.org.
 */
final class Bot
{
    public const PLATFORMS = ['bale', 'telegram'];

    public static function secret(string $platform, int $owner): string
    {
        return substr(hash_hmac('sha256', "bot:$platform:$owner", Migrate::secret()), 0, 32);
    }

    public static function webhookUrl(string $platform, int $owner): string
    {
        $base = Http::$baseUrl;
        if ($platform === 'telegram') {
            $relay = (string)(((array)Settings::get($owner, 'telegram'))['relay_url'] ?? '');
            if ($relay !== '') {
                $base = $relay;
            }
        }
        return "$base/api/bot/$platform/$owner/" . self::secret($platform, $owner);
    }

    private static function cfg(int $owner, string $platform): array
    {
        return (array)Settings::get($owner, $platform);
    }

    /** Bot API call. Returns the decoded response or null. */
    public static function api(int $owner, string $platform, string $method, array $params = [], int $timeout = 20): ?array
    {
        $c = self::cfg($owner, $platform);
        $token = (string)($c['token'] ?? '');
        if ($token === '') {
            return null;
        }
        [$url, $headers] = self::endpoint($owner, $platform, "bot$token/$method");
        $res = self::http($url, json_encode($params, JSON_UNESCAPED_UNICODE), ['Content-Type: application/json', ...$headers], $timeout);
        $d = $res === null ? null : json_decode($res, true);
        return is_array($d) ? $d : null;
    }

    private static function endpoint(int $owner, string $platform, string $path): array
    {
        // Optional own Bot API server / proxy (settings bale.api_base, telegram.api_base), e.g. a self-hosted Bot API.
        $base = rtrim((string)(self::cfg($owner, $platform)['api_base'] ?? ''), '/');
        if ($base !== '') {
            return ["$base/$path", []];
        }
        if ($platform === 'bale') {
            return ["https://tapi.bale.ai/$path", []];
        }
        $relay = (string)(self::cfg($owner, 'telegram')['relay_url'] ?? '');
        if ($relay !== '') {
            return ["$relay/tg/$path", ['X-TaskMAN-Relay-Secret: ' . Migrate::relaySecret()]];
        }
        return ["https://api.telegram.org/$path", []];
    }

    public static function http(string $url, ?string $body, array $headers = [], int $timeout = 20): ?string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => false]);
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }
            $r = curl_exec($ch);
            curl_close($ch);
            return is_string($r) ? $r : null;
        }
        $ctx = stream_context_create(['http' => ['method' => $body === null ? 'GET' : 'POST', 'header' => implode("\r\n", $headers),
            'content' => (string)$body, 'timeout' => $timeout, 'ignore_errors' => true]]);
        $r = @file_get_contents($url, false, $ctx);
        return $r === false ? null : $r;
    }

    public static function send(int $owner, string $platform, string $chat, string $text): bool
    {
        foreach (self::chunks($text) as $part) {
            $r = self::api($owner, $platform, 'sendMessage', ['chat_id' => $chat, 'text' => $part]);
            if (!($r['ok'] ?? false)) {
                return false;
            }
        }
        return true;
    }

    /**
     * A message with inline buttons ([[{text, callback_data|url}]]). Bale and Telegram share the Bot API shape. When the
     * buttons are refused (e.g. a link to a local address), the text is sent without the link buttons.
     */
    public static function sendButtons(int $owner, string $platform, string $chat, string $text, array $buttons = []): bool
    {
        if (!$buttons) {
            return self::send($owner, $platform, $chat, $text);
        }
        $parts = self::chunks($text);
        $last = array_pop($parts);
        foreach ($parts as $part) {
            $r = self::api($owner, $platform, 'sendMessage', ['chat_id' => $chat, 'text' => $part], 10);
            if (!($r['ok'] ?? false)) {
                return false;
            }
        }
        $r = self::api($owner, $platform, 'sendMessage', ['chat_id' => $chat, 'text' => $last,
            'reply_markup' => ['inline_keyboard' => $buttons]], 10);
        if ($r !== null && !($r['ok'] ?? false)) {
            $plain = array_values(array_filter(array_map(fn ($row) => array_values(array_filter($row, fn ($b) => !isset($b['url']))), $buttons)));
            $r = self::api($owner, $platform, 'sendMessage', ['chat_id' => $chat, 'text' => $last]
                + ($plain ? ['reply_markup' => ['inline_keyboard' => $plain]] : []), 10);
        }
        return (bool)($r['ok'] ?? false);
    }

    /** @return list<string> */
    private static function chunks(string $text): array
    {
        $out = [];
        while (mb_strlen($text) > 3900) {
            $cut = mb_strrpos(mb_substr($text, 0, 3900), "\n") ?: 3900;
            $out[] = mb_substr($text, 0, $cut);
            $text = mb_substr($text, $cut);
        }
        $out[] = $text;
        return $out;
    }

    // ------------------------------------------------------------ settings page actions

    /** A one-time code the current person sends to the bot to link their chat. */
    public static function linkCode(Actor $a): array
    {
        if ($a->isAgent()) {
            throw new HttpError(403, 'only a person can link a bot chat');
        }
        $code = strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        Db::pdo()->prepare('UPDATE users SET link_code = ? WHERE id = ?')->execute([$code, $a->personId()]);
        $out = ['code' => $code, 'send' => "/start $code"];
        foreach (self::PLATFORMS as $p) {
            $me = self::api($a->userId, $p, 'getMe', [], 10);
            $out[$p] = ($me['ok'] ?? false) ? ['username' => $me['result']['username'] ?? null] : null;
        }
        return $out;
    }

    public static function unlink(Actor $a, array $in): array
    {
        $p = (string)($in['platform'] ?? '');
        if (!in_array($p, self::PLATFORMS, true)) {
            throw new HttpError(400, 'platform must be bale or telegram');
        }
        Db::pdo()->prepare("UPDATE users SET {$p}_chat_id = NULL WHERE id = ?")->execute([$a->personId()]);
        return ['ok' => true];
    }

    /** Register the webhook with Bale / Telegram (after the token is saved). */
    public static function setup(Actor $a, array $in): array
    {
        $a->requireAdmin();
        $p = (string)($in['platform'] ?? '');
        if (!in_array($p, self::PLATFORMS, true)) {
            throw new HttpError(400, 'platform must be bale or telegram');
        }
        if ((string)(self::cfg($a->userId, $p)['token'] ?? '') === '') {
            throw new HttpError(400, "save the $p bot token first");
        }
        $me = self::api($a->userId, $p, 'getMe');
        if (!($me['ok'] ?? false)) {
            throw new HttpError(502, $p === 'telegram'
                ? 'Telegram did not answer: check the token; from Iran set the relay address (Cloudflare Worker) in the Telegram settings'
                : 'Bale did not answer: check the token');
        }
        $url = self::webhookUrl($p, $a->userId);
        $r = self::api($a->userId, $p, 'setWebhook', ['url' => $url]);
        return ['ok' => (bool)($r['ok'] ?? false), 'bot' => $me['result']['username'] ?? null, 'webhook' => $url,
            'response' => $r['description'] ?? null];
    }

    // ------------------------------------------------------------ webhook

    /** POST /api/bot/{platform}/{owner}/{secret}. Returns a JSON reply for the webhook response. */
    public static function handle(string $platform, int $owner, string $secret): array
    {
        if (!in_array($platform, self::PLATFORMS, true) || !hash_equals(self::secret($platform, $owner), $secret)) {
            throw new HttpError(404, 'not found');
        }
        $u = Http::body();
        if (isset($u['callback_query']) && is_array($u['callback_query'])) {
            return self::callback($platform, $owner, $u['callback_query']);
        }
        $m = $u['message'] ?? $u['edited_message'] ?? null;
        if (!is_array($m) || !isset($m['chat']['id'])) {
            return ['ok' => true];
        }
        $chat = (string)$m['chat']['id'];
        $reply = self::process($platform, $owner, $chat, $m);
        if ($reply === null) {
            return ['ok' => true];
        }
        if ($platform === 'telegram') {
            // Answer inside the webhook response: works even when the server cannot reach Telegram.
            return ['method' => 'sendMessage', 'chat_id' => $chat, 'text' => mb_substr($reply, 0, 4000)];
        }
        self::send($owner, $platform, $chat, $reply);
        return ['ok' => true];
    }

    /** The linked person of a chat, or null. */
    private static function personOf(string $platform, int $owner, string $chat): ?int
    {
        $col = $platform . '_chat_id';
        $st = Db::pdo()->prepare("SELECT id FROM users WHERE $col = ? AND (id = ? OR owner_id = ?) AND disabled = 0");
        $st->execute([$chat, $owner, $owner]);
        $uid = $st->fetchColumn();
        return $uid === false ? null : (int)$uid;
    }

    /** Inline button pressed: d:<task id> = done, s:<task id> = one day later. */
    private static function callback(string $platform, int $owner, array $q): array
    {
        $chat = (string)($q['message']['chat']['id'] ?? $q['from']['id'] ?? '');
        $data = (string)($q['data'] ?? '');
        $answer = 'این دکمه دیگر کار نمی‌کند.';
        $uid = $chat === '' ? null : self::personOf($platform, $owner, $chat);
        if ($uid === null) {
            $answer = 'این گفتگو به TaskMAN وصل نیست.';
        } elseif (preg_match('/^([ds]):([0-9a-f-]{36})$/', $data, $mm)) {
            $a = Auth::forPerson($uid, $platform === 'bale' ? 'بله' : 'تلگرام');
            try {
                $answer = $mm[1] === 'd' ? self::finish($a, $mm[2]) : self::postpone($a, $mm[2], 1);
            } catch (HttpError $e) {
                $answer = '⚠️ ' . $e->getMessage();
            }
        }
        $params = ['callback_query_id' => (string)($q['id'] ?? ''), 'text' => mb_substr($answer, 0, 190)];
        if ($platform === 'telegram') {
            return ['method' => 'answerCallbackQuery'] + $params;
        }
        self::api($owner, $platform, 'answerCallbackQuery', $params, 10);
        return ['ok' => true];
    }

    private static function finish(Actor $a, string $taskId): string
    {
        $t = Tasks::get($a, $taskId);
        if ($t['status'] === 'done') {
            return "قبلاً انجام شده بود: «{$t['title']}»";
        }
        Tools::call($a, 'update_task', ['task_id' => $taskId, 'status' => 'done']);
        $next = Recurrence::spawn($a->userId, $taskId, $a);
        $out = "✅ انجام شد: «{$t['title']}»";
        if ($next) {
            $st = Db::pdo()->prepare('SELECT due_at FROM tasks WHERE id = ?');
            $st->execute([$next]);
            $due = $st->fetchColumn();
            $out .= "\n🔁 نوبت بعد" . ($due ? ': ' . Jalali::human((int)$due) . ' ' . Jalali::digits(Jalali::at((int)$due)->format('H:i')) : ' ساخته شد');
        }
        return $out;
    }

    private static function postpone(Actor $a, string $taskId, int $days): string
    {
        $r = Tools::call($a, 'snooze_task', ['task_id' => $taskId, 'days' => $days]);
        $t = Tasks::get($a, $taskId);
        $when = $r['due_at'] ?? $r['remind_at'] ?? null;
        return "⏭ «{$t['title']}» → " . ($when ? Jalali::human((int)$when) : Jalali::digits((string)$days) . ' روز بعد');
    }

    private static function process(string $platform, int $owner, string $chat, array $m): ?string
    {
        $pdo = Db::pdo();
        $text = trim((string)($m['text'] ?? $m['caption'] ?? ''));
        $col = $platform . '_chat_id';
        // Linking: "/start CODE" or just the code.
        if (preg_match('/^(?:\/start\s+)?([A-F0-9]{8})$/i', $text, $mm)) {
            $st = $pdo->prepare('SELECT id, username FROM users WHERE link_code = ? AND (id = ? OR owner_id = ?) AND disabled = 0');
            $st->execute([strtoupper($mm[1]), $owner, $owner]);
            $u = $st->fetch();
            if ($u) {
                $pdo->prepare("UPDATE users SET $col = NULL WHERE $col = ? AND (id = ? OR owner_id = ?)")->execute([$chat, $owner, $owner]);
                $pdo->prepare("UPDATE users SET $col = ?, link_code = NULL WHERE id = ?")->execute([$chat, $u['id']]);
                return "✅ اتصال برقرار شد، {$u['username']}.\n\n" . self::help();
            }
        }
        $st = $pdo->prepare("SELECT id FROM users WHERE $col = ? AND (id = ? OR owner_id = ?) AND disabled = 0");
        $st->execute([$chat, $owner, $owner]);
        $uid = $st->fetchColumn();
        if ($uid === false) {
            return "سلام! برای اتصال، در برنامهٔ TaskMAN به «تنظیمات ← ربات بله و تلگرام» بروید، «کد اتصال» بگیرید و همان را اینجا بفرستید.";
        }
        $a = Auth::forPerson((int)$uid, $platform === 'bale' ? 'بله' : 'تلگرام');
        try {
            return self::command($a, $platform, $owner, $text, $m);
        } catch (HttpError $e) {
            return '⚠️ ' . $e->getMessage();
        }
    }

    private static function help(): string
    {
        return "هر پیامی بفرستید (متن، ویس یا فایل) در صندوق ورودی ثبت می‌شود.\n"
            . "«#کد‌پروژه متن» → مستقیم در همان پروژه.\n"
            . "/report یا «گزارش» → گزارش امروز\n/tasks یا «کارها» → کارهای نزدیک و عقب‌افتاده\n"
            . "/today یا «امروز» → کارهای امروز من\n/overdue یا «عقب‌افتاده» → کارهای عقب‌افتادهٔ من\n"
            . "/mine یا «کارهای من» → همهٔ کارهای باز من\n/done N → شمارهٔ N از آخرین فهرست انجام شد\n"
            . "/snooze N [روز] → شمارهٔ N چند روز (پیش‌فرض ۱) عقب برود\n"
            . "/projects یا «پروژه‌ها» → فهرست پروژه‌ها\n/ask سؤال → جستجو در اسناد و تصمیم‌ها\n"
            . "/health → سلامت سیستم (مدیر)\n/unlink → قطع اتصال";
    }

    private static function command(Actor $a, string $platform, int $owner, string $text, array $m): string
    {
        $cmd = mb_strtolower(preg_replace('/@\S+$/u', '', strtok($text, " \n") ?: '') ?? '');
        $rest = trim(mb_substr($text, mb_strlen(strtok($text, " \n") ?: '')));
        $hasMedia = isset($m['voice']) || isset($m['audio']) || isset($m['document']) || isset($m['photo']) || isset($m['video_note']);
        if (!$hasMedia) {
            switch ($cmd) {
                case '/start':
                case '/help':
                case 'راهنما':
                    return self::help();
                case '/report':
                case 'گزارش':
                    return Digest::build($a)['text'];
                case '/tasks':
                case 'کارها':
                    return self::tasks($a);
                case '/projects':
                case 'پروژه‌ها':
                case 'پروژه ها':
                    return self::projects($a);
                case '/ask':
                case 'سؤال':
                case 'سوال':
                    return $rest === '' ? 'بعد از /ask سؤالتان را بنویسید.' : Insights::askText($a, $rest);
                case '/today':
                case 'امروز':
                    return self::myList($a, 'today');
                case '/overdue':
                case 'عقب‌افتاده':
                case 'عقب افتاده':
                    return self::myList($a, 'overdue');
                case '/mine':
                    return self::myList($a, 'mine');
                case 'کارهای':
                    if (trim($rest) === 'من') {
                        return self::myList($a, 'mine');
                    }
                    break;
                case '/done':
                case 'انجام':
                case '/snooze':
                case 'تعویق':
                    if (!preg_match('/^(\d+)(?:\s+(\d+))?$/', self::latin($rest), $nm)) {
                        if (!in_array($cmd, ['/done', '/snooze'], true)) {
                            break;
                        }
                        return 'شمارهٔ کار را از آخرین فهرست (/today، /overdue یا /mine) بنویسید؛ مثلاً ' . ($cmd === '/done' ? '/done 2' : '/snooze 2 3');
                    }
                    $id = self::fromList($a, (int)$nm[1]);
                    if ($id === null) {
                        return 'این شماره در آخرین فهرست نیست؛ اول /today، /overdue یا /mine را بفرستید.';
                    }
                    return in_array($cmd, ['/done', 'انجام'], true) ? self::finish($a, $id)
                        : self::postpone($a, $id, max(1, min(365, (int)($nm[2] ?? 1))));
                case '/health':
                case 'سلامت':
                    if (!Health::allowed($a)) {
                        return 'سلامت سیستم را فقط مالک یا مدیر می‌بیند.';
                    }
                    return Health::text($a);
                case '/unlink':
                    Db::pdo()->prepare("UPDATE users SET {$platform}_chat_id = NULL WHERE id = ?")->execute([$a->personId()]);
                    return 'اتصال این گفتگو قطع شد.';
            }
        }
        // Anything else: a new Inbox item (or a task in the project named by #CODE).
        $pid = null;
        $pname = null;
        if (preg_match('/^#(\S+)\s*/u', $text, $pm)) {
            $st = Db::pdo()->prepare('SELECT id, name FROM projects WHERE user_id = ? AND deleted = 0 AND (code = ? OR client_code = ?)');
            $st->execute([$a->userId, $pm[1], $pm[1]]);
            if ($p = $st->fetch()) {
                $pid = $p['id'];
                $pname = $p['name'];
                $text = trim(mb_substr($text, mb_strlen($pm[0])));
            }
        }
        $from = $platform === 'bale' ? 'بله' : 'تلگرام';
        $kind = isset($m['voice']) || isset($m['audio']) || isset($m['video_note']) ? 'voice' : ($hasMedia ? 'file' : 'text');
        $media = $hasMedia ? self::downloadMedia($platform, $owner, $m, $kind) : null;
        try {
            // 2.1: a voice note becomes a task right away when the owner configured a speech-to-text connection.
            if ($kind === 'voice' && $media !== null) {
                $reply = self::voiceNow($a, $from, $media, $text, $pid, $pname);
                if ($reply !== null) {
                    return $reply;
                }
            }
            $title = $text !== '' ? mb_substr(strtok($text, "\n") ?: $text, 0, 120)
                : ($kind === 'voice' ? "ویس از $from" : "فایل از $from");
            $tid = Tasks::create($a, ['title' => $title, 'description' => $text !== '' ? $text : null, 'project_id' => $pid])['task_id'];
            Sync::serverUpdate('tasks', $tid, ['source' => 'bot', 'source_ref' => $from]);
            if ($hasMedia && ($media === null || !self::storeMedia($a, $tid, $media, $kind))) {
                return "تسک ثبت شد ولی دریافت فایل از $from نشد (اندازهٔ فایل یا اتصال). «{$title}»";
            }
        } finally {
            if ($media !== null) {
                @unlink($media['tmp']);
            }
        }
        return '✅ ثبت شد' . ($pname ? " در پروژهٔ «{$pname}»" : ' در صندوق ورودی') . ": «{$title}»"
            . ($kind === 'voice' ? "\nویس برای متنی شدن و ساخت تسک به هوش مصنوعی سپرده شد." : '');
    }

    /**
     * Transcribe a downloaded voice note now (AiEngine::transcribeNow; null when no speech-to-text connection exists or
     * it fails) and create the task from the transcript. Returns the chat reply, or null to fall back to the 2.0 path.
     */
    private static function voiceNow(Actor $a, string $from, array $media, string $caption, ?string $pid, ?string $pname): ?string
    {
        $tr = AiEngine::transcribeNow($a, $media['tmp'], $media['name'], $pid, 25);
        if ($tr === null || $tr['text'] === '') {
            return null;
        }
        $projects = [];
        if ($pid === null) {
            $st = Db::pdo()->prepare('SELECT id, name, code, client_code FROM projects WHERE user_id = ? AND deleted = 0');
            $st->execute([$a->userId]);
            foreach ($st->fetchAll() as $p) {
                if ($a->projectIds === null || in_array($p['id'], $a->projectIds, true)) {
                    $projects[] = $p;
                }
            }
        }
        // 2.2: a spoken question is answered, "یادت باشه …" is remembered; everything else becomes a task (below)
        if (VoiceIntent::classify($tr['text']) !== 'task') {
            try {
                $r = VoiceIntent::handle($a, $tr['text'], $pid, $projects, 'bot');
                return "🎙 «" . mb_substr($tr['text'], 0, 200) . "»\n\n" . $r['reply'];
            } catch (HttpError) {
                // fall through: keep the voice as a task
            }
        }
        $v = self::voiceTask($tr['text'], $projects);
        if ($pid === null && $v['project_id'] !== null) {
            $pid = $v['project_id'];
            $pname = $v['project_name'];
        }
        $desc = ($caption !== '' ? $caption . "\n\n" : '') . "متن ویس (خودکار، از $from):\n" . $v['description'];
        try {
            $tid = Tasks::create($a, ['title' => $v['title'], 'description' => $desc, 'project_id' => $pid])['task_id'];
        } catch (HttpError $e) {
            if ($pid === null || $v['project_id'] !== $pid) {
                throw $e;
            }
            // detected project not writable for this person: keep it in the Inbox
            $pid = null;
            $pname = null;
            $tid = Tasks::create($a, ['title' => $v['title'], 'description' => $desc, 'project_id' => null])['task_id'];
        }
        Sync::serverUpdate('tasks', $tid, ['source' => 'bot', 'source_ref' => $from]);
        $stored = self::storeMedia($a, $tid, $media, 'voice', true);
        return "✅ ویس متنی شد و کار ساخته شد" . ($pname ? " در پروژهٔ «{$pname}»" : ' در صندوق ورودی') . ":\n«{$v['title']}»"
            . ($stored ? '' : "\n(فایل صوتی ذخیره نشد؛ متن در توضیحات کار هست.)");
    }

    /**
     * Pure: a transcript → task title (first line, at most 120 characters), description and project. A project is found
     * by «#CODE» anywhere in the text, else by a project code mentioned as a word, else by the longest project name
     * contained in the text (Persian spelling normalised). $projects: rows with id, name, code, client_code.
     * @return array{title:string,description:string,project_id:?string,project_name:?string,matched:?string}
     */
    public static function voiceTask(string $transcript, array $projects): array
    {
        $text = trim(preg_replace("/[ \t]+/u", ' ', $transcript) ?? $transcript);
        $pid = null;
        $pname = null;
        $matched = null;
        $codes = [];
        foreach ($projects as $p) {
            foreach (['code', 'client_code'] as $k) {
                if (($p[$k] ?? '') !== '') {
                    $codes[mb_strtolower(Search::normalize((string)$p[$k]))] = $p;
                }
            }
        }
        if (preg_match_all('/#(\S+)/u', $text, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $hit) {
                $c = mb_strtolower(Search::normalize(rtrim($hit[1], '.,،؛:!?')));
                if (isset($codes[$c])) {
                    [$pid, $pname, $matched] = [$codes[$c]['id'], $codes[$c]['name'], 'hashtag'];
                    $text = trim(preg_replace('/\s*' . preg_quote($hit[0], '/') . '/u', '', $text, 1) ?? $text);
                    break;
                }
            }
        }
        $norm = ' ' . mb_strtolower(Search::normalize($text)) . ' ';
        if ($pid === null) {
            foreach ($codes as $c => $p) {
                if (mb_strlen($c) >= 2 && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($c, '/') . '(?![\p{L}\p{N}])/u', $norm)) {
                    [$pid, $pname, $matched] = [$p['id'], $p['name'], 'code'];
                    break;
                }
            }
        }
        if ($pid === null) {
            $best = 0;
            foreach ($projects as $p) {
                $n = mb_strtolower(Search::normalize((string)$p['name']));
                if (mb_strlen($n) >= 3 && mb_strlen($n) > $best && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($n, '/') . '(?![\p{L}\p{N}])/u', $norm)) {
                    [$pid, $pname, $matched, $best] = [$p['id'], $p['name'], 'name', mb_strlen($n)];
                }
            }
        }
        $first = trim(strtok($text, "\n") ?: $text);
        if (mb_strlen($first) > 120) {
            $cut = mb_substr($first, 0, 119);
            $sp = mb_strrpos($cut, ' ');
            $first = rtrim($sp !== false && $sp > 60 ? mb_substr($cut, 0, $sp) : $cut) . '…';
        }
        return ['title' => $first !== '' ? $first : 'ویس', 'description' => $text, 'project_id' => $pid, 'project_name' => $pname,
            'matched' => $matched];
    }

    /** Download a message's media to a temp file: {tmp, name, mime} or null (too large, no token, network). */
    private static function downloadMedia(string $platform, int $owner, array $m, string $kind): ?array
    {
        $media = $m['voice'] ?? $m['audio'] ?? $m['video_note'] ?? $m['document'] ?? (isset($m['photo']) ? end($m['photo']) : null);
        if (!is_array($media) || empty($media['file_id'])) {
            return null;
        }
        if ((int)($media['file_size'] ?? 0) > 20 * 1024 * 1024) {
            return null;
        }
        $info = self::api($owner, $platform, 'getFile', ['file_id' => $media['file_id']]);
        $path = $info['result']['file_path'] ?? null;
        if (!is_string($path)) {
            return null;
        }
        $token = (string)(self::cfg($owner, $platform)['token'] ?? '');
        [$url, $headers] = self::endpoint($owner, $platform, "file/bot$token/$path");
        $bytes = self::http($url, null, $headers, 60);
        if ($bytes === null || $bytes === '') {
            return null;
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION)) ?: ($kind === 'voice' ? 'ogg' : 'bin');
        if ($ext === 'oga') {
            $ext = 'ogg';
        }
        $name = (string)($media['file_name'] ?? ($kind === 'voice' ? 'voice-' . date('Ymd-His') . ".$ext" : basename($path)));
        $tmp = tempnam(sys_get_temp_dir(), 'tmb');
        file_put_contents($tmp, $bytes);
        return ['tmp' => $tmp, 'name' => $name, 'mime' => (string)($media['mime_type'] ?? '')];
    }

    /** Attach downloaded media to a task (a copy: the caller removes the temp file). */
    private static function storeMedia(Actor $a, string $taskId, array $media, string $kind, bool $transcribed = false): bool
    {
        $copy = tempnam(sys_get_temp_dir(), 'tmb');
        if (!@copy($media['tmp'], $copy)) {
            return false;
        }
        try {
            Attachments::saveFile($a, $copy, $media['name'], ['task_id' => $taskId, 'kind' => $kind === 'voice' ? 'voice' : '',
                'transcribed' => $transcribed], $media['mime']);
        } catch (HttpError) {
            return false;
        } finally {
            @unlink($copy);
        }
        return true;
    }

    private static function latin(string $s): string
    {
        return strtr(trim($s), ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']);
    }

    /** Is the task "mine": assigned to me, or unassigned and created by me (owner: also old tasks without a creator). */
    public static function isMine(Actor $a, array $t): bool
    {
        $pid = $a->personId();
        $as = Notify::ids($t['assignee_ids'] ?? null);
        if ($as) {
            return in_array($pid, $as, true);
        }
        if (($t['assignee_type'] ?? null) === 'agent') {
            return false;
        }
        $by = (int)($t['created_by_id'] ?? 0);
        return $by === $pid || ($by === 0 && $pid === $a->userId);
    }

    /** My open tasks: today | overdue | mine. @return list<array> */
    public static function myTasks(Actor $a, string $mode, int $limit = 20): array
    {
        $tz = Notify::prefs($a->userId, $a->personId())['timezone'];
        $now = Auth::now();
        $day = Jalali::dayStart($now, $tz);
        $where = match ($mode) {
            'today' => 'AND t.due_at >= ? AND t.due_at < ?',
            'overdue' => 'AND t.due_at < ?',
            default => '',
        };
        $args = match ($mode) {
            'today' => [$day, Jalali::ms(Jalali::at($day, $tz)->modify('+1 day'))],
            'overdue' => [$now],
            default => [],
        };
        $st = Db::pdo()->prepare("SELECT t.*, p.name AS project_name FROM tasks t LEFT JOIN projects p ON p.id = t.project_id
                                   WHERE t.user_id = ? AND t.deleted = 0 AND t.status NOT IN ('done', 'cancelled') $where
                                   ORDER BY t.due_at IS NULL, t.due_at, t.priority DESC, t.updated_at DESC LIMIT 1000");
        $st->execute([$a->userId, ...$args]);
        $out = [];
        foreach ($st->fetchAll() as $t) {
            if (count($out) >= $limit) {
                break;
            }
            if (self::isMine($a, $t) && Notify::visible($a, $t)) {
                $out[] = $t;
            }
        }
        return $out;
    }

    private static function myList(Actor $a, string $mode): string
    {
        $list = self::myTasks($a, $mode);
        Settings::set($a->userId, 'botlist.' . $a->personId(), array_column($list, 'id'));
        if (!$list) {
            return ['today' => '✅ برای امروز کاری ندارید.', 'overdue' => '✅ کار عقب‌افتاده‌ای ندارید.', 'mine' => 'کار بازی ندارید.'][$mode];
        }
        $lines = [['today' => '📅 کارهای امروز:', 'overdue' => '⏰ کارهای عقب‌افتاده:', 'mine' => '📌 کارهای من:'][$mode]];
        $now = Auth::now();
        foreach ($list as $i => $t) {
            $due = $t['due_at'] ? ' — ' . ($mode === 'today' ? Jalali::digits(Jalali::at((int)$t['due_at'])->format('H:i')) : Jalali::human((int)$t['due_at']))
                . ((int)$t['due_at'] < $now ? ' ⏰' : '') : '';
            $lines[] = Jalali::digits((string)($i + 1)) . '. ' . (!empty($t['starred']) ? '⭐ ' : '') . $t['title']
                . ($t['project_name'] ? " [{$t['project_name']}]" : '') . $due . ((int)$t['priority'] >= 3 ? ' 🔥' : '')
                . ($t['status'] === 'blocked' ? ' ⛔' : '');
        }
        $lines[] = '';
        $lines[] = 'انجام: /done شماره — تعویق: /snooze شماره [روز]';
        return implode("\n", $lines);
    }

    private static function fromList(Actor $a, int $n): ?string
    {
        $ids = Settings::get($a->userId, 'botlist.' . $a->personId());
        return is_array($ids) && $n >= 1 && isset($ids[$n - 1]) ? (string)$ids[$n - 1] : null;
    }

    private static function tasks(Actor $a): string
    {
        $st = Db::pdo()->prepare("SELECT t.title, t.due_at, t.status, t.project_id, p.name FROM tasks t LEFT JOIN projects p ON p.id = t.project_id
                                   WHERE t.user_id = ? AND t.deleted = 0 AND t.status NOT IN ('done') AND t.parent_id IS NULL
                                   ORDER BY t.due_at IS NULL, t.due_at, t.priority DESC, t.updated_at DESC LIMIT 60");
        $st->execute([$a->userId]);
        $lines = ['📌 کارهای باز:'];
        $n = 0;
        foreach ($st->fetchAll() as $t) {
            if (!$a->canProject($t['project_id']) || $n >= 15) {
                continue;
            }
            $n++;
            $due = $t['due_at'] ? ' — ' . date('m/d', intdiv((int)$t['due_at'], 1000)) . ((int)$t['due_at'] < Auth::now() ? ' ⏰' : '') : '';
            $lines[] = "• {$t['title']}" . ($t['name'] ? " [{$t['name']}]" : ' [ورودی]') . $due . ($t['status'] === 'review' ? ' 🔍' : '');
        }
        return $n ? implode("\n", $lines) : 'کار بازی نیست.';
    }

    private static function projects(Actor $a): string
    {
        $lines = ['📁 پروژه‌ها:'];
        foreach (array_slice(Projects::list($a), 0, 30) as $p) {
            $lines[] = '• ' . $p['name'] . ($p['code'] ? " (#{$p['code']})" : '') . ' — ' . $p['open_tasks'] . ' کار باز';
        }
        return implode("\n", $lines);
    }
}
