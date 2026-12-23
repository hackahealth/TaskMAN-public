<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 3.0 stage 2: what a contract is worth and how much of it is done. A contract has priced items (documents of the MDL or
 * milestones), a cost breakdown (CBS) and one pricing model. The progress of a document item follows the life of that
 * document in the MDR, so issuing or approving a document moves the earned amount without a second entry.
 */
final class ContractPricing
{
    /** lump: CBS budgets shared by weight · unit: quantity × rate · float: unit prices under a ceiling · hourly: hours × role rate. */
    public const MODELS = ['lump', 'unit', 'float', 'hourly'];
    /** Default share of a document's value earned at each step. */
    public const STEPS = ['issued' => 40, 'commented' => 55, 'resubmitted' => 75, 'approved' => 90, 'final' => 100];
    private const MAX_ITEMS = 1000;

    public const COLUMNS = ['pricing' => "VARCHAR(8) NOT NULL DEFAULT 'lump'", 'pricing_config' => 'MEDIUMTEXT NULL'];

    public static function tables(): array
    {
        return ["CREATE TABLE IF NOT EXISTS contract_items (
            id CHAR(36) PRIMARY KEY, user_id INT NOT NULL, project_id CHAR(36) NOT NULL, contract_id CHAR(36) NOT NULL,
            sort_order INT NOT NULL DEFAULT 0, title VARCHAR(255) NOT NULL, file_id CHAR(36) NULL, cbs_code VARCHAR(32) NULL,
            weight DECIMAL(6,2) NOT NULL DEFAULT 1, qty DECIMAL(12,3) NOT NULL DEFAULT 1, unit_rate DECIMAL(18,2) NOT NULL DEFAULT 0,
            est_hours DECIMAL(10,2) NOT NULL DEFAULT 0, role VARCHAR(64) NULL, manual_pct DECIMAL(5,2) NULL,
            due_at BIGINT NULL, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
            INDEX(contract_id,sort_order), INDEX(project_id), INDEX(file_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS contract_hours (
            id CHAR(36) PRIMARY KEY, user_id INT NOT NULL, project_id CHAR(36) NOT NULL, contract_id CHAR(36) NOT NULL,
            item_id CHAR(36) NOT NULL, day_at BIGINT NOT NULL, person VARCHAR(128) NULL, role VARCHAR(64) NOT NULL,
            hours DECIMAL(6,2) NOT NULL, rate DECIMAL(18,2) NOT NULL, note VARCHAR(500) NULL, statement_id CHAR(36) NULL,
            created_by VARCHAR(64) NULL, created_at BIGINT NOT NULL, INDEX(contract_id,day_at), INDEX(item_id), INDEX(project_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"];
    }

    public static function migrate(): void
    {
        $pdo = Db::pdo();
        $have = array_column($pdo->query('SHOW COLUMNS FROM contracts')->fetchAll(), 'Field');
        foreach (self::COLUMNS as $col => $def) {
            if (!in_array($col, $have, true)) {
                $pdo->exec("ALTER TABLE contracts ADD COLUMN `$col` $def");
            }
        }
        foreach (self::tables() as $sql) {
            $pdo->exec($sql);
        }
    }

    // ------------------------------------------------------------------ reading

    public static function config(array $c): array
    {
        $j = json_decode((string)($c['pricing_config'] ?? ''), true);
        $j = is_array($j) ? $j : [];
        return ['cbs' => $j['cbs'] ?? [], 'roles' => $j['roles'] ?? [], 'steps' => ($j['steps'] ?? []) + self::STEPS];
    }

    /** The complete valuation of a contract; money values are hundredths (see present() for the public form). */
    public static function valuation(array $c): array
    {
        $cfg = self::config($c);
        $cur = $c['currency'];
        $amount = Money::of($c['amount']);
        $q = Db::pdo()->prepare('SELECT i.*,f.doc_code,f.client_doc_code,f.revision,f.doc_status,f.deleted AS file_deleted,
            (SELECT COALESCE(SUM(h.hours),0) FROM contract_hours h WHERE h.item_id=i.id) AS logged
            FROM contract_items i LEFT JOIN files f ON f.id=i.file_id WHERE i.contract_id=? ORDER BY i.sort_order,i.created_at,i.id');
        $q->execute([$c['id']]);
        $items = $q->fetchAll();
        $reached = DocRevisions::reached(array_filter(array_column($items, 'file_id')));
        $rates = array_column($cfg['roles'], 'rate', 'role');
        $hourValue = [];
        if ($c['pricing'] === 'hourly') {
            $q = Db::pdo()->prepare('SELECT item_id,hours,rate FROM contract_hours WHERE contract_id=?');
            $q->execute([$c['id']]);
            foreach ($q->fetchAll() as $h) {
                $hourValue[$h['item_id']] = ($hourValue[$h['item_id']] ?? 0) + self::times($h['rate'], $h['hours'], $cur);
            }
        }
        $budget = [];
        foreach ($cfg['cbs'] as $b) {
            $budget[$b['code']] = $b['budget'] !== null ? Money::of($b['budget']) : Money::pct($amount, $b['pct'] ?? 0, $cur);
        }
        $weights = [];
        foreach ($items as $i) {
            $weights[$i['cbs_code']] = ($weights[$i['cbs_code']] ?? 0) + Money::parse($i['weight'], 2, 'weight');
        }
        $used = [];
        $value = $earned = 0;
        foreach ($items as &$i) {
            $code = $i['cbs_code'];
            $w = Money::parse($i['weight'], 2, 'weight');
            if ($c['pricing'] === 'lump' && $code !== null && isset($budget[$code])) {
                // cumulative rounding: the items of a budget always add up to that budget exactly
                $from = $used[$code] ?? 0;
                $used[$code] = $from + $w;
                $v = Money::share($budget[$code], $used[$code], $weights[$code], $cur) - Money::share($budget[$code], $from, $weights[$code], $cur);
            } elseif ($c['pricing'] === 'lump') {
                $v = Money::share($amount, $w, 10000, $cur);
            } elseif ($c['pricing'] === 'hourly') {
                $v = self::times($rates[$i['role']] ?? 0, $i['est_hours'], $cur);
            } else {
                $v = self::times($i['unit_rate'], $i['qty'], $cur, 3);
            }
            $step = null;
            $pct = 0;
            if ($i['manual_pct'] !== null) {
                $step = 'manual';
                $pct = Money::parse($i['manual_pct'], 2, 'progress');
            } else {
                foreach ($reached[$i['file_id']] ?? [] as $k => $_) {
                    if ((int)round($cfg['steps'][$k] * 100) >= $pct) {
                        $step = $k;
                        $pct = (int)round($cfg['steps'][$k] * 100);
                    }
                }
            }
            $done = $c['pricing'] === 'hourly' ? ($hourValue[$i['id']] ?? 0) : Money::share($v, $pct, 10000, $cur);
            $i = ['id' => $i['id'], 'title' => $i['title'], 'file_id' => $i['file_id'], 'doc_code' => $i['doc_code'], 'client_doc_code' => $i['client_doc_code'],
                'revision' => $i['revision'], 'doc_status' => $i['doc_status'], 'file_deleted' => (bool)$i['file_deleted'], 'cbs_code' => $code,
                'weight' => (float)$i['weight'], 'qty' => (float)$i['qty'], 'unit_rate' => Money::text(Money::of($i['unit_rate'])), 'est_hours' => (float)$i['est_hours'],
                'logged_hours' => (float)$i['logged'], 'role' => $i['role'], 'manual_pct' => $i['manual_pct'] === null ? null : (float)$i['manual_pct'],
                'due_at' => $i['due_at'] === null ? null : (int)$i['due_at'], 'step' => $step, 'pct' => $pct / 100, 'value' => $v, 'earned' => $done];
            $value += $v;
            $earned += $done;
        }
        unset($i);
        if ($value > Money::MAX || $earned > Money::MAX) {
            throw new HttpError(422, 'the amount is too large');
        }
        $warnings = [];
        if ($amount > 0 && $c['pricing'] === 'float' && $value > $amount) {
            $warnings[] = 'over_ceiling';
        }
        if ($amount > 0 && $c['pricing'] === 'lump' && $items && $value !== $amount) {
            $warnings[] = 'items_differ_from_amount';
        }
        return ['cfg' => $cfg, 'budget' => $budget, 'items' => $items, 'amount' => $amount, 'value' => $value, 'earned' => $earned, 'warnings' => $warnings];
    }

    private static function times(mixed $rate, mixed $qty, ?string $currency, int $scale = 2): int
    {
        return Money::share(Money::of($rate), Money::parse($qty, $scale, 'quantity'), $scale === 3 ? 1000 : 100, $currency);
    }

    public static function present(array $c): array
    {
        $v = self::valuation($c);
        $money = fn (array $i) => ['value' => Money::text($i['value']), 'earned' => Money::text($i['earned'])] + $i;
        return ['contract_id' => $c['id'], 'version' => (int)$c['version'], 'pricing' => $c['pricing'], 'currency' => $c['currency'],
            'cbs' => array_map(fn ($b) => $b + ['amount' => Money::text($v['budget'][$b['code']])], $v['cfg']['cbs']),
            'roles' => $v['cfg']['roles'], 'steps' => $v['cfg']['steps'], 'items' => array_map($money, $v['items']),
            'totals' => ['amount' => Money::text($v['amount']), 'value' => Money::text($v['value']), 'earned' => Money::text($v['earned']),
                'pct' => $v['value'] > 0 ? round($v['earned'] / $v['value'] * 100, 2) : 0], 'warnings' => $v['warnings']];
    }

    public static function get(Actor $a, array $in): array
    {
        return self::present(Contracts::find($a, Util::id($in, 'contract_id')));
    }

    // ------------------------------------------------------------------ writing (terms: same rules as the contract itself)

    private static function change(Actor $a, array $in, string $what, callable $f): array
    {
        return Atomic::run($a->userId, function () use ($a, $in, $what, $f) {
            $c = Contracts::find($a, Util::id($in, 'contract_id'), true);
            Contracts::checkVersion($in, $c);
            Contracts::editable($a, $c);
            $extra = $f($c) ?? [];
            Contracts::touch($c['id']);
            Contracts::snapshot($a, $c['id'], $what);
            return $extra + self::present(Contracts::find($a, $c['id']));
        });
    }

    private static function rows(mixed $v, string $name, int $max): array
    {
        if (!is_array($v) || !array_is_list($v) || count($v) > $max || array_filter($v, fn ($r) => !is_array($r))) {
            throw new HttpError(422, "$name must be a list of at most $max objects");
        }
        return $v;
    }

    private static function positive(mixed $v, int $scale, string $name, int $max): string
    {
        $n = Money::parse($v, $scale, $name);
        if ($n < 0 || $n > $max * 10 ** $scale) {
            throw new HttpError(422, "$name must be between 0 and $max");
        }
        return (string)$v;
    }

    public static function saveConfig(Actor $a, array $in): array
    {
        return self::change($a, $in, 'مدل قیمت', function (array $c) use ($in) {
            $cfg = self::config($c);
            $pricing = $in['pricing'] ?? $c['pricing'];
            if (!in_array($pricing, self::MODELS, true)) {
                throw new HttpError(422, 'pricing must be lump, unit, float or hourly');
            }
            if (array_key_exists('cbs', $in)) {
                $cfg['cbs'] = [];
                foreach (self::rows($in['cbs'], 'cbs', 200) as $b) {
                    $code = strtoupper((string)Util::str($b, 'code', 32, true));
                    if (in_array($code, array_column($cfg['cbs'], 'code'), true)) {
                        throw new HttpError(422, "cbs code $code is repeated");
                    }
                    $budget = ($b['budget'] ?? null) === null || $b['budget'] === '' ? null : self::positive($b['budget'], 2, 'budget', 99999999999999);
                    $cfg['cbs'][] = ['code' => $code, 'title' => Util::str($b, 'title', 255), 'budget' => $budget,
                        'pct' => $budget === null ? self::positive($b['pct'] ?? 0, 2, 'pct', 100) : null];
                }
            }
            if (array_key_exists('roles', $in)) {
                $cfg['roles'] = [];
                foreach (self::rows($in['roles'], 'roles', 100) as $r) {
                    $role = Util::str($r, 'role', 64, true);
                    if (in_array($role, array_column($cfg['roles'], 'role'), true)) {
                        throw new HttpError(422, "role $role is repeated");
                    }
                    $cfg['roles'][] = ['role' => $role, 'rate' => self::positive($r['rate'] ?? 0, 2, 'rate', 99999999999999)];
                }
            }
            if (array_key_exists('steps', $in)) {
                $last = 0.0;
                foreach (self::STEPS as $k => $_) {
                    $v = (float)self::positive(((array)$in['steps'])[$k] ?? $cfg['steps'][$k], 2, "steps.$k", 100);
                    if ($v < $last) {
                        throw new HttpError(422, 'a later step cannot be worth less than an earlier one');
                    }
                    $cfg['steps'][$k] = $last = $v;
                }
            }
            Contracts::write('contracts', ['pricing' => $pricing, 'pricing_config' => json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)], $c['id']);
        });
    }

    public static function saveItems(Actor $a, array $in): array
    {
        return self::change($a, $in, 'اقلام قیمت', function (array $c) use ($a, $in) {
            $pdo = Db::pdo();
            $q = $pdo->prepare('SELECT id,sort_order FROM contract_items WHERE contract_id=?');
            $q->execute([$c['id']]);
            $have = array_column($q->fetchAll(), 'sort_order', 'id');
            foreach ((array)($in['delete_ids'] ?? []) as $id) {
                if (!isset($have[$id])) {
                    throw new HttpError(404, 'item not found in this contract');
                }
                $q = $pdo->prepare('SELECT 1 FROM contract_hours WHERE item_id=? LIMIT 1');
                $q->execute([$id]);
                if ($q->fetchColumn()) {
                    throw new HttpError(409, 'an item with logged hours cannot be deleted');
                }
                $pdo->prepare('DELETE FROM contract_items WHERE id=?')->execute([$id]);
                unset($have[$id]);
            }
            $sort = $have ? (int)max($have) : 0;
            $ids = [];
            foreach (self::rows($in['items'] ?? [], 'items', self::MAX_ITEMS) as $r) {
                $id = Util::id($r, 'id', false);
                if ($id !== null && !isset($have[$id])) {
                    throw new HttpError(404, 'item not found in this contract');
                }
                $f = self::itemFields($a, $c, $r, $id === null);
                if ($id !== null) {
                    Contracts::write('contract_items', $f + ['updated_at' => Auth::now()], $id);
                } else {
                    $id = self::insertItem($a, $c, $f, ++$sort);
                    $have[$id] = $sort;
                }
                $ids[] = $id;
            }
            if (count($have) > self::MAX_ITEMS) {
                throw new HttpError(422, 'a contract can have at most ' . self::MAX_ITEMS . ' items');
            }
            return ['item_ids' => $ids];
        });
    }

    private static function insertItem(Actor $a, array $c, array $f, int $sort): string
    {
        $id = Sync::uuid();
        $now = Auth::now();
        Contracts::write('contract_items', $f + ['id' => $id, 'user_id' => $a->userId, 'project_id' => $c['project_id'],
            'contract_id' => $c['id'], 'sort_order' => $sort, 'created_at' => $now, 'updated_at' => $now]);
        return $id;
    }

    private static function itemFields(Actor $a, array $c, array $r, bool $new): array
    {
        $f = [];
        if (array_key_exists('file_id', $r)) {
            $f['file_id'] = Util::id($r, 'file_id', false);
            if ($f['file_id']) {
                Contracts::fileIn($a, $f['file_id'], $c['project_id']);
            }
        }
        if ($new && empty($r['title']) && !empty($f['file_id'])) {
            $q = Db::pdo()->prepare('SELECT COALESCE(doc_title,doc_code,path) FROM files WHERE id=?');
            $q->execute([$f['file_id']]);
            $r['title'] = $q->fetchColumn();
        }
        if ($new || array_key_exists('title', $r)) {
            $f['title'] = Util::str($r, 'title', 255, true);
        }
        foreach (['cbs_code' => 32, 'role' => 64] as $k => $max) {
            if (array_key_exists($k, $r)) {
                $f[$k] = Util::str($r, $k, $max);
            }
        }
        if (!empty($f['cbs_code'])) {
            $f['cbs_code'] = strtoupper($f['cbs_code']);
        }
        $cfg = self::config($c);
        if (!empty($f['cbs_code']) && !in_array($f['cbs_code'], array_column($cfg['cbs'], 'code'), true)) {
            throw new HttpError(422, "cbs code {$f['cbs_code']} is not defined in this contract");
        }
        if (!empty($f['role']) && !in_array($f['role'], array_column($cfg['roles'], 'role'), true)) {
            throw new HttpError(422, "role {$f['role']} has no rate in this contract");
        }
        foreach (['weight' => [2, 1000], 'qty' => [3, 1000000], 'unit_rate' => [2, 99999999999999], 'est_hours' => [2, 1000000]] as $k => [$scale, $max]) {
            if (isset($r[$k]) && $r[$k] !== '') {
                $f[$k] = self::positive($r[$k], $scale, $k, $max);
            }
        }
        if (array_key_exists('manual_pct', $r)) {
            $f['manual_pct'] = $r['manual_pct'] === null || $r['manual_pct'] === '' ? null : self::positive($r['manual_pct'], 2, 'manual_pct', 100);
        }
        if (array_key_exists('due_at', $r)) {
            $f['due_at'] = Util::time($r['due_at']);
        }
        return $f;
    }

    /** One item for every MDL document of the project that no contract prices yet. */
    public static function importMdl(Actor $a, array $in): array
    {
        return self::change($a, $in, 'ورود مدارک از MDL', function (array $c) use ($a) {
            Policy::module($a, 'documents');
            $q = Db::pdo()->prepare('SELECT COUNT(*),COALESCE(MAX(sort_order),0) FROM contract_items WHERE contract_id=?');
            $q->execute([$c['id']]);
            [$count, $sort] = array_map('intval', $q->fetch(\PDO::FETCH_NUM));
            $q = Db::pdo()->prepare('SELECT file_id FROM contract_items WHERE project_id=? AND file_id IS NOT NULL');
            $q->execute([$c['project_id']]);
            $priced = array_flip($q->fetchAll(\PDO::FETCH_COLUMN));
            $n = 0;
            foreach (Portal::mdlDocs($a->userId, $c['project_id']) as $d) {
                if (isset($priced[$d['id']]) || !$d['doc_code']) {
                    continue;
                }
                if (++$count > self::MAX_ITEMS) {
                    throw new HttpError(422, 'a contract can have at most ' . self::MAX_ITEMS . ' items');
                }
                self::insertItem($a, $c, ['title' => mb_substr((string)($d['doc_title'] ?: $d['doc_code']), 0, 255), 'file_id' => $d['id'], 'due_at' => $d['planned_at']], ++$sort);
                $n++;
            }
            return ['imported' => $n];
        });
    }

    // ------------------------------------------------------------------ hours

    public static function logHours(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            $c = Contracts::find($a, Util::id($in, 'contract_id'), true);
            if (!empty($in['delete_id'])) {
                $q = Db::pdo()->prepare('SELECT statement_id FROM contract_hours WHERE id=? AND contract_id=?');
                $q->execute([Util::id($in, 'delete_id'), $c['id']]);
                $h = $q->fetch();
                if (!$h) {
                    throw new HttpError(404, 'hours entry not found');
                }
                if ($h['statement_id'] !== null) {
                    throw new HttpError(409, 'these hours are already in a statement');
                }
                Db::pdo()->prepare('DELETE FROM contract_hours WHERE id=?')->execute([$in['delete_id']]);
                return self::hours($a, ['contract_id' => $c['id']]);
            }
            if ($c['pricing'] !== 'hourly' || $c['status'] !== 'active') {
                throw new HttpError(409, 'hours are logged on active contracts with hourly pricing');
            }
            $q = Db::pdo()->prepare('SELECT * FROM contract_items WHERE id=? AND contract_id=?');
            $q->execute([Util::id($in, 'item_id'), $c['id']]);
            $item = $q->fetch();
            if (!$item) {
                throw new HttpError(404, 'item not found in this contract');
            }
            $role = Util::str($in, 'role', 64) ?? $item['role'];
            $rate = array_column(self::config($c)['roles'], 'rate', 'role')[$role] ?? null;
            if ($rate === null) {
                throw new HttpError(422, 'choose a role that has a rate in this contract');
            }
            $hours = self::positive($in['hours'] ?? '', 2, 'hours', 744);
            if (Money::parse($hours, 2, 'hours') === 0) {
                throw new HttpError(422, 'hours must be more than zero');
            }
            // the rate of the day is kept: a later change of rates never rewrites work already done
            Contracts::write('contract_hours', ['id' => Sync::uuid(), 'user_id' => $a->userId, 'project_id' => $c['project_id'], 'contract_id' => $c['id'],
                'item_id' => $item['id'], 'day_at' => Util::time($in['day_at'] ?? null) ?? Auth::now(), 'person' => Util::str($in, 'person', 128) ?? $a->name,
                'role' => $role, 'hours' => $hours, 'rate' => $rate, 'note' => Util::str($in, 'note', 500), 'created_by' => mb_substr($a->name, 0, 64), 'created_at' => Auth::now()]);
            return self::hours($a, ['contract_id' => $c['id']]);
        });
    }

    public static function hours(Actor $a, array $in): array
    {
        $c = Contracts::find($a, Util::id($in, 'contract_id'));
        $limit = max(1, min(200, (int)($in['limit'] ?? 100)));
        $offset = max(0, (int)($in['offset'] ?? 0));
        $q = Db::pdo()->prepare('SELECT h.*,i.title AS item_title FROM contract_hours h JOIN contract_items i ON i.id=h.item_id WHERE h.contract_id=?
            ORDER BY h.day_at DESC,h.created_at DESC,h.id LIMIT ' . ($limit + 1) . " OFFSET $offset");
        $q->execute([$c['id']]);
        $rows = $q->fetchAll();
        $more = count($rows) > $limit;
        return ['hours' => array_map(function ($h) {
            unset($h['user_id']);
            return Util::withTime(['hours' => (float)$h['hours'], 'day_at' => (int)$h['day_at']] + $h);
        }, array_slice($rows, 0, $limit)), 'has_more' => $more, 'next_offset' => $more ? $offset + $limit : null];
    }

    // ------------------------------------------------------------------ tools

    public static function tools(): array
    {
        $s = fn (string|array $type, string $d, array $x = []) => ['type' => $type, 'description' => $d] + $x;
        $num = fn (string $d) => $s(['string', 'number', 'null'], $d);
        $list = fn (string $d, array $p) => $s('array', $d, ['items' => ['type' => 'object', 'properties' => (object)$p]]);
        $def = fn (string $d, array $p, array $req, bool $read, callable $run) => ['description' => $d, 'read' => $read, 'run' => $run,
            'input' => ['type' => 'object', 'properties' => (object)$p, 'required' => $req, 'additionalProperties' => false]];
        $cid = ['contract_id' => $s('string', 'Contract UUID')];
        $base = ['base_version' => $s('integer', 'Contract version read before the change')];
        return [
            'get_contract_pricing' => $def('Priced items of a contract with the value, progress and earned amount of each, CBS budgets and totals. Progress of a document item comes from its MDR.',
                $cid, ['contract_id'], true, fn (Actor $a, array $i) => self::get($a, $i)),
            'save_contract_pricing' => $def('Set the pricing model (lump = CBS budgets shared by item weight, unit = quantity × rate, float = unit prices under the contract amount as ceiling, hourly = hours × role rate), '
                . 'the CBS, role rates and the % earned at each document step. A list that is sent replaces the old one.', $cid + $base + [
                    'pricing' => $s('string', 'Pricing model', ['enum' => self::MODELS]),
                    'cbs' => $list('Cost breakdown', ['code' => $s('string', 'Code'), 'title' => $s('string', 'Title'), 'budget' => $num('Fixed budget'), 'pct' => $num('Or % of the contract amount')]),
                    'roles' => $list('Hourly rates', ['role' => $s('string', 'Role'), 'rate' => $num('Rate per hour')]),
                    'steps' => $s('object', 'Percent earned when a document is issued, commented, resubmitted, approved, final (valid for use)', ['properties' => (object)array_map(fn ($p) => $num("default $p"), self::STEPS)]),
                ], ['contract_id', 'base_version'], false, fn (Actor $a, array $i) => self::saveConfig($a, $i)),
            'save_contract_items' => $def('Add or change priced items (with id = change) and delete others, as one contract version. An item is a project document (file_id) or a milestone with manual_pct.',
                $cid + $base + ['items' => $list('Items', ['id' => $s('string', 'Existing item'), 'title' => $s('string', 'Title; default: title of the document'), 'file_id' => $s(['string', 'null'], 'Project document'),
                    'cbs_code' => $s(['string', 'null'], 'CBS code'), 'weight' => $num('lump: weight inside its CBS, or % of the contract amount without CBS'), 'qty' => $num('unit / float: quantity'),
                    'unit_rate' => $num('unit / float: rate'), 'est_hours' => $num('hourly: estimate'), 'role' => $s(['string', 'null'], 'hourly: role'),
                    'manual_pct' => $num('Progress % set by a person; null = from the document'), 'due_at' => $s(['string', 'integer', 'null'], 'Planned date')]),
                    'delete_ids' => $s('array', 'Items to delete', ['items' => ['type' => 'string']])], ['contract_id', 'base_version'], false, fn (Actor $a, array $i) => self::saveItems($a, $i)),
            'import_contract_items' => $def('Add an item for every coded MDL document of the project that is not priced in a contract yet.', $cid + $base, ['contract_id', 'base_version'], false,
                fn (Actor $a, array $i) => self::importMdl($a, $i)),
            'log_contract_hours' => $def('Log working hours on an item of an active hourly contract, or remove an entry that is not in a statement (delete_id).', $cid + [
                'item_id' => $s('string', 'Item UUID'), 'hours' => $num('Hours'), 'role' => $s('string', 'Role (default: role of the item)'), 'person' => $s('string', 'Who worked (default: you)'),
                'day_at' => $s(['string', 'integer'], 'Day (default today)'), 'note' => $s('string', 'Note'), 'delete_id' => $s('string', 'Entry to remove')], ['contract_id'], false, fn (Actor $a, array $i) => self::logHours($a, $i)),
            'list_contract_hours' => $def('Logged hours of a contract, newest first.', $cid + ['limit' => $s('integer', 'Page size, max 200'), 'offset' => $s('integer', 'Page offset')], ['contract_id'], true,
                fn (Actor $a, array $i) => self::hours($a, $i)),
        ];
    }
}
