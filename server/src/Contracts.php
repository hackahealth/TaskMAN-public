<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 3.0 contracts: one numbered contract per agreement, attached to a project and a company of the bank, with its
 * commercial terms and obligations. Due dates of obligations follow the sign / start / end dates of the contract, so
 * they are calculated on reading and never stored twice. Signed terms are changed by people only.
 */
final class Contracts
{
    public const STATUSES = ['draft', 'active', 'suspended', 'completed', 'terminated'];
    private const NEXT = ['draft' => ['active', 'terminated'], 'active' => ['suspended', 'completed', 'terminated'],
        'suspended' => ['active', 'terminated'], 'completed' => ['active'], 'terminated' => []];
    private const DAY = 86400000;

    public static function tables(): array
    {
        return ["CREATE TABLE IF NOT EXISTS contracts (
            id CHAR(36) PRIMARY KEY, user_id INT NOT NULL, project_id CHAR(36) NOT NULL,
            number VARCHAR(64) NOT NULL, kind VARCHAR(32) NOT NULL, title VARCHAR(255) NOT NULL,
            company_id CHAR(36) NULL, client_name VARCHAR(255) NULL, proposal_id CHAR(36) NULL, file_id CHAR(36) NULL,
            scope MEDIUMTEXT NULL, notes MEDIUMTEXT NULL, amount DECIMAL(24,4) NULL, currency VARCHAR(12) NULL,
            advance_pct DECIMAL(5,2) NOT NULL DEFAULT 0, retention_pct DECIMAL(5,2) NOT NULL DEFAULT 0,
            vat_pct DECIMAL(5,2) NOT NULL DEFAULT 0, pay_days INT NOT NULL DEFAULT 10,
            sign_at BIGINT NULL, start_at BIGINT NULL, duration_months INT NULL, extension_days INT NOT NULL DEFAULT 0,
            end_at BIGINT NULL, status VARCHAR(16) NOT NULL DEFAULT 'draft', version INT NOT NULL DEFAULT 1,
            created_by VARCHAR(64) NULL, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
            UNIQUE KEY contract_number(user_id,number), INDEX(project_id,updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS contract_versions (
            id CHAR(36) PRIMARY KEY, user_id INT NOT NULL, project_id CHAR(36) NOT NULL, contract_id CHAR(36) NOT NULL,
            version INT NOT NULL, snapshot MEDIUMTEXT NOT NULL, author VARCHAR(64) NULL, created_at BIGINT NOT NULL,
            UNIQUE KEY contract_version(contract_id,version), INDEX(project_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS contract_obligations (
            id CHAR(36) PRIMARY KEY, user_id INT NOT NULL, project_id CHAR(36) NOT NULL, contract_id CHAR(36) NOT NULL,
            sort_order INT NOT NULL DEFAULT 0, clause VARCHAR(32) NULL, title VARCHAR(500) NOT NULL, owner VARCHAR(8) NOT NULL,
            due_base VARCHAR(8) NOT NULL DEFAULT 'none', due_days INT NOT NULL DEFAULT 0, due_workdays TINYINT NOT NULL DEFAULT 0,
            fixed_due_at BIGINT NULL, status VARCHAR(8) NOT NULL DEFAULT 'open', done_at BIGINT NULL,
            evidence_file_id CHAR(36) NULL, note VARCHAR(1000) NULL, task_id CHAR(36) NULL,
            created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
            INDEX(contract_id,sort_order), INDEX(project_id,status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"];
    }

    // ------------------------------------------------------------------ access

    private static function access(Actor $a, string $pid, bool $write = false): void
    {
        $a->require($write ? 'write' : 'read');
        Policy::module($a, 'contracts');
        Projects::get($a, $pid);
        if ($write) {
            $a->requireLevel($pid, 'editor');
        }
    }

    public static function find(Actor $a, string $id, bool $write = false): array
    {
        $q = Db::pdo()->prepare('SELECT * FROM contracts WHERE id=? AND user_id=?');
        $q->execute([$id, $a->userId]);
        $c = $q->fetch();
        if (!$c) {
            throw new HttpError(404, 'contract not found');
        }
        self::access($a, $c['project_id'], $write);
        return $c;
    }

    /** Terms of a contract that left draft bind both sides: an AI may propose, only a person changes them. */
    public static function editable(Actor $a, array $c): void
    {
        if ($a->isAgent() && $c['status'] !== 'draft') {
            throw new HttpError(403, 'changing a contract after it left draft requires a human');
        }
        if ($c['status'] === 'terminated') {
            throw new HttpError(409, 'a terminated contract cannot be edited');
        }
    }

    public static function checkVersion(array $in, array $c): void
    {
        if (!isset($in['base_version']) || (int)$in['base_version'] !== (int)$c['version']) {
            throw new HttpError(409, 'contract changed; reload before saving');
        }
    }

    // ------------------------------------------------------------------ dates (Jalali months, Thursday–Friday weekend)

    private static function day(int $ms): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . intdiv($ms, 1000)))->setTimezone(new \DateTimeZone(Jalali::TZ))->setTime(0, 0);
    }

    public static function today(): int
    {
        return self::day(Auth::now())->getTimestamp() * 1000;
    }

    public static function addDays(int $ms, int $days, bool $workdays = false): int
    {
        $d = self::day($ms);
        if (!$workdays) {
            return $d->modify(sprintf('%+d days', $days))->getTimestamp() * 1000;
        }
        $step = $days < 0 ? '-1 day' : '+1 day';
        for ($left = abs($days); $left > 0;) {
            $d = $d->modify($step);
            if (!in_array((int)$d->format('N'), [4, 5], true)) {
                $left--;
            }
        }
        return $d->getTimestamp() * 1000;
    }

    public static function addJalaliMonths(int $ms, int $months): int
    {
        $d = self::day($ms);
        [$y, $m, $day] = Jalali::fromGregorian((int)$d->format('Y'), (int)$d->format('n'), (int)$d->format('j'));
        $m += $months - 1;
        $y += intdiv($m, 12);
        $m = $m % 12 + 1;
        [$gy, $gm, $gd] = Jalali::toGregorian($y, $m, min($day, Jalali::monthLength($y, $m)));
        return $d->setDate($gy, $gm, $gd)->getTimestamp() * 1000;
    }

    /** The end date typed by the user, or start + duration (last day included) + extension. */
    public static function endOf(array $c): ?int
    {
        if ($c['end_at'] !== null) {
            return (int)$c['end_at'];
        }
        if ($c['start_at'] === null || !(int)$c['duration_months']) {
            return null;
        }
        return self::addDays(self::addJalaliMonths((int)$c['start_at'], (int)$c['duration_months']), (int)$c['extension_days'] - 1);
    }

    public static function dueOf(array $c, array $o): ?int
    {
        if ($o['fixed_due_at'] !== null) {
            return (int)$o['fixed_due_at'];
        }
        $base = match ($o['due_base']) {
            'sign' => $c['sign_at'], 'start' => $c['start_at'], 'end' => self::endOf($c), default => null,
        };
        return $base === null ? null : self::addDays((int)$base, (int)$o['due_days'], (bool)$o['due_workdays']);
    }

    // ------------------------------------------------------------------ reading

    private static function present(array $c): array
    {
        foreach (['version', 'pay_days', 'extension_days'] as $k) {
            $c[$k] = (int)$c[$k];
        }
        foreach (['sign_at', 'start_at', 'end_at', 'duration_months'] as $k) {
            $c[$k] = $c[$k] === null ? null : (int)$c[$k];
        }
        $c['effective_end_at'] = self::endOf($c);
        unset($c['user_id'], $c['pricing_config']);
        return Util::withTime($c);
    }

    private static function obligationsOf(array $c): array
    {
        $q = Db::pdo()->prepare('SELECT * FROM contract_obligations WHERE contract_id=? ORDER BY sort_order,created_at,id');
        $q->execute([$c['id']]);
        $today = self::today();
        return array_map(function (array $o) use ($c, $today) {
            $due = self::dueOf($c, $o);
            $o['due_days'] = (int)$o['due_days'];
            $o['due_workdays'] = (bool)$o['due_workdays'];
            $o['due_at'] = $due;
            $o['overdue'] = $o['status'] === 'open' && $due !== null && $due < $today;
            unset($o['user_id']);
            return Util::withTime($o);
        }, $q->fetchAll());
    }

    public static function details(Actor $a, array $in): array
    {
        $c = self::find($a, Util::id($in, 'contract_id'));
        return ['contract' => self::present($c), 'obligations' => self::obligationsOf($c)];
    }

    /** SQL condition limiting contracts to the projects this actor may open; null = nothing. */
    public static function scope(Actor $a, ?string $pid): ?array
    {
        if ($pid !== null) {
            self::access($a, $pid);
            return [' AND c.project_id=?', [$pid]];
        }
        if ($a->projectIds === null) {
            return ['', []];
        }
        if (!$a->projectIds) {
            return null;
        }
        return [' AND c.project_id IN (' . implode(',', array_fill(0, count($a->projectIds), '?')) . ')', array_values($a->projectIds)];
    }

    public static function listing(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'contracts');
        $scope = self::scope($a, Util::id($in, 'project_id', false));
        if ($scope === null) {
            return ['contracts' => [], 'has_more' => false, 'next_offset' => null];
        }
        $limit = max(1, min(100, (int)($in['limit'] ?? 30)));
        $offset = max(0, (int)($in['offset'] ?? 0));
        [$where, $args] = $scope;
        if (!empty($in['status'])) {
            if (!in_array($in['status'], self::STATUSES, true)) {
                throw new HttpError(422, 'unknown contract status');
            }
            $where .= ' AND c.status=?';
            $args[] = $in['status'];
        }
        $q = Db::pdo()->prepare("SELECT c.*,p.name AS project_name FROM contracts c JOIN projects p ON p.id=c.project_id AND p.deleted=0
            WHERE c.user_id=?$where ORDER BY c.updated_at DESC,c.id LIMIT " . ($limit + 1) . " OFFSET $offset");
        $q->execute([$a->userId, ...$args]);
        $rows = $q->fetchAll();
        $more = count($rows) > $limit;
        $out = [];
        foreach (array_slice($rows, 0, $limit) as $c) {
            $open = array_filter(self::obligationsOf($c), fn ($o) => $o['status'] === 'open');
            $row = self::present($c);
            unset($row['scope'], $row['notes']);
            $out[] = $row + ['open_obligations' => count($open), 'overdue_obligations' => count(array_filter($open, fn ($o) => $o['overdue']))];
        }
        return ['contracts' => $out, 'has_more' => $more, 'next_offset' => $more ? $offset + $limit : null];
    }

    /** Open obligations and contract ends up to $days ahead, overdue first. Draft, completed and terminated contracts are skipped. */
    public static function deadlines(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'contracts');
        $scope = self::scope($a, Util::id($in, 'project_id', false));
        if ($scope === null) {
            return ['deadlines' => []];
        }
        $today = self::today();
        $until = self::addDays($today, max(0, min(3650, (int)($in['days'] ?? 30))));
        $q = Db::pdo()->prepare("SELECT c.*,p.name AS project_name FROM contracts c JOIN projects p ON p.id=c.project_id AND p.deleted=0
            WHERE c.user_id=? AND c.status IN ('active','suspended')" . $scope[0]);
        $q->execute([$a->userId, ...$scope[1]]);
        $out = [];
        foreach ($q->fetchAll() as $c) {
            $ref = ['contract_id' => $c['id'], 'number' => $c['number'], 'contract_title' => $c['title'],
                'project_id' => $c['project_id'], 'project_name' => $c['project_name']];
            foreach (self::obligationsOf($c) as $o) {
                if ($o['status'] === 'open' && $o['due_at'] !== null && $o['due_at'] <= $until) {
                    $out[] = ['type' => 'obligation', 'obligation_id' => $o['id'], 'title' => $o['title'], 'clause' => $o['clause'],
                        'owner' => $o['owner'], 'due_at' => $o['due_at'], 'overdue' => $o['overdue'], 'task_id' => $o['task_id']] + $ref;
                }
            }
            $end = self::endOf($c);
            if ($end !== null && $end <= $until) {
                $out[] = ['type' => 'contract_end', 'title' => 'پایان مدت قرارداد', 'owner' => 'both', 'due_at' => $end,
                    'overdue' => $end < $today] + $ref;
            }
        }
        usort($out, fn ($x, $y) => $x['due_at'] <=> $y['due_at']);
        return ['deadlines' => array_map([Util::class, 'withTime'], $out)];
    }

    public static function history(Actor $a, array $in): array
    {
        $c = self::find($a, Util::id($in, 'contract_id'));
        $limit = max(1, min(100, (int)($in['limit'] ?? 30)));
        $offset = max(0, (int)($in['offset'] ?? 0));
        $q = Db::pdo()->prepare('SELECT version,snapshot,author,created_at FROM contract_versions WHERE contract_id=? AND user_id=?
            ORDER BY version DESC LIMIT ' . ($limit + 1) . " OFFSET $offset");
        $q->execute([$c['id'], $a->userId]);
        $rows = $q->fetchAll();
        $more = count($rows) > $limit;
        foreach ($rows as &$r) {
            $r['snapshot'] = json_decode($r['snapshot'], true);
        }
        unset($r);
        return ['versions' => array_slice($rows, 0, $limit), 'has_more' => $more, 'next_offset' => $more ? $offset + $limit : null];
    }

    // ------------------------------------------------------------------ writing

    /** Stores the new state as an immutable version and returns it. */
    public static function snapshot(Actor $a, string $id, string $what): array
    {
        $out = self::details($a, ['contract_id' => $id]);
        $c = $out['contract'];
        $out['pricing'] = array_diff_key(ContractPricing::present(self::find($a, $id)), ['contract_id' => 1, 'version' => 1]);
        Db::pdo()->prepare('INSERT INTO contract_versions (id,user_id,project_id,contract_id,version,snapshot,author,created_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([Sync::uuid(), $a->userId, $c['project_id'], $id, $c['version'],
                json_encode($out, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), mb_substr($a->name, 0, 64), Auth::now()]);
        History::log($a, $c['project_id'], null, 'contract_updated', $c['number'] . ' v' . $c['version'] . ' — ' . $what);
        unset($out['pricing']);
        return $out;
    }

    public static function touch(string $id): void
    {
        Db::pdo()->prepare('UPDATE contracts SET version=version+1,updated_at=? WHERE id=?')->execute([Auth::now(), $id]);
    }

    public static function write(string $table, array $row, ?string $id = null): void
    {
        if ($id !== null) {
            $set = implode(',', array_map(fn ($k) => "`$k`=?", array_keys($row)));
            Db::pdo()->prepare("UPDATE `$table` SET $set WHERE id=?")->execute([...array_values($row), $id]);
            return;
        }
        $cols = implode(',', array_map(fn ($k) => "`$k`", array_keys($row)));
        Db::pdo()->prepare("INSERT INTO `$table` ($cols) VALUES (" . implode(',', array_fill(0, count($row), '?')) . ')')
            ->execute(array_values($row));
    }

    public static function fileIn(Actor $a, string $id, string $pid): void
    {
        $q = Db::pdo()->prepare('SELECT 1 FROM files WHERE id=? AND user_id=? AND project_id=? AND deleted=0');
        $q->execute([$id, $a->userId, $pid]);
        if (!$q->fetchColumn()) {
            throw new HttpError(422, 'the file must belong to the project of the contract');
        }
    }

    private static function decimal(mixed $v, string $k, string $pattern): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (!is_scalar($v) || !preg_match($pattern, (string)$v)) {
            throw new HttpError(422, "$k must be a nonnegative decimal");
        }
        return (string)$v;
    }

    /** Validated columns for the fields present in $in. */
    private static function fields(Actor $a, array $in, string $pid): array
    {
        $f = [];
        foreach (['client_name' => 255, 'scope' => 60000, 'notes' => 20000, 'currency' => 12] as $k => $max) {
            if (array_key_exists($k, $in)) {
                $f[$k] = Util::str($in, $k, $max);
            }
        }
        if (array_key_exists('title', $in)) {
            $f['title'] = Util::str($in, 'title', 255, true);
        }
        if (array_key_exists('amount', $in)) {
            $f['amount'] = self::decimal($in['amount'], 'amount', '/^\d{1,20}(\.\d{1,4})?$/D');
        }
        foreach (['advance_pct', 'retention_pct', 'vat_pct'] as $k) {
            if (array_key_exists($k, $in)) {
                $f[$k] = self::decimal($in[$k], $k, '/^\d{1,3}(\.\d{1,2})?$/D') ?? '0';
                if ((float)$f[$k] > 100) {
                    throw new HttpError(422, "$k must be between 0 and 100");
                }
            }
        }
        foreach (['pay_days' => 3650, 'duration_months' => 1200, 'extension_days' => 3650] as $k => $max) {
            if (array_key_exists($k, $in)) {
                $v = $in[$k];
                if ($v === null || $v === '') {
                    $f[$k] = $k === 'duration_months' ? null : 0;
                } elseif (filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => $max]]) === false) {
                    throw new HttpError(422, "$k must be a whole number between 0 and $max");
                } else {
                    $f[$k] = (int)$v;
                }
            }
        }
        foreach (['sign_at', 'start_at', 'end_at'] as $k) {
            if (array_key_exists($k, $in)) {
                $f[$k] = Util::time($in[$k]);
            }
        }
        if (array_key_exists('file_id', $in)) {
            $f['file_id'] = Util::id($in, 'file_id', false);
            if ($f['file_id']) {
                self::fileIn($a, $f['file_id'], $pid);
            }
        }
        if (array_key_exists('company_id', $in)) {
            $f['company_id'] = Util::id($in, 'company_id', false);
            if ($f['company_id']) {
                $f['client_name'] = Companies::get($a, $f['company_id'])['name'];
            }
        }
        return $f;
    }

    private static function taken(int $uid, string $number, ?string $except = null): bool
    {
        $q = Db::pdo()->prepare('SELECT 1 FROM contracts WHERE user_id=? AND number=? AND id<>?');
        $q->execute([$uid, $number, $except ?? '']);
        return (bool)$q->fetchColumn();
    }

    /** PREFIX-CTR-<period>-NN with the workspace numbering format of proposals; codes used by any document are skipped. */
    private static function allocate(Actor $a): string
    {
        $n = ProposalHub::numbering($a->userId);
        [$key, $stem] = ProposalHub::period($n['format'], $n['prefix'], 'CTR', Auth::now());
        $seq = (int)(Settings::get($a->userId, $key) ?? 0);
        do {
            $number = ProposalHub::format($n['format'], $stem, ++$seq);
        } while (self::taken($a->userId, $number) || !NumberedDocuments::available($a, $number));
        Settings::set($a->userId, $key, $seq);
        return $number;
    }

    private static function number(Actor $a, array $in, ?string $except = null): string
    {
        $number = NumberedDocuments::normalize((string)$in['number']);
        if ($number === '' || mb_strlen($number) > 64) {
            throw new HttpError(422, 'number must have 1 to 64 characters');
        }
        if (self::taken($a->userId, $number, $except)) {
            throw new HttpError(409, 'this contract number is already used in the workspace');
        }
        return $number;
    }

    private static function insertObligation(Actor $a, array $c, array $o, int $sort): string
    {
        $now = Auth::now();
        $o['due_workdays'] = (int)$o['due_workdays'];
        $id = Sync::uuid();
        self::write('contract_obligations', $o + ['id' => $id, 'user_id' => $a->userId, 'project_id' => $c['project_id'],
            'contract_id' => $c['id'], 'sort_order' => $sort, 'created_at' => $now, 'updated_at' => $now]);
        return $id;
    }

    public static function save(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            $id = Util::id($in, 'contract_id', false);
            if ($id !== null) {
                $c = self::find($a, $id, true);
                self::checkVersion($in, $c);
                self::editable($a, $c);
                if (isset($in['project_id']) && Util::id($in, 'project_id') !== $c['project_id']) {
                    throw new HttpError(422, 'a contract keeps its project');
                }
                if (isset($in['kind']) && $in['kind'] !== $c['kind']) {
                    throw new HttpError(422, 'the kind is chosen when the contract is created');
                }
                $f = self::fields($a, $in, $c['project_id']);
                if (array_key_exists('currency', $f) && $f['currency'] !== $c['currency'] && Finance::used($id)) {
                    throw new HttpError(409, 'the currency is fixed once the contract has statements, invoices or receipts');
                }
                if (!empty($in['number'])) {
                    $number = self::number($a, $in, $id);
                    if ($number !== $c['number'] && $c['status'] !== 'draft') {
                        throw new HttpError(409, 'the number is fixed after the contract leaves draft');
                    }
                    $f['number'] = $number;
                }
                self::checkDates($f + $c);
                self::write('contracts', $f + ['version' => (int)$c['version'] + 1, 'updated_at' => Auth::now()], $id);
                return self::snapshot($a, $id, 'ویرایش');
            }
            return self::create($a, $in);
        });
    }

    private static function checkDates(array $c): void
    {
        $end = self::endOf($c);
        if ($c['start_at'] !== null && $end !== null && $end < self::addDays((int)$c['start_at'], 0)) {
            throw new HttpError(422, 'the contract ends before it starts');
        }
    }

    private static function create(Actor $a, array $in): array
    {
        $proposal = null;
        if ($proposalId = Util::id($in, 'proposal_id', false)) {
            Policy::module($a, 'documents');
            $q = Db::pdo()->prepare('SELECT * FROM proposals WHERE id=? AND user_id=?');
            $q->execute([$proposalId, $a->userId]);
            $proposal = $q->fetch();
            if (!$proposal) {
                throw new HttpError(404, 'proposal not found');
            }
            Projects::get($a, $proposal['project_id']);
            if ($proposal['status'] !== 'won') {
                throw new HttpError(409, 'only a won proposal can become a contract');
            }
            $in += ['project_id' => $proposal['converted_project_id'] ?? $proposal['project_id']];
            foreach (['title' => 'title', 'client_name' => 'client_name', 'amount' => 'amount', 'currency' => 'currency', 'scope' => 'description'] as $k => $from) {
                $in[$k] ??= $proposal[$from];
            }
        }
        $pid = Util::id($in, 'project_id');
        self::access($a, $pid, true);
        if ($proposal && !in_array($pid, [$proposal['project_id'], $proposal['converted_project_id']], true)) {
            throw new HttpError(422, 'the contract must be in the project of its proposal');
        }
        $kind = (string)($in['kind'] ?? 'general');
        $kinds = ContractKinds::all($a->userId);
        if (!isset($kinds[$kind])) {
            throw new HttpError(422, 'unknown contract kind; see list_contract_kinds');
        }
        Util::str($in, 'title', 255, true);
        if (empty($in['company_id']) && empty($in['client_name'])) {
            // the client of the project, when the project parties already say who it is
            $q = Db::pdo()->prepare("SELECT company_id FROM project_parties WHERE project_id=? AND role='client' AND status='set'");
            $q->execute([$pid]);
            $in['company_id'] = $q->fetchColumn() ?: null;
        }
        $f = self::fields($a, $in, $pid);
        self::checkDates($f + ['start_at' => null, 'end_at' => null, 'duration_months' => null, 'extension_days' => 0]);
        $now = Auth::now();
        $id = Sync::uuid();
        self::write('contracts', $f + ['id' => $id, 'user_id' => $a->userId, 'project_id' => $pid, 'kind' => $kind,
            'number' => empty($in['number']) ? self::allocate($a) : self::number($a, $in), 'proposal_id' => $proposalId,
            'created_by' => mb_substr($a->name, 0, 64), 'created_at' => $now, 'updated_at' => $now]);
        foreach ($kinds[$kind]['obligations'] as $i => $o) {
            self::insertObligation($a, ['id' => $id, 'project_id' => $pid], ContractKinds::obligation($o), $i + 1);
        }
        return self::snapshot($a, $id, 'ایجاد');
    }

    public static function transition(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            $c = self::find($a, Util::id($in, 'contract_id'), true);
            self::checkVersion($in, $c);
            if ($a->isAgent()) {
                throw new HttpError(403, 'changing the status of a contract requires a human');
            }
            $to = (string)($in['status'] ?? '');
            if (!in_array($to, self::NEXT[$c['status']], true)) {
                throw new HttpError(409, 'invalid contract status transition');
            }
            if ($to === 'active' && $c['sign_at'] === null) {
                throw new HttpError(422, 'set the signing date before activating the contract');
            }
            self::write('contracts', ['status' => $to], $c['id']);
            self::touch($c['id']);
            return self::snapshot($a, $c['id'], 'وضعیت: ' . $to);
        });
    }

    /** Add, change or delete one obligation. Agents may report on obligations of a running contract but not change its terms. */
    public static function saveObligation(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            $c = self::find($a, Util::id($in, 'contract_id'), true);
            self::checkVersion($in, $c);
            $oid = Util::id($in, 'obligation_id', false);
            $old = null;
            if ($oid !== null) {
                $q = Db::pdo()->prepare('SELECT * FROM contract_obligations WHERE id=? AND contract_id=?');
                $q->execute([$oid, $c['id']]);
                $old = $q->fetch();
                if (!$old) {
                    throw new HttpError(404, 'obligation not found in this contract');
                }
            }
            $terms = array_intersect_key($in, array_flip(['clause', 'title', 'owner', 'due_base', 'due_days', 'due_workdays', 'fixed_due_at', 'delete']));
            if ($old === null || $terms) {
                self::editable($a, $c);
            } elseif ($c['status'] === 'terminated') {
                throw new HttpError(409, 'a terminated contract cannot be edited');
            }
            if (!empty($in['delete'])) {
                if ($old === null) {
                    throw new HttpError(400, "'obligation_id' is required");
                }
                Db::pdo()->prepare('DELETE FROM contract_obligations WHERE id=?')->execute([$oid]);
                self::touch($c['id']);
                return self::snapshot($a, $c['id'], 'حذف تعهد: ' . $old['title']);
            }
            $f = ContractKinds::obligation($terms + ($old ?? []));
            $f['due_workdays'] = (int)$f['due_workdays'];
            if (array_key_exists('fixed_due_at', $in)) {
                $f['fixed_due_at'] = Util::time($in['fixed_due_at']);
            }
            if (array_key_exists('note', $in)) {
                $f['note'] = Util::str($in, 'note', 1000);
            }
            if (array_key_exists('evidence_file_id', $in)) {
                $f['evidence_file_id'] = Util::id($in, 'evidence_file_id', false);
                if ($f['evidence_file_id']) {
                    self::fileIn($a, $f['evidence_file_id'], $c['project_id']);
                }
            }
            if (array_key_exists('status', $in)) {
                if (!in_array($in['status'], ['open', 'done', 'na'], true)) {
                    throw new HttpError(422, 'obligation status must be open, done or na');
                }
                if ($a->isAgent() && $in['status'] !== ($old['status'] ?? 'open')) {
                    throw new HttpError(403, 'confirming a contract obligation requires a human; write a note instead');
                }
                $f['status'] = $in['status'];
                $f['done_at'] = $in['status'] === 'done' ? (Util::time($in['done_at'] ?? null) ?? $old['done_at'] ?? Auth::now()) : null;
            }
            if ($old) {
                self::write('contract_obligations', $f + ['updated_at' => Auth::now()], $oid);
            } else {
                $q = Db::pdo()->prepare('SELECT COALESCE(MAX(sort_order),0)+1 FROM contract_obligations WHERE contract_id=?');
                $q->execute([$c['id']]);
                $oid = self::insertObligation($a, $c, $f, (int)$q->fetchColumn());
            }
            self::touch($c['id']);
            return ['obligation_id' => $oid] + self::snapshot($a, $c['id'], 'تعهد: ' . $f['title']);
        });
    }

    /** One project task for an obligation, due on its date; repeating the call returns the same task. */
    public static function obligationTask(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            $c = self::find($a, Util::id($in, 'contract_id'), true);
            Policy::module($a, 'tasks');
            $q = Db::pdo()->prepare('SELECT o.*,t.id AS live_task FROM contract_obligations o LEFT JOIN tasks t ON t.id=o.task_id AND t.deleted=0
                WHERE o.id=? AND o.contract_id=?');
            $q->execute([Util::id($in, 'obligation_id'), $c['id']]);
            $o = $q->fetch();
            if (!$o) {
                throw new HttpError(404, 'obligation not found in this contract');
            }
            if ($o['live_task']) {
                return ['task_id' => $o['live_task'], 'project_id' => $c['project_id'], 'created' => false];
            }
            if ($o['status'] !== 'open') {
                throw new HttpError(409, 'only an open obligation can become a task');
            }
            $t = Tasks::create($a, ['project_id' => $c['project_id'], 'title' => $o['title'], 'due_at' => self::dueOf($c, $o),
                'description' => 'تعهد قرارداد ' . $c['number'] . ($o['clause'] ? '، بند ' . $o['clause'] : '')]);
            $taskId = $t['task_id'] ?? $t['id'];
            Db::pdo()->prepare('UPDATE contract_obligations SET task_id=?,updated_at=? WHERE id=?')->execute([$taskId, Auth::now(), $o['id']]);
            return ['task_id' => $taskId, 'project_id' => $c['project_id'], 'created' => true];
        });
    }

    // ------------------------------------------------------------------ tools

    public static function tools(): array
    {
        $s = fn (string|array $type, string $d, array $x = []) => ['type' => $type, 'description' => $d] + $x;
        $date = fn (string $d) => $s(['string', 'integer', 'null'], $d . ' Gregorian YYYY-MM-DD or milliseconds.');
        $def = fn (string $d, array $p, array $req, bool $read, callable $run) => ['description' => $d, 'read' => $read, 'run' => $run,
            'input' => ['type' => 'object', 'properties' => (object)$p, 'required' => $req, 'additionalProperties' => false]];
        $cid = ['contract_id' => $s('string', 'Contract UUID')];
        $base = ['base_version' => $s('integer', 'Contract version read before the change')];
        $pid = ['project_id' => $s('string', 'Project UUID')];
        $page = ['limit' => $s('integer', 'Page size, max 100'), 'offset' => $s('integer', 'Page offset')];
        $terms = ['clause' => $s('string', 'Contract clause, e.g. 6-1'), 'title' => $s('string', 'What must be done'),
            'owner' => $s('string', 'Who owes it', ['enum' => ContractKinds::OWNERS]),
            'due_base' => $s('string', 'Date the due date is counted from', ['enum' => ContractKinds::BASES]),
            'due_days' => $s('integer', 'Days after that date (negative = before)'),
            'due_workdays' => $s('boolean', 'Count working days only (Thursday and Friday are off)')];
        return [
            'list_contracts' => $def('List contracts of a project or of every accessible project, with open and overdue obligation counts.',
                $pid + ['status' => $s('string', 'Only this status', ['enum' => self::STATUSES])] + $page, [], true, fn (Actor $a, array $i) => self::listing($a, $i)),
            'get_contract' => $def('One contract: commercial terms, dates and all obligations with calculated due dates.', $cid, ['contract_id'], true,
                fn (Actor $a, array $i) => self::details($a, $i)),
            'save_contract' => $def('Create a contract (project_id, title) or edit one (contract_id, base_version). A new contract gets a server number '
                . '(PREFIX-CTR-…) unless number is given, and starts with the obligations of its kind. With proposal_id of a won proposal, the project, title, client, amount '
                . 'and scope are taken from it. An AI edits drafts only.', $cid + $base + $pid + [
                    'proposal_id' => $s('string', 'Won proposal this contract comes from (creation only)'),
                    'number' => $s('string', 'Contract number given by the client; empty = automatic'),
                    'kind' => $s('string', 'Key from list_contract_kinds (creation only, default general)'),
                    'title' => $s('string', 'Contract title'), 'company_id' => $s(['string', 'null'], 'Client from the company bank; default: the client party of the project'),
                    'client_name' => $s(['string', 'null'], 'Client name when it is not in the company bank'), 'file_id' => $s(['string', 'null'], 'Signed contract document in the same project'),
                    'scope' => $s(['string', 'null'], 'Scope of work'), 'notes' => $s(['string', 'null'], 'Internal notes'),
                    'amount' => $s(['string', 'null'], 'Exact decimal amount without VAT'), 'currency' => $s(['string', 'null'], 'Currency, e.g. IRR'),
                    'advance_pct' => $s(['string', 'number', 'null'], 'Advance payment %'), 'retention_pct' => $s(['string', 'number', 'null'], 'Retention (good performance) %'),
                    'vat_pct' => $s(['string', 'number', 'null'], 'VAT %'), 'pay_days' => $s(['integer', 'null'], 'Payment term in days (default 10)'),
                    'sign_at' => $date('Signing date.'), 'start_at' => $date('Start date.'), 'duration_months' => $s(['integer', 'null'], 'Duration in Jalali months'),
                    'extension_days' => $s(['integer', 'null'], 'Agreed extension in days'), 'end_at' => $date('Explicit end date; null = start + duration + extension.'),
                ], [], false, fn (Actor $a, array $i) => self::save($a, $i)),
            'transition_contract' => $def('Human only: change the contract status (draft → active → suspended / completed / terminated).',
                $cid + $base + ['status' => $s('string', 'Target status', ['enum' => self::STATUSES])], ['contract_id', 'base_version', 'status'], false,
                fn (Actor $a, array $i) => self::transition($a, $i)),
            'contract_history' => $def('Immutable versions of a contract with its obligations.', $cid + $page, ['contract_id'], true, fn (Actor $a, array $i) => self::history($a, $i)),
            'save_contract_obligation' => $def('Add an obligation, change it (obligation_id) or delete it. Marking it done / na requires a human; an AI may add a note or evidence.',
                $cid + $base + ['obligation_id' => $s('string', 'Existing obligation')] + $terms + [
                    'fixed_due_at' => $date('Fixed due date instead of the calculated one; null = calculated.'),
                    'status' => $s('string', 'open, done or na (not applicable)', ['enum' => ['open', 'done', 'na']]), 'done_at' => $date('When it was done.'),
                    'evidence_file_id' => $s(['string', 'null'], 'Project file proving it'), 'note' => $s(['string', 'null'], 'Note'),
                    'delete' => $s('boolean', 'Delete the obligation')], ['contract_id', 'base_version'], false, fn (Actor $a, array $i) => self::saveObligation($a, $i)),
            'create_contract_obligation_task' => $def('Create the project task of an open obligation with its due date (once; repeats return the same task).',
                $cid + ['obligation_id' => $s('string', 'Obligation UUID')], ['contract_id', 'obligation_id'], false, fn (Actor $a, array $i) => self::obligationTask($a, $i)),
            'list_contract_deadlines' => $def('Open obligations and end dates of running contracts, overdue first.',
                $pid + ['days' => $s('integer', 'How many days ahead (default 30)')], [], true, fn (Actor $a, array $i) => self::deadlines($a, $i)),
            'list_contract_kinds' => $def('Contract kinds with their starting obligations.', [], [], true, fn (Actor $a, array $i) => ContractKinds::listing($a)),
            'save_contract_kind' => $def('Owner/admin: add or change a contract kind, hide it (hidden) or restore a built-in one (reset). Existing contracts do not change.',
                ['key' => $s('string', 'Lowercase Latin key'), 'title' => $s('string', 'Title'), 'hidden' => $s('boolean', 'Hide this kind'), 'reset' => $s('boolean', 'Remove the workspace change'),
                    'obligations' => $s('array', 'Complete list of starting obligations', ['items' => ['type' => 'object', 'properties' => (object)$terms, 'required' => ['title']]])],
                ['key'], false, fn (Actor $a, array $i) => ContractKinds::save($a, $i)),
        ];
    }
}
