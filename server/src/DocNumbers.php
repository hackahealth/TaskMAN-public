<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 3.0 stage 2: the two numbers of a document. The internal code follows code_pattern of the document rules; the second
 * number follows the client's own pattern. A number is never used twice, even after its document was deleted.
 */
final class DocNumbers
{
    private const TOKENS = ['PREFIX', 'PRJ', 'DISC', 'TYP', 'JYY', 'JMM', 'YY', 'MM', 'SEQ'];
    private const DEFAULTS = ['pattern' => '', 'prefix' => '', 'project_code' => '', 'digits' => 3, 'disciplines' => [], 'types' => []];

    public readonly array $rules;
    private array $client;
    /** column => every code in use; stem => next number */
    private array $codes = [];
    private array $next = [];

    public function __construct(private Actor $a, private array $project)
    {
        $this->rules = DocRules::forProject($a->userId, $project['id']);
        $this->client = self::scheme($a->userId, $project['id']);
    }

    /** Next free internal code. */
    public function next(?string $discipline, ?string $type): string
    {
        $code = $this->number('doc_code', $this->rules['code_pattern'], 3, ['PREFIX' => '', 'PRJ' => (string)$this->project['code'],
            'DISC' => $this->rules['disciplines'][$discipline] ?? '', 'TYP' => $this->rules['types'][$type] ?? '']);
        if (DocRules::parseName($this->rules, $code)['code'] !== $code) {
            throw new HttpError(422, "the code $code does not match code_regex of the project; correct code_pattern or code_regex (save_doc_rules)");
        }
        return $code;
    }

    /** Next free client number. */
    private function client(?string $discipline, ?string $type): string
    {
        $x = $this->client;
        return $this->number('client_doc_code', $x['pattern'], (int)$x['digits'], ['PREFIX' => $x['prefix'], 'PRJ' => $x['project_code'] ?: (string)$this->project['code'],
            'DISC' => $x['disciplines'][$discipline] ?? $this->rules['disciplines'][$discipline] ?? '', 'TYP' => $x['types'][$type] ?? $this->rules['types'][$type] ?? '']);
    }

    private function number(string $col, string $pattern, int $digits, array $map): string
    {
        $two = fn (int $n) => str_pad((string)($n % 100), 2, '0', STR_PAD_LEFT);
        [$jy, $jm] = Jalali::ofMs(Auth::now());
        $map += ['JYY' => $two($jy), 'JMM' => $two($jm), 'YY' => date('y'), 'MM' => date('m')];
        $stem = $pattern;
        foreach ($map as $k => $v) {
            if ((string)$v === '' && str_contains($stem, '{' . $k . '}')) {
                throw new HttpError(422, 'missing for the number: ' . ['PREFIX' => 'prefix', 'PRJ' => 'project code', 'DISC' => 'discipline', 'TYP' => 'document type'][$k]);
            }
            $stem = str_replace('{' . $k . '}', strtoupper((string)$v), $stem);
        }
        if (!isset($this->codes[$col])) {
            // an internal code is unique in the project; deleted documents keep theirs, so a number never comes back
            $q = Db::pdo()->prepare("SELECT UPPER($col) FROM files WHERE project_id=? AND user_id=? AND $col IS NOT NULL
                UNION SELECT UPPER(e.to_value) FROM doc_events e WHERE e.project_id=? AND e.user_id=? AND e.event=? AND e.to_value IS NOT NULL");
            $q->execute([$this->project['id'], $this->a->userId, $this->project['id'], $this->a->userId, $col === 'doc_code' ? 'code' : 'client_code']);
            $this->codes[$col] = array_fill_keys($q->fetchAll(\PDO::FETCH_COLUMN), true);
        }
        if (!isset($this->next[$col][$stem])) {
            $re = '/^' . str_replace(preg_quote('{SEQ}', '/'), '(\d{1,9})', preg_quote($stem, '/')) . '$/D';
            $this->next[$col][$stem] = 1 + max([0, ...array_map(fn ($c) => preg_match($re, (string)$c, $m) ? (int)$m[1] : 0, array_keys($this->codes[$col]))]);
        }
        $code = str_replace('{SEQ}', str_pad((string)$this->next[$col][$stem]++, $digits, '0', STR_PAD_LEFT), $stem);
        $this->codes[$col][$code] = true;
        return $code;
    }

    /** Checks a numbering pattern of either kind. */
    public static function checkPattern(string $v): string
    {
        $v = strtoupper(trim($v));
        preg_match_all('/\{([A-Z]+)\}/', $v, $m);
        if (mb_strlen($v) > 128 || array_diff($m[1], self::TOKENS) || (array_count_values($m[1])['SEQ'] ?? 0) !== 1
            || !preg_match('/^[A-Z0-9._\/-]*$/D', (string)preg_replace('/\{[A-Z]+\}/', '', $v))) {
            throw new HttpError(422, 'pattern may use Latin letters, digits, - . _ / and {' . implode('} {', self::TOKENS) . '}, and must contain {SEQ} once');
        }
        return $v;
    }

    public static function nextCode(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $p = Projects::get($a, Util::id($in, 'project_id'));
        $code = (new self($a, $p))->next(Util::str($in, 'discipline', 32), Util::str($in, 'type', 32));
        return ['project_id' => $p['id'], 'doc_code' => $code, 'reserved' => false];
    }

    public static function scheme(int $uid, string $pid): array
    {
        return (array)(Settings::get($uid, 'client_codes:' . $pid) ?? []) + self::DEFAULTS;
    }

    public static function get(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $p = Projects::get($a, Util::id($in, 'project_id'));
        return ['project_id' => $p['id'], 'scheme' => self::scheme($a->userId, $p['id']), 'tokens' => self::TOKENS];
    }

    public static function save(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $p = Projects::get($a, Util::id($in, 'project_id'));
        $a->requireLevel($p['id'], 'manager');
        $x = self::scheme($a->userId, $p['id']);
        foreach (['pattern' => 128, 'prefix' => 32, 'project_code' => 32] as $k => $max) {
            if (array_key_exists($k, $in)) {
                $x[$k] = strtoupper((string)Util::str($in, $k, $max));
            }
        }
        if (isset($in['digits'])) {
            $x['digits'] = max(1, min(6, (int)$in['digits']));
        }
        foreach (['disciplines', 'types'] as $k) {
            if (isset($in[$k])) {
                $x[$k] = [];
                foreach ((array)$in[$k] as $from => $to) {
                    if (!is_scalar($to) || !preg_match('/^[A-Za-z0-9]{1,8}$/D', (string)$to)) {
                        throw new HttpError(422, "$k: client codes must be 1-8 Latin letters or digits");
                    }
                    $x[$k][(string)$from] = strtoupper((string)$to);
                }
            }
        }
        if ($x['pattern'] !== '') {
            $x['pattern'] = self::checkPattern($x['pattern']);
        }
        Settings::set($a->userId, 'client_codes:' . $p['id'], $x);
        History::log($a, $p['id'], null, 'settings', 'الگوی شمارهٔ کارفرما: ' . ($x['pattern'] ?: '—'));
        return self::get($a, $in);
    }

    /** Numbers for coded MDL documents that have no client number: a preview, or written to the documents with apply. */
    public static function assign(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $p = Projects::get($a, Util::id($in, 'project_id'));
        $a->requireLevel($p['id'], 'editor');
        return Atomic::run($a->userId, function () use ($a, $in, $p) {
            $x = self::scheme($a->userId, $p['id']);
            if ($x['pattern'] === '') {
                throw new HttpError(409, 'the project has no client numbering pattern yet');
            }
            $only = isset($in['file_ids']) ? (array)$in['file_ids'] : null;
            $n = new self($a, $p);
            $out = $skipped = [];
            $docs = Portal::mdlDocs($a->userId, $p['id']);
            usort($docs, fn ($m, $n) => strcmp((string)$m['doc_code'], (string)$n['doc_code']));
            foreach ($docs as $d) {
                if (!$d['doc_code'] || $d['client_doc_code'] || $d['doc_status'] === 'void' || ($only !== null && !in_array($d['id'], $only, true))) {
                    continue;
                }
                $name = DocRules::parseName($n->rules, $d['doc_code']);
                try {
                    $code = $n->client($name['discipline'] ?? $d['discipline'], $name['type']);
                    $out[] = ['file_id' => $d['id'], 'doc_code' => $d['doc_code'], 'title' => $d['doc_title'], 'client_doc_code' => $code];
                } catch (HttpError $e) {
                    $skipped[] = ['file_id' => $d['id'], 'doc_code' => $d['doc_code'], 'reason' => $e->getMessage()];
                }
            }
            if (!empty($in['apply'])) {
                foreach ($out as $r) {
                    Documents::setInfo($a, ['file_id' => $r['file_id'], 'client_doc_code' => $r['client_doc_code']]);
                }
            }
            return ['project_id' => $p['id'], 'applied' => !empty($in['apply']), 'codes' => $out, 'skipped' => $skipped];
        });
    }

    public static function tools(): array
    {
        $s = fn (string $type, string $d, array $x = []) => ['type' => $type, 'description' => $d] + $x;
        $def = fn (string $d, array $p, bool $read, callable $run) => ['description' => $d, 'read' => $read, 'run' => $run,
            'input' => ['type' => 'object', 'properties' => (object)$p, 'required' => ['project_id'], 'additionalProperties' => false]];
        $pid = ['project_id' => $s('string', 'Project UUID')];
        return [
            'next_document_code' => $def('Next free internal document code by code_pattern of get_doc_rules. It is not reserved: plan_document or upload with it.', $pid + [
                'discipline' => $s('string', 'Discipline key, e.g. electrical'), 'type' => $s('string', 'Document type key, e.g. drawing')], true, fn (Actor $a, array $i) => self::nextCode($a, $i)),
            'get_client_document_numbering' => $def('Pattern of the client document numbers of a project.', $pid, true, fn (Actor $a, array $i) => self::get($a, $i)),
            'save_client_document_numbering' => $def('Manager: set the pattern of client document numbers, e.g. {PREFIX}-{PRJ}-{DISC}-{TYP}-{SEQ}. Existing numbers never change.', $pid + [
                'pattern' => $s('string', 'Pattern; {SEQ} is required; empty = off'), 'prefix' => $s('string', '{PREFIX}'), 'project_code' => $s('string', '{PRJ} (default: project code)'), 'digits' => $s('integer', 'Digits of {SEQ}, 1-6'),
                'disciplines' => $s('object', 'Client letter per discipline key of get_doc_rules, e.g. {"electrical":"EL"}'), 'types' => $s('object', 'Client code per document type key, e.g. {"drawing":"DWG"}')], false, fn (Actor $a, array $i) => self::save($a, $i)),
            'assign_client_document_codes' => $def('Give client numbers to coded MDL documents that have none. Without apply it only shows the numbers.', $pid + [
                'file_ids' => $s('array', 'Only these documents', ['items' => ['type' => 'string']]), 'apply' => $s('boolean', 'Write the numbers')], false, fn (Actor $a, array $i) => self::assign($a, $i)),
        ];
    }
}
