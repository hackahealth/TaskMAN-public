<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * Which AI does what:
 *  - connected models (agents with their kind, reported model and MCP client);
 *  - live AI activity per project (tasks an AI holds now, scheduled jobs running / planned, recent AI actions);
 *  - a suggested model, version and effort per task (set by the user / an AI, or computed from the task).
 */
final class Ai
{
    public const EFFORTS = ['low', 'medium', 'high', 'max'];
    private const ACTIVE_DAYS = 30;

    /** Default model per agent kind and tier. Editable with set_model_catalog (stored in meta). */
    private const DEFAULT_CATALOG = [
        'claude' => ['top' => 'claude-opus-5-5', 'balanced' => 'claude-sonnet-5-5', 'fast' => 'claude-haiku-5-5'],
        'gpt' => ['top' => 'gpt-5 (thinking)', 'balanced' => 'gpt-5', 'fast' => 'gpt-5-mini'],
        'gemini' => ['top' => 'gemini-2.5-pro', 'balanced' => 'gemini-2.5-pro', 'fast' => 'gemini-2.5-flash'],
        'local' => ['top' => 'local (LM Studio)', 'balanced' => 'local (LM Studio)', 'fast' => 'local (LM Studio)'],
        'other' => ['top' => 'best available', 'balanced' => 'default', 'fast' => 'fast'],
    ];

    public static function catalog(): array
    {
        $st = Db::pdo()->prepare("SELECT v FROM meta WHERE k = 'model_catalog'");
        $st->execute();
        $saved = json_decode((string)$st->fetchColumn(), true);
        $cat = self::DEFAULT_CATALOG;
        if (is_array($saved)) {
            foreach ($saved as $kind => $tiers) {
                if (isset($cat[$kind]) && is_array($tiers)) {
                    foreach (['top', 'balanced', 'fast'] as $t) {
                        if (isset($tiers[$t]) && is_string($tiers[$t]) && trim($tiers[$t]) !== '') {
                            $cat[$kind][$t] = mb_substr(trim($tiers[$t]), 0, 64);
                        }
                    }
                }
            }
        }
        return $cat;
    }

    public static function setCatalog(Actor $a, array $in): array
    {
        $a->require('write');
        if ($a->isAgent()) {
            throw new HttpError(403, 'only the user can change the model catalog');
        }
        $cat = $in['catalog'] ?? null;
        if (!is_array($cat)) {
            throw new HttpError(400, "give 'catalog': {claude:{top,balanced,fast}, gpt:{…}, gemini:{…}, local:{…}}");
        }
        Db::pdo()->prepare("REPLACE INTO meta (k, v) VALUES ('model_catalog', ?)")
            ->execute([json_encode($cat, JSON_UNESCAPED_UNICODE)]);
        return ['catalog' => self::catalog()];
    }

    public static function recordClient(Actor $a, string $client): void
    {
        Db::pdo()->prepare('UPDATE agents SET client_info = ? WHERE id = ? AND user_id = ?')
            ->execute([mb_substr($client, 0, 128), $a->agentId, $a->userId]);
    }

    /** An agent says which model it runs on (claim_task / claim_due_job / report). */
    public static function recordModel(Actor $a, ?string $model): void
    {
        if ($a->isAgent() && $model !== null && $model !== '') {
            Db::pdo()->prepare('UPDATE agents SET model = ? WHERE id = ? AND user_id = ?')
                ->execute([mb_substr($model, 0, 64), $a->agentId, $a->userId]);
        }
    }

    /** Agents (AI connections) with kind, reported model and when they were last seen. */
    public static function connected(Actor $a): array
    {
        $a->require('read');
        $st = Db::pdo()->prepare('SELECT ag.id, ag.name, ag.kind, ag.model, ag.limits_json, ag.client_info, ag.last_seen, ag.first_name, ag.last_name, ag.title,
                                         ag.name_en, ag.title_en, ag.initials,
                                         (SELECT COUNT(*) FROM api_tokens t WHERE t.agent_id = ag.id AND t.revoked = 0) AS tokens
                                    FROM agents ag WHERE ag.user_id = ? ORDER BY ag.last_seen IS NULL, ag.last_seen DESC, ag.name');
        $st->execute([$a->userId]);
        $now = Auth::now();
        $out = [];
        foreach ($st->fetchAll() as $r) {
            try {
                Policy::agent($a, (int)$r['id']);
            } catch (HttpError) {
                continue;
            }
            $seen = $r['last_seen'] === null ? null : (int)$r['last_seen'];
            $out[] = Util::withTime([
                'limits' => json_decode((string)$r['limits_json'], true) ?: [],
                'id' => (int)$r['id'], 'name' => $r['name'], 'kind' => $r['kind'], 'model' => $r['model'],
                'client' => $r['client_info'], 'last_seen_at' => $seen,
                'first_name' => $r['first_name'], 'last_name' => $r['last_name'], 'title' => $r['title'],
                'name_en' => $r['name_en'], 'title_en' => $r['title_en'], 'initials' => $r['initials'],
                'person_name' => trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')) ?: null,
                'connected' => (int)$r['tokens'] > 0,
                'active' => (int)$r['tokens'] > 0 && $seen !== null && $seen > $now - self::ACTIVE_DAYS * 86400000,
                'online' => $seen !== null && $seen > $now - 15 * 60000,
            ]);
        }
        return $out;
    }

    public static function setAgentModel(Actor $a, array $in): array
    {
        $a->require('write');
        if ($a->isAgent()) {
            self::recordModel($a, Util::str($in, 'model', 64, true));
            return ['ok' => true];
        }
        $id = (int)($in['agent_id'] ?? 0);
        $st = Db::pdo()->prepare('UPDATE agents SET model = ? WHERE id = ? AND user_id = ?');
        $st->execute([Util::str($in, 'model', 64), $id, $a->userId]);
        if ($st->rowCount() === 0) {
            throw new HttpError(404, 'agent not found (or unchanged)');
        }
        return ['ok' => true];
    }

    // ------------------------------------------------------------ per-task suggestion

    public static function getSuggestion(Actor $a, array $in): array
    {
        $a->require('read');
        $t = Tasks::get($a, Util::id($in, 'task_id'));
        $agents = self::connected($a);
        $auto = self::compute($a, $t, $agents);
        $out = ['task_id' => $t['id'], 'auto' => $auto, 'connected' => $agents, 'efforts' => self::EFFORTS,
            'permit' => ['mode' => $t['ai_permit'] ?: 'none', 'agent' => $t['ai_permit_agent'],
                'source' => $t['ai_permit_src'] ?: null],
            'kind' => $t['ai_kind'] ?: self::classify($t), 'kinds' => self::KINDS];
        if (!empty($t['ai_model']) || !empty($t['ai_effort'])) {
            $out['suggestion'] = ['model' => $t['ai_model'] ?: $auto['model'], 'effort' => $t['ai_effort'] ?: $auto['effort'],
                'reason' => $t['ai_reason'] ?: null, 'set_by' => $t['ai_set_by'], 'source' => 'set',
                'agent' => self::agentFor($agents, (string)$t['ai_model'])];
        } else {
            $out['suggestion'] = $auto + ['source' => 'auto'];
        }
        return $out;
    }

    public static function setSuggestion(Actor $a, array $in): array
    {
        $a->require('write');
        $t = Tasks::get($a, Util::id($in, 'task_id'));
        $effort = Util::str($in, 'effort', 8);
        if ($effort !== null && !in_array($effort, self::EFFORTS, true)) {
            throw new HttpError(400, 'effort must be one of ' . implode(', ', self::EFFORTS));
        }
        $model = Util::str($in, 'model', 64);
        $clear = $model === null && $effort === null;
        Db::pdo()->prepare('UPDATE tasks SET ai_model = ?, ai_effort = ?, ai_reason = ?, ai_set_by = ? WHERE id = ?')
            ->execute([$model, $effort, $clear ? null : Util::str($in, 'reason', 500), $clear ? null : $a->name, $t['id']]);
        History::log($a, $t['project_id'], $t['id'], 'ai_suggestion', $clear ? 'پیشنهاد مدل: خودکار'
            : 'پیشنهاد مدل: ' . ($model ?? '—') . ' · effort ' . ($effort ?? '—'));
        return ['ok' => true];
    }

    private static function agentFor(array $agents, string $model): ?string
    {
        $m = mb_strtolower($model);
        foreach ($agents as $ag) {
            if ($ag['active'] && (str_contains($m, $ag['kind']) || ($ag['model'] && str_contains($m, mb_strtolower($ag['model']))))) {
                return $ag['name'];
            }
        }
        return null;
    }

    private const HEAVY = ['طراحی', 'design', 'محاسب', 'calc', 'تحلیل', 'analy', 'شبیه', 'simulat', 'pvsyst', 'etap', 'معماری',
        'architect', 'debug', 'باگ', 'refactor', 'برنامه‌نویسی', 'برنامه نویسی', 'کدنویسی', 'code', 'بهینه', 'optimi', 'تک‌خطی',
        'تک خطی', 'single-line', 'single line', 'sld', 'mdl', 'mdr', 'بررسی فنی', 'review', 'مقایسه فنی', 'قرارداد', 'contract',
        'مدل‌سازی', 'model', 'برآورد', 'estimate', 'تست', 'test'];
    private const MEDIUM = ['گزارش', 'report', 'نامه', 'letter', 'ترجمه', 'translat', 'پیش‌فاکتور', 'پیش فاکتور', 'proforma',
        'جدول', 'excel', 'اکسل', 'ارائه', 'presentation', 'مستند', 'document', 'برنامه زمان', 'schedule'];
    private const LIGHT = ['تماس', 'call', 'پیگیری', 'follow', 'ارسال', 'send', 'یادآوری', 'remind', 'ثبت', 'دسته‌بندی', 'triage',
        'خلاصه', 'summar', 'هماهنگی', 'جلسه', 'meeting', 'پیامک', 'sms', 'ایمیل', 'email'];

    /** Heuristic: how hard is the task, which tier and which connected model fits. Persian reason. */
    private static function compute(Actor $a, array $t, array $agents): array
    {
        $text = mb_strtolower(Search::normalize($t['title'] . ' ' . ($t['description'] ?? '')));
        $hit = function (array $words) use ($text): array {
            return array_values(array_filter($words, fn ($w) => str_contains($text, mb_strtolower($w))));
        };
        $heavy = $hit(self::HEAVY);
        $medium = $hit(self::MEDIUM);
        $light = $hit(self::LIGHT);
        $pdo = Db::pdo();
        $st = $pdo->prepare('SELECT COUNT(*) FROM tasks WHERE parent_id = ? AND deleted = 0');
        $st->execute([$t['id']]);
        $subs = (int)$st->fetchColumn();
        $st = $pdo->prepare('SELECT COUNT(*) FROM attachments WHERE task_id = ? AND deleted = 0');
        $st->execute([$t['id']]);
        $atts = (int)$st->fetchColumn();
        $ptype = null;
        if ($t['project_id']) {
            $st = $pdo->prepare('SELECT type FROM projects WHERE id = ?');
            $st->execute([$t['project_id']]);
            $ptype = $st->fetchColumn() ?: null;
        }
        $len = mb_strlen((string)$t['description']);
        $score = 0;
        $why = [];
        if ($heavy) {
            $score += count($heavy) >= 2 ? 3 : 2;
            $why[] = 'کار تخصصی/تحلیلی (' . implode('، ', array_slice($heavy, 0, 3)) . ')';
        }
        if ($medium) {
            $score += 1;
            $why[] = 'نگارش/مستندسازی (' . implode('، ', array_slice($medium, 0, 2)) . ')';
        }
        if ($light && !$heavy) {
            $score -= 1;
            $why[] = 'کار ساده/روتین (' . implode('، ', array_slice($light, 0, 2)) . ')';
        }
        if ($len > 1500) {
            $score += 2;
            $why[] = 'توضیحات طولانی';
        } elseif ($len > 400) {
            $score += 1;
            $why[] = 'توضیحات مفصل';
        }
        if ($subs >= 5) {
            $score += 1;
            $why[] = "$subs زیرتسک";
        }
        if ($atts > 0) {
            $score += 1;
            $why[] = "$atts پیوست";
        }
        if ((int)$t['priority'] === 2) {
            $score += 1;
            $why[] = 'اولویت بالا';
        }
        if (in_array($ptype, ['engineering', 'software'], true) && $score > 0) {
            $score += 1;
            $why[] = $ptype === 'software' ? 'پروژهٔ نرم‌افزاری' : 'پروژهٔ مهندسی';
        }
        $effort = $score <= 0 ? 'low' : ($score <= 2 ? 'medium' : ($score <= 4 ? 'high' : 'max'));
        $tier = ['low' => 'fast', 'medium' => 'balanced', 'high' => 'top', 'max' => 'top'][$effort];

        $isCode = (bool)array_intersect($heavy, ['code', 'debug', 'باگ', 'refactor', 'برنامه‌نویسی', 'برنامه نویسی', 'کدنویسی', 'architect', 'معماری'])
            || $ptype === 'software';
        $bigInput = $atts > 2 || $len > 4000;
        $active = array_values(array_filter($agents, fn ($g) => $g['active']));
        $kinds = array_values(array_unique(array_column($active, 'kind')));
        $order = match (true) {
            $effort === 'low' => ['local', 'claude', 'gemini', 'gpt', 'other'],
            $isCode => ['claude', 'gpt', 'gemini', 'local', 'other'],
            $bigInput => ['gemini', 'claude', 'gpt', 'local', 'other'],
            default => ['claude', 'gpt', 'gemini', 'local', 'other'],
        };
        if ($effort !== 'low') {
            // A local model is a fallback only for hard work.
            $order = array_values(array_diff($order, ['local']));
            $order[] = 'local';
        }
        $kind = null;
        foreach ($order as $k) {
            if (in_array($k, $kinds, true)) {
                $kind = $k;
                break;
            }
        }
        $connected = $kind !== null;
        $kind ??= $order[0] === 'local' ? 'claude' : $order[0];
        $cat = self::catalog();
        $model = $cat[$kind][$tier] ?? $cat['other'][$tier];
        $agent = null;
        foreach ($active as $g) {
            if ($g['kind'] === $kind) {
                $agent = $g;
                break;
            }
        }
        if ($isCode) {
            $why[] = 'کار کدنویسی: Claude مناسب‌تر است';
        } elseif ($bigInput) {
            $why[] = 'ورودی حجیم: مدلی با context بزرگ (Gemini) مناسب‌تر است';
        } elseif ($effort === 'low' && $kind === 'local') {
            $why[] = 'کار ساده: مدل محلی کافی است و هزینه ندارد';
        }
        if (!$connected) {
            $why[] = 'هیچ مدل فعالی از این نوع وصل نیست؛ از صفحهٔ «هوش مصنوعی» وصلش کنید';
        }
        // History: a connection that is often rejected in review gives way to a better-rated one of another kind.
        $scores = [];
        foreach (self::scores($a)['scores'] as $sc) {
            $scores[$sc['agent']] = $sc;
        }
        if ($agent && isset($scores[$agent['name']]) && $scores[$agent['name']]['reviewed'] >= 3
            && ($scores[$agent['name']]['approval_rate'] ?? 1) < 0.6) {
            foreach ($active as $g) {
                $sc = $scores[$g['name']] ?? null;
                if ($g['name'] !== $agent['name'] && $sc && $sc['reviewed'] >= 3 && ($sc['approval_rate'] ?? 0) >= 0.8) {
                    $why[] = sprintf(
                        '%s در بازبینی‌ها کم‌تأیید بوده (%d٪)؛ %s بهتر بوده (%d٪)',
                        $agent['name'],
                        (int)round($scores[$agent['name']]['approval_rate'] * 100),
                        $g['name'],
                        (int)round($sc['approval_rate'] * 100)
                    );
                    $agent = $g;
                    $kind = $g['kind'];
                    $model = $cat[$kind][$tier] ?? $cat['other'][$tier];
                    break;
                }
            }
        } elseif ($agent && isset($scores[$agent['name']]) && $scores[$agent['name']]['reviewed'] >= 3) {
            $why[] = sprintf('سابقهٔ %s: %d٪ تأیید در بازبینی', $agent['name'], (int)round($scores[$agent['name']]['approval_rate'] * 100));
        }
        $alts = [];
        foreach ($kinds as $k) {
            if ($k !== $kind) {
                $alts[] = ['kind' => $k, 'model' => $cat[$k][$tier] ?? $cat['other'][$tier]];
            }
        }
        return ['model' => $model, 'kind' => $kind, 'tier' => $tier, 'effort' => $effort, 'score' => $score,
            'agent' => $agent['name'] ?? null, 'agent_model' => $agent['model'] ?? null, 'connected' => $connected,
            'reason' => $why ? implode(' · ', $why) : 'کار عمومی', 'alternatives' => $alts];
    }

    // ------------------------------------------------------------ default AI per kind of work

    /** Kinds of work a default AI can be set for (Settings → «کارها و مدل‌ها»). Document categories: "doc:<category>". */
    public const KINDS = [
        'task_general' => 'تسک‌های عمومی',
        'task_code' => 'کدنویسی و نرم‌افزار',
        'task_engineering' => 'طراحی، محاسبات و تحلیل فنی',
        'task_writing' => 'نامه، گزارش و مستندسازی',
        'task_simple' => 'کارهای ساده و پیگیری',
        'triage' => 'دسته‌بندی صندوق ورودی',
        'decompose' => 'شکستن درخواست‌ها به زیرتسک',
        'brief' => 'به‌روزرسانی خلاصهٔ پروژه',
        'revision_diff' => 'مقایسهٔ ریویژن اسناد',
        'review' => 'بازبینی کار مدل‌های دیگر',
        'letter_reply' => 'پیش‌نویس پاسخ نامه',
        'client_comments' => 'پاسخ به کامنت‌شیت کارفرما / مشاور',
        'commitments' => 'استخراج تعهدات از نامه و صورتجلسه',
        'conflicts' => 'بررسی تناقض تصمیم‌ها',
        'voice' => 'متنی کردن ویس و ساخت تسک',
        'ask' => 'پاسخ به پرسش از پروژه',
    ];
    /** Work TaskMAN creates by itself: any AI may take it when no default AI is set. */
    private const SYSTEM_KINDS = ['revision_diff', 'review', 'letter_reply', 'client_comments', 'commitments', 'conflicts', 'voice', 'ask'];

    public static function cleanRules(Actor $a, array $rules): array
    {
        $names = array_column(self::connected($a), 'name');
        $out = [];
        foreach ($rules as $kind => $r) {
            $kind = (string)$kind;
            $isDoc = str_starts_with($kind, 'doc:') && in_array(substr($kind, 4), Documents::CATEGORIES, true);
            if (!isset(self::KINDS[$kind]) && !$isDoc) {
                throw new HttpError(400, "unknown kind of work: $kind");
            }
            if (!is_array($r) || (empty($r['agent']) && empty($r['effort']) && empty($r['auto']))) {
                continue; // empty row = no default
            }
            $agent = trim((string)($r['agent'] ?? ''));
            if ($agent !== '' && !in_array($agent, $names, true)) {
                throw new HttpError(404, "no connected AI named '$agent'");
            }
            $effort = in_array($r['effort'] ?? '', self::EFFORTS, true) ? $r['effort'] : null;
            $out[$kind] = ['agent' => $agent ?: null, 'effort' => $effort, 'auto' => !empty($r['auto'])];
        }
        return $out;
    }

    /** Kind of a user task from its words (same signals as the suggestion). */
    public static function classify(array $t): string
    {
        if (!empty($t['ai_kind'])) {
            return (string)$t['ai_kind'];
        }
        $text = mb_strtolower(Search::normalize($t['title'] . ' ' . ($t['description'] ?? '')));
        $hit = fn (array $w) => (bool)array_filter($w, fn ($x) => str_contains($text, mb_strtolower($x)));
        return match (true) {
            $hit(['code', 'debug', 'باگ', 'refactor', 'برنامه‌نویسی', 'برنامه نویسی', 'کدنویسی', 'api', 'flutter', 'php']) => 'task_code',
            $hit(self::HEAVY) => 'task_engineering',
            $hit(self::MEDIUM) => 'task_writing',
            $hit(self::LIGHT) => 'task_simple',
            default => 'task_general',
        };
    }

    public static function ruleFor(int $uid, string $kind, ?string $category = null): ?array
    {
        $rules = (array)Settings::get($uid, 'ai_rules');
        return $rules[$kind] ?? ($category !== null ? ($rules["doc:$category"] ?? null) : null);
    }

    /**
     * Apply the default AI of the task's kind unless the user decided for this task (ai_permit_src = user).
     * System tasks (revision diffs, reply drafts …) are open to any AI when no default is set.
     */
    public static function applyDefault(int $uid, string $taskId, ?Actor $requestedBy = null): void
    {
        $st = Db::pdo()->prepare('SELECT t.*, f.category AS ref_category FROM tasks t LEFT JOIN files f ON f.id = t.ref_file_id
                                   WHERE t.id = ? AND t.user_id = ?');
        $st->execute([$taskId, $uid]);
        $t = $st->fetch();
        if (!$t || (int)$t['deleted'] === 1 || $t['status'] === 'done' || $t['ai_permit_src'] === 'user') {
            return;
        }
        $policy = WorkflowV2::policy($uid, $t['project_id']);
        $kind = self::classify($t);
        $rule = self::ruleFor($uid, $kind, $t['ref_category'] ?: null);
        $allowedDefaultAgent = null;
        if ($requestedBy !== null && Policy::permissions($requestedBy)['agents'] !== null) {
            $allowedDefaultAgent = ($policy['default_ai_permission'] ?? '') === 'agent' ? ($policy['agent'] ?? null) : ($rule['agent'] ?? null);
            if (empty($allowedDefaultAgent)) {
                return;
            }
            $grant = Db::pdo()->prepare('SELECT id FROM agents WHERE user_id=? AND name=?');
            $grant->execute([$uid,$allowedDefaultAgent]);
            $connection = (int)$grant->fetchColumn();
            try {
                Policy::agent($requestedBy, $connection);
            } catch (HttpError) {
                return;
            }
        }
        $system = in_array($kind, self::SYSTEM_KINDS, true) && !empty($t['ai_kind']);
        $f = [];
        if (($policy['default_ai_permission'] ?? '') === 'none') {
            $f = ['ai_permit' => null, 'ai_permit_agent' => null, 'ai_permit_src' => 'default'];
        } elseif (($policy['default_ai_permission'] ?? '') === 'agent') {
            $f = ['ai_permit' => 'agent', 'ai_permit_agent' => $policy['agent'], 'ai_permit_src' => 'default'];
        } elseif (($policy['scope'] ?? '') === 'project' && ($policy['default_ai_permission'] ?? '') === 'any') {
            $f = ['ai_permit' => 'any', 'ai_permit_agent' => null, 'ai_permit_src' => 'default'];
        } elseif ($rule && ($rule['auto'] || $system)) {
            $f = ['ai_permit' => $rule['agent'] ? 'agent' : 'any', 'ai_permit_agent' => $rule['agent'], 'ai_permit_src' => 'default'];
            if (empty($t['ai_set_by'])) {
                $f['ai_model'] = $rule['agent'] ? self::modelOfAgent($uid, $rule['agent']) : null;
                $f['ai_effort'] = $rule['effort'];
            }
        } elseif ($rule && !$system && empty($rule['auto'])) {
            $f = ['ai_permit' => null, 'ai_permit_agent' => null, 'ai_permit_src' => 'default'];
        } elseif ($system || ($policy['default_ai_permission'] ?? '') === 'any') {
            $f = ['ai_permit' => 'any', 'ai_permit_agent' => null, 'ai_permit_src' => 'default'];
        } elseif ($t['ai_permit_src'] === 'default') {
            $f = ['ai_permit' => null, 'ai_permit_agent' => null, 'ai_permit_src' => null];
            if (empty($t['ai_set_by'])) {
                $f += ['ai_model' => null, 'ai_effort' => null];
            }
        }
        if ($allowedDefaultAgent !== null && ($f['ai_permit'] ?? null) === 'any') {
            $f['ai_permit'] = 'agent';
            $f['ai_permit_agent'] = $allowedDefaultAgent;
        }
        $diff = array_filter($f, fn ($v, $k) => (string)$t[$k] !== (string)$v, ARRAY_FILTER_USE_BOTH);
        if ($diff) {
            Sync::serverUpdate('tasks', $taskId, $diff);
        }
    }

    public static function reapplyDefaults(int $uid): int
    {
        $st = Db::pdo()->prepare("SELECT id FROM tasks WHERE user_id = ? AND deleted = 0 AND status <> 'done'
                                     AND (ai_permit_src IS NULL OR ai_permit_src = 'default') ORDER BY updated_at DESC LIMIT 3000");
        $st->execute([$uid]);
        $ids = $st->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            self::applyDefault($uid, $id);
        }
        return count($ids);
    }

    private static function modelOfAgent(int $uid, string $agent): ?string
    {
        $st = Db::pdo()->prepare('SELECT kind, model FROM agents WHERE user_id = ? AND name = ?');
        $st->execute([$uid, $agent]);
        $g = $st->fetch();
        if (!$g) {
            return null;
        }
        return $g['model'] ?: (self::catalog()[$g['kind']]['top'] ?? null);
    }

    /**
     * A task TaskMAN creates for an AI (revision diff, reply draft, commitments …). Not repeated while one is open for
     * the same document. Who may do it follows the default AI of its kind.
     */
    public static function spawnTask(
        Actor $a,
        ?string $pid,
        string $kind,
        string $title,
        string $desc,
        ?string $fileId = null,
        int $priority = 1,
        ?int $dueAt = null
    ): ?string {
        return Atomic::run($a->userId, function () use ($a, $pid, $kind, $title, $desc, $fileId, $priority, $dueAt) {
            $pdo = Db::pdo();
            $version = null;
            if ($fileId !== null) {
                $q = $pdo->prepare('SELECT version_no FROM files WHERE id=? AND user_id=? AND project_id <=> ? AND deleted=0');
                $q->execute([$fileId, $a->userId, $pid]);
                $value = $q->fetchColumn();
                if ($value === false) throw new HttpError(404, 'automation source file not found');
                $version = (int)$value;
            }
            $event = hash('sha256', json_encode([$pid, $kind, $fileId, $version, $fileId === null ? $title : null]));
            $key = 'auto:'.substr($event, 0, 59);
            $existing = Settings::get($a->userId, $key);
            if (is_string($existing)) {
                $q = $pdo->prepare('SELECT id FROM tasks WHERE id=? AND user_id=? AND deleted=0');
                $q->execute([$existing, $a->userId]);
                if ($q->fetchColumn()) return null;
            }
            // Match legacy tasks on first upgrade, but do not collapse different source revisions.
            $st = $pdo->prepare("SELECT id FROM tasks WHERE user_id=? AND project_id <=> ? AND deleted=0
                AND status IN ('todo','doing','blocked','review') AND ai_kind=? AND ref_file_id <=> ? AND title=? LIMIT 1");
            $st->execute([$a->userId, $pid, $kind, $fileId, mb_substr($title, 0, 500)]);
            if ($legacy = $st->fetchColumn()) {
                Settings::set($a->userId, $key, $legacy);
                return null;
            }
            $id = Sync::uuid();
            $now = Auth::now();
            Sync::serverInsert('tasks', [
                'id' => $id, 'user_id' => $a->userId, 'project_id' => $pid, 'parent_id' => null,
                'title' => mb_substr($title, 0, 500), 'description' => mb_substr($desc, 0, 60000), 'status' => 'todo',
                'priority' => $priority, 'due_at' => $dueAt, 'source' => 'system', 'sort_order' => 0, 'created_by' => 'TaskMAN',
                'processed_at' => $now, 'desc_changed_at' => $now, 'ai_kind' => $kind, 'ref_file_id' => $fileId,
                'source_ref' => 'event:'.$event,
            ]);
            Settings::set($a->userId, $key, $id);
            History::log($a, $pid, $id, 'ai_task', (self::KINDS[$kind] ?? $kind) . ': ' . $title);
            self::applyDefault($a->userId, $id);
            return $id;
        });
    }

    // ------------------------------------------------------------ model scores (from reviews and token use)

    /** Per AI connection: tasks done, approved / rejected in review, approval rate and tokens per task (last 180 days). */
    public static function scores(Actor $a): array
    {
        $a->require('read');
        $since = Auth::now() - 180 * 86400000;
        $pdo = Db::pdo();
        $st = $pdo->prepare("SELECT done_by AS agent, COUNT(*) AS done,
                                    SUM(review_state = 'approved') AS approved, SUM(review_state = 'rejected') AS rejected
                               FROM tasks WHERE user_id = ? AND deleted = 0 AND done_by IS NOT NULL AND updated_at > ?
                              GROUP BY done_by");
        $st->execute([$a->userId, $since]);
        $rows = [];
        foreach ($st->fetchAll() as $r) {
            $rows[$r['agent']] = ['agent' => $r['agent'], 'done' => (int)$r['done'], 'approved' => (int)$r['approved'],
                'rejected' => (int)$r['rejected']];
        }
        // Rejections are kept in history even after the task is approved later.
        $st = $pdo->prepare("SELECT details FROM history WHERE user_id = ? AND action = 'review_rejected' AND created_at > ?");
        $st->execute([$a->userId, $since]);
        foreach ($st->fetchAll(\PDO::FETCH_COLUMN) as $d) {
            if (preg_match('/«([^»]+)»/u', (string)$d, $m) && isset($rows[$m[1]])) {
                $rows[$m[1]]['rejected_total'] = ($rows[$m[1]]['rejected_total'] ?? 0) + 1;
            }
        }
        $st = $pdo->prepare('SELECT agent, COUNT(DISTINCT task_id) AS tasks, SUM(input_tokens + output_tokens) AS tokens
                               FROM ai_usage WHERE user_id = ? AND created_at > ? GROUP BY agent');
        $st->execute([$a->userId, $since]);
        foreach ($st->fetchAll() as $u) {
            $rows[$u['agent']] ??= ['agent' => $u['agent'], 'done' => 0, 'approved' => 0, 'rejected' => 0];
            $rows[$u['agent']]['tokens'] = (int)$u['tokens'];
            $rows[$u['agent']]['tokens_per_task'] = (int)$u['tasks'] > 0 ? intdiv((int)$u['tokens'], (int)$u['tasks']) : null;
        }
        foreach ($rows as &$r) {
            $rej = max($r['rejected'], $r['rejected_total'] ?? 0);
            $reviewed = $r['approved'] + $rej;
            $r['rejected'] = $rej;
            unset($r['rejected_total']);
            $r['approval_rate'] = $reviewed > 0 ? round($r['approved'] / $reviewed, 2) : null;
            $r['reviewed'] = $reviewed;
        }
        unset($r);
        $list = array_values($rows);
        usort($list, fn ($x, $y) => [($y['approval_rate'] ?? -1), $y['done']] <=> [($x['approval_rate'] ?? -1), $x['done']]);
        return ['scores' => $list];
    }

    // ------------------------------------------------------------ permission to run a task

    public const PERMITS = ['none', 'any', 'agent'];

    /**
     * User: may an AI do this task on its own? none = no; any = the first AI that takes it; agent = only that agent
     * (connection name). Optionally sets the suggested model/effort at the same time.
     */
    public static function setPermit(Actor $a, array $in): array
    {
        $a->require('write');
        if ($a->isAgent()) {
            throw new HttpError(403, 'only the user can give an AI permission to run a task');
        }
        $t = Tasks::get($a, Util::id($in, 'task_id'));
        $mode = (string)($in['mode'] ?? '');
        if (!in_array($mode, self::PERMITS, true)) {
            throw new HttpError(400, 'mode must be none, any or agent');
        }
        if ($mode === 'any' && Policy::permissions($a)['agents'] !== null) {
            throw new HttpError(403, 'choose one of your allowed AI connections');
        }
        $agent = null;
        if ($mode === 'agent') {
            $agent = Util::str($in, 'agent', 64, true);
            $st = Db::pdo()->prepare('SELECT id FROM agents WHERE user_id = ? AND name = ?');
            $st->execute([$a->userId, $agent]);
            $connectionId = $st->fetchColumn();
            if ($connectionId !== false) {
                Policy::agent($a, (int)$connectionId);
            }
            if ($connectionId === false) {
                throw new HttpError(404, "no connected AI named '$agent' (see list_connected_models)");
            }
        }
        Sync::serverUpdate('tasks', $t['id'], ['ai_permit' => $mode === 'none' ? null : $mode, 'ai_permit_agent' => $agent,
            'ai_permit_src' => 'user']);
        History::log($a, $t['project_id'], $t['id'], 'ai_permit', match ($mode) {
            'none' => 'مجوز اجرای هوش مصنوعی برداشته شد',
            'any' => 'مجوز اجرا: هر مدلی که اول بردارد',
            default => "مجوز اجرا فقط برای $agent",
        });
        return ['ok' => true, 'mode' => $mode, 'agent' => $agent];
    }

    /** An agent may not claim or close a task that the user gave to another agent. */
    public static function requirePermitFor(Actor $a, array $t): void
    {
        if ($a->isAgent() && empty($t['ai_permit']) && in_array($t['ai_permit_src'] ?? '', ['user','default'], true)) {
            throw new HttpError(403, 'AI execution is disabled for this task');
        }
        if ($a->isAgent() && ($t['ai_permit'] ?? null) === 'agent' && $t['ai_permit_agent'] !== $a->name) {
            throw new HttpError(409, "this task is reserved for {$t['ai_permit_agent']}; leave it to that AI");
        }
    }

    /** For an AI: open tasks it is permitted to do now (its own first, then "any AI"), not held by someone else. */
    public static function myTasks(Actor $a, array $in): array
    {
        $a->require('read');
        $now = Auth::now();
        $limit = max(1, min(200, (int)($in['limit'] ?? 50)));
        $where = "t.user_id = ? AND t.deleted = 0 AND t.status NOT IN ('done', 'review', 'cancelled', 'blocked')
                  AND (t.ai_permit = 'any' OR (t.ai_permit = 'agent' AND t.ai_permit_agent = ?))
                  AND (t.claimed_until IS NULL OR t.claimed_until < ? OR t.assignee_name = ?)";
        $args = [$a->userId, $a->name, $now, $a->name];
        if (($pid = Util::id($in, 'project_id', false)) !== null) {
            $where .= ' AND t.project_id = ?';
            $args[] = $pid;
        }
        if ($a->projectIds !== null) {
            if (!$a->projectIds) return ['tasks' => []];
            $where .= ' AND t.project_id IN ('.implode(',', array_fill(0, count($a->projectIds), '?')).')';
            array_push($args, ...$a->projectIds);
        }
        $st = Db::pdo()->prepare("SELECT t.id, t.project_id, p.name AS project_name, t.parent_id, t.title, t.description,
                                         t.priority, t.due_at, t.status, t.ai_permit, t.ai_permit_agent, t.ai_model, t.ai_effort,
                                         t.assignee_name, t.claimed_until, t.kind, t.visibility, t.created_by_id, t.assignee_ids,
                                         t.watcher_ids
                                    FROM tasks t LEFT JOIN projects p ON p.id = t.project_id
                                   WHERE $where
                                   ORDER BY t.ai_permit = 'agent' DESC, t.ai_permit_src = 'user' DESC, t.priority DESC, t.due_at IS NULL, t.due_at, t.created_at
                                   LIMIT $limit");
        $st->execute($args);
        $rows = [];
        foreach ($st->fetchAll() as $r) {
            if (!$a->canSeeTask($r)) {
                continue;
            }
            unset($r['visibility'], $r['created_by_id'], $r['watcher_ids']);
            $r['assignee_ids'] = Actor::ids($r['assignee_ids']);
            $r['permit'] = $r['ai_permit'] === 'agent' ? 'only_you' : 'any_first_come';
            $r['mine_now'] = $r['assignee_name'] === $a->name && (int)$r['claimed_until'] > $now;
            unset($r['ai_permit_agent'], $r['claimed_until'], $r['assignee_name']);
            $rows[] = Util::withTime($r);
        }
        return ['tasks' => $rows, 'note' => 'Do only these tasks on your own: claim_task (with model and doing), do it, '
            . 'complete_task with a result. Tasks reserved for another AI are not listed and cannot be claimed.'];
    }

    // ------------------------------------------------------------ live activity

    /**
     * What the AIs are doing in a project now: tasks they hold (with model and what they are running), scheduled jobs
     * running or planned for this project (or all projects), recent AI actions and the connected models.
     */
    public static function activity(Actor $a, array $in): array
    {
        $a->require('read');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $pdo = Db::pdo();
        $now = Auth::now();
        $agents = self::connected($a);
        $modelOf = [];
        foreach ($agents as $g) {
            $modelOf[$g['name']] = $g['model'];
        }
        $st = $pdo->prepare("SELECT t.id, t.title, t.status, t.assignee_type, t.assignee_name, t.claimed_until, t.work_model,
                                    t.work_note, t.parent_id,
                                    (SELECT MAX(h.created_at) FROM history h WHERE h.task_id = t.id AND h.action = 'task_claimed') AS since
                               FROM tasks t
                              WHERE t.user_id = ? AND t.project_id = ? AND t.deleted = 0 AND t.status <> 'done'
                                AND t.claimed_until IS NOT NULL AND t.claimed_until > ?
                              ORDER BY t.claimed_until DESC");
        $st->execute([$a->userId, $pid, $now]);
        $working = array_map(fn ($r) => Util::withTime([
            'task_id' => $r['id'], 'title' => $r['title'], 'who' => $r['assignee_name'], 'who_type' => $r['assignee_type'],
            'model' => $r['work_model'] ?: ($modelOf[$r['assignee_name']] ?? null), 'doing' => $r['work_note'],
            'since_at' => $r['since'] === null ? null : (int)$r['since'], 'until_at' => (int)$r['claimed_until'],
        ]), $st->fetchAll());

        $st = $pdo->prepare("SELECT id, title, priority, ai_permit, ai_permit_agent, ai_model, ai_effort FROM tasks
                              WHERE user_id = ? AND project_id = ? AND deleted = 0 AND status NOT IN ('done', 'review') AND ai_permit IS NOT NULL
                                AND (claimed_until IS NULL OR claimed_until <= ?)
                              ORDER BY priority DESC, created_at LIMIT 50");
        $st->execute([$a->userId, $pid, $now]);
        $queued = array_map(fn ($r) => ['task_id' => $r['id'], 'title' => $r['title'], 'priority' => (int)$r['priority'],
            'for' => $r['ai_permit'] === 'agent' ? $r['ai_permit_agent'] : null, 'model' => $r['ai_model'],
            'effort' => $r['ai_effort']], $st->fetchAll());

        $st = $pdo->prepare('SELECT * FROM agent_jobs WHERE user_id = ? AND (project_id = ? OR project_id IS NULL)
                              ORDER BY enabled DESC, next_run_at');
        $st->execute([$a->userId, $pid]);
        $running = [];
        $scheduled = [];
        foreach ($st->fetchAll() as $j) {
            $row = Util::withTime([
                'job_id' => $j['id'], 'name' => $j['name'], 'kind' => $j['kind'], 'scope' => $j['project_id'] ? 'project' : 'all',
                'runner' => $j['runner'], 'enabled' => (bool)$j['enabled'], 'interval_minutes' => (int)$j['interval_minutes'],
                'next_run_at' => (int)$j['next_run_at'], 'last_run_at' => $j['last_run_at'] === null ? null : (int)$j['last_run_at'],
                'last_status' => $j['last_status'], 'last_result' => mb_substr((string)$j['last_result'], 0, 600), 'runs' => (int)$j['runs'],
                'claimed_by' => $j['claimed_by'], 'model' => $j['claimed_model'] ?: ($modelOf[$j['claimed_by'] ?? ''] ?? null),
            ]);
            if ($j['claimed_until'] !== null && (int)$j['claimed_until'] > $now) {
                $running[] = $row + ['since_at' => (int)$j['claimed_until'] - 30 * 60000];
            } else {
                $scheduled[] = $row;
            }
        }
        $st = $pdo->prepare("SELECT id, task_id, action, details, actor_name, created_at FROM history
                              WHERE user_id = ? AND project_id = ? AND deleted = 0 AND actor_type = 'agent'
                              ORDER BY created_at DESC LIMIT " . max(1, min(100, (int)($in['limit'] ?? 20))));
        $st->execute([$a->userId, $pid]);
        $recent = array_map(fn ($r) => Util::withTime($r + ['model' => $modelOf[$r['actor_name']] ?? null]), $st->fetchAll());
        return ['now' => $now, 'working' => $working, 'queued' => $queued, 'jobs_running' => $running, 'jobs_scheduled' => $scheduled,
            'recent' => $recent, 'connected' => $agents];
    }
}
