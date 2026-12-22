<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 2.3: refuses AI writes that damage shared text (project brief, description, md/txt files) instead of trusting the
 * model to behave. Seen live: a model squeezed a Markdown brief into one line with the spaces removed, dropped its
 * headings, cut most of it, or wrote "rest unchanged" in place of the real text.
 *
 * check() compares the new text with the current one and returns the problems found. Hard problems (spaces removed,
 * broken encoding, elision placeholders) are always refused; soft ones (large deletion, structure lost) pass when the
 * AI confirms on purpose with a reason.
 */
final class TextGuard
{
    public const HARD = ['spaces_removed', 'encoding_broken', 'placeholder'];

    private const PLACEHOLDERS = [
        '/\b(rest|remainder) of (the )?(file|document|content|text|brief|sections?)\b.{0,20}\b(unchanged|omitted|same|as before)\b/iu',
        '/\.\.\.\s*\(?\s*(existing|unchanged|previous|same|other) (content|text|sections?|items?)\b/iu',
        '/[\[(<]\s*(unchanged|omitted|truncated|snip(ped)?)\s*[\])>]/iu',
        '/<!--\s*(unchanged|rest|omitted)[^>]*-->/iu',
        '/(بقیه|باقی|سایر|ادامه)\s*(ی\s*)?(متن|موارد|بخش‌?ها|بخشها|سند|مطالب|بندها)\s*(\S+\s*){0,2}(بدون تغییر|مانند قبل|مثل قبل|همانند قبل|حذف شد|حذف شده)/u',
        '/(بدون تغییر نسبت به نسخه قبل|مانند نسخه قبل)\s*[.…]*\s*$/um',
    ];

    /** @return list<array{code:string,detail:string}> */
    public static function check(?string $old, string $new, string $kind = 'prose'): array
    {
        $problems = [];
        $old = (string)$old;
        if (str_contains($new, "\u{FFFD}") && substr_count($new, "\u{FFFD}") > substr_count($old, "\u{FFFD}")
            || preg_match('/(?:Ø[\x{80}-\x{BF}§¨©ª«¬®¯°±²³´µ¶·¸¹º»¼½¾¿]|Ù[\x{80}-\x{BF}€‚ƒ„…†‡ˆ‰Š‹ŒŽ‘’“”•–—˜™š›œžŸ]){3,}/u', $new)) {
            $problems[] = ['code' => 'encoding_broken', 'detail' => 'the text contains broken characters (wrong encoding)'];
        }
        foreach (self::PLACEHOLDERS as $re) {
            if (preg_match($re, $new, $m) && !preg_match($re, $old)) {
                $problems[] = ['code' => 'placeholder', 'detail' => 'the text says "' . mb_substr(trim($m[0]), 0, 60)
                    . '" instead of containing the real text: write the COMPLETE text'];
                break;
            }
        }
        if ($kind !== 'prose') {
            return $problems;
        }
        $newLen = mb_strlen(trim($new));
        if ($newLen >= 80) {
            $nr = self::spaceRatio($new);
            $or = mb_strlen(trim($old)) >= 80 ? self::spaceRatio($old) : 0.12;
            $long = self::longWordShare($new);
            if (($or >= 0.07 && $nr < $or * 0.55) || $long > 0.12) {
                $problems[] = ['code' => 'spaces_removed', 'detail' => sprintf('spaces between words were removed (%.0f%% of characters are spaces, '
                    . 'before %.0f%%; %.0f%% of the words are glued together): write normal text with a space between words',
                    $nr * 100, $or * 100, $long * 100)];
            }
        }
        $oldLen = mb_strlen(trim($old));
        if ($oldLen >= 600 && $newLen < $oldLen * 0.4) {
            $problems[] = ['code' => 'large_deletion', 'detail' => "the new text is $newLen characters, the current one $oldLen: "
                . 'more than 60% would be deleted'];
        }
        $oh = self::headings($old);
        $ol = substr_count(trim($old), "\n") + 1;
        $nl = substr_count(trim($new), "\n") + 1;
        if (($oh >= 2 && self::headings($new) === 0) || ($ol >= 8 && $nl <= 2 && $newLen >= 200)) {
            $problems[] = ['code' => 'structure_lost', 'detail' => "the Markdown structure was flattened ($oh headings / $ol lines before, "
                . self::headings($new) . " / $nl now): keep the headings, lists and line breaks"];
        }
        return $problems;
    }

    public static function hard(array $problems): bool
    {
        foreach ($problems as $p) {
            if (in_array($p['code'], self::HARD, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Throw 422 when an AI write damages the text. Soft problems pass with confirm_restructure=true + change_reason.
     * The attempt is kept in quarantine so nothing the AI wrote is lost: the user can accept it later.
     */
    public static function enforce(Actor $a, string $projectId, string $target, ?string $targetId, ?string $old, string $new, array $in, string $kind = 'prose'): void
    {
        if (!$a->isAgent()) {
            return;
        }
        $problems = self::check($old, $new, $kind);
        if (!$problems) {
            return;
        }
        $reason = trim((string)($in['change_reason'] ?? ''));
        if (!self::hard($problems) && !empty($in['confirm_restructure']) && mb_strlen($reason) >= 15) {
            History::log($a, $projectId, null, 'write_restructured', "$target — " . mb_substr($reason, 0, 300));
            return;
        }
        $qid = WriteBack::quarantine($a, $projectId, $target, $targetId, $new, $problems);
        $lines = array_map(fn ($p) => "- {$p['code']}: {$p['detail']}", $problems);
        throw new HttpError(422, "write refused to protect the shared text ($target):\n" . implode("\n", $lines)
            . "\nNothing was changed; your attempt is kept as quarantine #$qid for the user. Fix the text and send it again"
            . (self::hard($problems) ? '.' : ', or if you really mean to shorten/restructure it pass confirm_restructure=true with change_reason.'));
    }

    private static function spaceRatio(string $s): float
    {
        $s = preg_replace('/\s*\n\s*/u', "\n", trim($s));
        $chars = mb_strlen(str_replace("\n", '', $s));
        if ($chars === 0) {
            return 0.0;
        }
        return preg_match_all('/[ \t\x{00A0}]/u', $s) / $chars;
    }

    /** Share of word-like tokens that are implausibly long (words glued together without spaces). */
    private static function longWordShare(string $s): float
    {
        $s = preg_replace('~https?://\S+|`[^`]*`|[\w.-]+/[\w./-]+|[0-9a-f]{8}-[0-9a-f-]{27,}~iu', ' ', $s);
        $tokens = preg_split('/[\s\x{00A0}]+/u', trim($s), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($tokens) < 10) {
            return 0.0;
        }
        $long = 0;
        foreach ($tokens as $t) {
            // a Persian/Arabic run (with ZWNJ) or Latin letters glued to it, longer than any real word
            if (mb_strlen($t) >= 22 && preg_match('/\p{Arabic}/u', $t)) {
                $long++;
            }
        }
        return $long / count($tokens);
    }

    private static function headings(string $s): int
    {
        return (int)preg_match_all('/^\s{0,3}#{1,6}\s+\S/mu', $s);
    }

    /** md/txt-like files get the prose checks; other text (csv, json, code) only the placeholder / encoding ones. */
    public static function kindForPath(string $path): ?string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($ext, ['md', 'markdown', 'txt', 'text'], true)) {
            return 'prose';
        }
        if (in_array($ext, ['csv', 'tsv', 'json', 'yaml', 'yml', 'xml', 'html', 'htm', 'php', 'js', 'ts', 'py', 'ps1', 'sql', 'css', 'go', 'dart'], true)) {
            return 'code';
        }
        return null;
    }
}
