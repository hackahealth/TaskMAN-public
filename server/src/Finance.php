<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 3.0 stage 3: progress statements, invoices, receipts with cheques, and the balance of every customer. All amounts are
 * calculated on integers (Money). Issued papers are never edited or deleted: a statement goes back to draft while nothing
 * depends on it, an invoice is cancelled, a receipt is voided. An AI prepares drafts; every binding step is a person's.
 */
final class Finance
{
    private const STATEMENT_NEXT = ['draft' => ['submitted'], 'submitted' => ['approved', 'rejected', 'draft'], 'rejected' => ['draft'], 'approved' => ['draft'], 'invoiced' => []];
    public const METHODS = ['transfer', 'cash', 'cheque', 'card'];
    public const CHEQUE = ['pending', 'deposited', 'cleared', 'bounced', 'returned'];
    private const DEAD = ['bounced', 'returned'];
    private const DEDUCTIONS = ['advance', 'retention', 'other'];

    public static function tables(): array
    {
        $end = ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        return ["CREATE TABLE IF NOT EXISTS contract_statements (
            id CHAR(36) PRIMARY KEY, user_id INT NOT NULL, project_id CHAR(36) NOT NULL, contract_id CHAR(36) NOT NULL,
            seq INT NOT NULL, number VARCHAR(80) NOT NULL, date_at BIGINT NOT NULL, from_at BIGINT NULL, to_at BIGINT NOT NULL,
            extras TEXT NULL, advance DECIMAL(18,2) NULL, retention_pct DECIMAL(5,2) NOT NULL DEFAULT 0, vat_pct DECIMAL(5,2) NOT NULL DEFAULT 0,
            other DECIMAL(18,2) NOT NULL DEFAULT 0, other_label VARCHAR(255) NULL, note VARCHAR(2000) NULL,
            content MEDIUMTEXT NULL, status VARCHAR(12) NOT NULL DEFAULT 'draft',
            client_name VARCHAR(255) NULL, client_note VARCHAR(2000) NULL, client_at BIGINT NULL, invoice_id CHAR(36) NULL,
            version INT NOT NULL DEFAULT 1, created_by VARCHAR(64) NULL, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
            UNIQUE KEY statement_seq(contract_id,seq), INDEX(project_id)$end",
        "CREATE TABLE IF NOT EXISTS invoices (
            id CHAR(36) PRIMARY KEY, user_id INT NOT NULL, project_id CHAR(36) NOT NULL, contract_id CHAR(36) NULL, statement_id CHAR(36) NULL,
            company_id CHAR(36) NULL, client_name VARCHAR(255) NULL, number VARCHAR(64) NULL, kind VARCHAR(10) NOT NULL DEFAULT 'invoice',
            date_at BIGINT NOT NULL, due_at BIGINT NULL, currency VARCHAR(12) NOT NULL, items MEDIUMTEXT NOT NULL,
            discount DECIMAL(18,2) NOT NULL DEFAULT 0, vat_pct DECIMAL(5,2) NOT NULL DEFAULT 0, deductions TEXT NULL, note VARCHAR(2000) NULL,
            status VARCHAR(10) NOT NULL DEFAULT 'draft', version INT NOT NULL DEFAULT 1,
            created_by VARCHAR(64) NULL, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
            UNIQUE KEY invoice_number(user_id,number), INDEX(project_id,status), INDEX(contract_id)$end",
        "CREATE TABLE IF NOT EXISTS receipts (
            id CHAR(36) PRIMARY KEY, user_id INT NOT NULL, project_id CHAR(36) NOT NULL, contract_id CHAR(36) NULL,
            company_id CHAR(36) NULL, client_name VARCHAR(255) NULL, number VARCHAR(64) NOT NULL, date_at BIGINT NOT NULL,
            amount DECIMAL(18,2) NOT NULL, currency VARCHAR(12) NOT NULL, method VARCHAR(10) NOT NULL, ref VARCHAR(128) NULL,
            is_advance TINYINT NOT NULL DEFAULT 0, cheque_bank VARCHAR(128) NULL, cheque_due_at BIGINT NULL, cheque_status VARCHAR(10) NULL,
            allocations TEXT NULL, note VARCHAR(2000) NULL, voided TINYINT NOT NULL DEFAULT 0, version INT NOT NULL DEFAULT 1,
            created_by VARCHAR(64) NULL, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
            UNIQUE KEY receipt_number(user_id,number), INDEX(project_id), INDEX(contract_id)$end"];
    }

    public static function migrate(): void
    {
        foreach (self::tables() as $sql) {
            Db::pdo()->exec($sql);
        }
    }

    // ------------------------------------------------------------------ common

    private static function human(Actor $a): void
    {
        if ($a->isAgent()) {
            throw new HttpError(403, 'this financial step requires a human');
        }
    }

    private static function project(Actor $a, string $pid, bool $write): void
    {
        $a->require($write ? 'write' : 'read');
        Policy::module($a, 'finance');
        Projects::get($a, $pid);
        if ($write) {
            $a->requireLevel($pid, 'editor');
        }
    }

    public static function find(Actor $a, string $table, string $id, bool $write = false): array
    {
        $q = Db::pdo()->prepare("SELECT * FROM `$table` WHERE id=? AND user_id=?");
        $q->execute([$id, $a->userId]);
        $r = $q->fetch();
        if (!$r) {
            throw new HttpError(404, rtrim(str_replace('contract_', '', $table), 's') . ' not found');
        }
        self::project($a, $r['project_id'], $write);
        return $r;
    }

    private static function contract(Actor $a, string $id, bool $write = false): array
    {
        Policy::module($a, 'finance');
        return Contracts::find($a, $id, $write);
    }

    private static function version(array $in, array $row): void
    {
        if (!isset($in['base_version']) || (int)$in['base_version'] !== (int)$row['version']) {
            throw new HttpError(409, 'this record changed; reload before saving');
        }
    }

    private static function update(string $table, array $row, array $set): void
    {
        Contracts::write($table, $set + ['version' => (int)$row['version'] + 1, 'updated_at' => Auth::now()], $row['id']);
    }

    /** Validated amount in hundredths; Rial and Toman have no fraction. */
    private static function money(mixed $v, string $name, string $currency, bool $negative = false): int
    {
        $n = $v === null || $v === '' ? 0 : Money::parse($v, 2, $name);
        if ($n < 0 && !$negative) {
            throw new HttpError(422, "$name cannot be negative");
        }
        if ($n % 100 && in_array($currency, ['IRR', 'IRT'], true)) {
            throw new HttpError(422, "$name must be a whole number in $currency");
        }
        return $n;
    }

    private static function percent(mixed $v, string $name): string
    {
        $n = Money::parse($v === null || $v === '' ? '0' : $v, 2, $name);
        if ($n < 0 || $n > 10000) {
            throw new HttpError(422, "$name must be between 0 and 100");
        }
        return Money::text($n);
    }

    private static function currency(mixed $v): string
    {
        $c = strtoupper(trim((string)$v));
        if (!preg_match('/^[A-Z]{3,12}$/D', $c)) {
            throw new HttpError(422, 'currency is required, e.g. IRR');
        }
        return $c;
    }

    private static function rows(mixed $v, string $name, int $max): array
    {
        $v ??= [];
        if (!is_array($v) || !array_is_list($v) || count($v) > $max || array_filter($v, fn ($r) => !is_array($r))) {
            throw new HttpError(422, "$name must be a list of at most $max objects");
        }
        return $v;
    }

    private static function json(array $v): string
    {
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function select(string $sql, array $args): array
    {
        $q = Db::pdo()->prepare($sql);
        $q->execute($args);
        return $q->fetchAll();
    }

    /** PREFIX-<kind>-<period>-NN with the numbering of proposals and contracts. */
    private static function allocate(Actor $a, string $table, string $kind, int $date): string
    {
        $n = ProposalHub::numbering($a->userId);
        [$key, $stem] = ProposalHub::period($n['format'], $n['prefix'], $kind, $date);
        $seq = (int)(Settings::get($a->userId, $key) ?? 0);
        do {
            $number = ProposalHub::format($n['format'], $stem, ++$seq);
        } while (self::select("SELECT 1 FROM `$table` WHERE user_id=? AND number=?", [$a->userId, $number]));
        Settings::set($a->userId, $key, $seq);
        return $number;
    }

    /** Project, contract, customer and currency of a new invoice or receipt. */
    private static function parties(Actor $a, array $in): array
    {
        if ($cid = Util::id($in, 'contract_id', false)) {
            $c = self::contract($a, $cid, true);
            if ($c['status'] === 'draft') {
                throw new HttpError(409, 'activate the contract first');
            }
            return ['project_id' => $c['project_id'], 'contract_id' => $cid, 'company_id' => $c['company_id'], 'client_name' => $c['client_name'],
                'currency' => self::currency($c['currency'])];
        }
        $pid = Util::id($in, 'project_id');
        self::project($a, $pid, true);
        $company = Util::id($in, 'company_id', false);
        $name = $company ? Companies::get($a, $company)['name'] : Util::str($in, 'client_name', 255, true);
        return ['project_id' => $pid, 'contract_id' => null, 'company_id' => $company, 'client_name' => $name, 'currency' => self::currency($in['currency'] ?? 'IRR')];
    }

    /** Whether a contract already has financial papers. */
    public static function used(string $contractId): bool
    {
        return (bool)self::select('SELECT 1 FROM contract_statements WHERE contract_id=? UNION ALL SELECT 1 FROM invoices WHERE contract_id=? UNION ALL SELECT 1 FROM receipts WHERE contract_id=? LIMIT 1',
            [$contractId, $contractId, $contractId]);
    }

    // ------------------------------------------------------------------ statements

    /** Totals of advance payments: received, still in cheques, already deducted, and what can still be deducted. */
    private static function advance(array $c, ?string $exceptStatement = null): array
    {
        $received = $pending = $recovered = 0;
        foreach (self::select('SELECT * FROM receipts WHERE contract_id=? AND is_advance=1 AND voided=0', [$c['id']]) as $r) {
            if (self::effective($r)) {
                $received += Money::of($r['amount']);
            } elseif (!self::dead($r)) {
                $pending += Money::of($r['amount']);
            }
        }
        foreach (self::select("SELECT * FROM invoices WHERE contract_id=? AND kind='invoice' AND status='issued'", [$c['id']]) as $i) {
            $recovered += self::totals($i)['advance'];
        }
        foreach (self::select("SELECT id,content FROM contract_statements WHERE contract_id=? AND status IN ('submitted','approved')", [$c['id']]) as $s) {
            $recovered += $s['id'] === $exceptStatement ? 0 : json_decode($s['content'], true)['totals']['advance'];
        }
        return ['received' => $received, 'pending' => $pending, 'recovered' => $recovered, 'remaining' => max(0, $received - $recovered)];
    }

    /** Lines and totals of a statement: cumulative work − work of the previous statement, then VAT and deductions. */
    private static function compute(array $c, array $s): array
    {
        $cur = (string)$c['currency'];
        $prev = self::select('SELECT content FROM contract_statements WHERE contract_id=? AND seq<? ORDER BY seq DESC LIMIT 1', [$c['id'], $s['seq']]);
        $prev = $prev ? json_decode($prev[0]['content'], true) : ['lines' => [], 'totals' => ['cumulative' => 0]];
        $before = array_column($prev['lines'], null, 'item_id');
        $lines = [];
        $sum = 0;
        foreach (ContractPricing::valuation($c)['items'] as $i) {
            $was = $before[$i['id']] ?? null;
            unset($before[$i['id']]);
            $l = ['item_id' => $i['id'], 'title' => $i['title'], 'doc_code' => $i['doc_code'], 'revision' => $i['revision'], 'cbs_code' => $i['cbs_code'],
                'step' => $i['step'], 'value' => $i['value'], 'pct' => $i['pct'], 'previous_pct' => $was['pct'] ?? 0,
                'cumulative' => $i['earned'], 'previous' => $was['cumulative'] ?? 0];
            $l['current'] = $l['cumulative'] - $l['previous'];
            $sum += $l['current'];
            $lines[] = $l;
        }
        foreach ($before as $was) { // an item deleted since then keeps what was already accepted
            $lines[] = ['previous' => $was['cumulative'], 'previous_pct' => $was['pct'], 'current' => 0, 'removed' => true] + $was;
        }
        $extras = json_decode((string)$s['extras'], true) ?: [];
        $sum += array_sum(array_column($extras, 'amount'));
        $adv = self::advance($c, $s['id']);
        $advance = $s['advance'] !== null ? Money::of($s['advance']) : max(0, min($adv['remaining'], Money::pct($sum, $c['advance_pct'], $cur)));
        $vat = Money::pct($sum, $s['vat_pct'], $cur);
        $retention = max(0, Money::pct($sum, $s['retention_pct'], $cur));
        $other = Money::of($s['other']);
        return ['lines' => $lines, 'extras' => $extras, 'totals' => ['cumulative' => $prev['totals']['cumulative'] + $sum, 'previous' => $prev['totals']['cumulative'],
            'current' => $sum, 'vat' => $vat, 'advance' => $advance, 'retention' => $retention, 'other' => $other,
            'net' => $sum + $vat - $advance - $retention - $other, 'advance_remaining' => $adv['remaining']]];
    }

    private static function moneyText(array $rows, array $keys): array
    {
        foreach ($keys as $k) {
            if (isset($rows[$k])) {
                $rows[$k] = Money::text($rows[$k]);
            }
        }
        return $rows;
    }

    private static function presentStatement(array $c, array $s, bool $lines = true): array
    {
        $x = $s['status'] === 'draft' ? self::compute($c, $s) : json_decode($s['content'], true);
        $out = ['id' => $s['id'], 'project_id' => $s['project_id'], 'contract_id' => $c['id'], 'contract_number' => $c['number'], 'contract_title' => $c['title'],
            'client' => $c['client_name'], 'seq' => (int)$s['seq'], 'number' => $s['number'], 'status' => $s['status'], 'version' => (int)$s['version'],
            'date_at' => (int)$s['date_at'], 'from_at' => $s['from_at'] === null ? null : (int)$s['from_at'], 'to_at' => (int)$s['to_at'], 'currency' => $c['currency'],
            'advance' => $s['advance'] === null ? null : Money::text(Money::of($s['advance'])), 'retention_pct' => (float)$s['retention_pct'], 'vat_pct' => (float)$s['vat_pct'],
            'other_label' => $s['other_label'], 'note' => $s['note'], 'client_name' => $s['client_name'], 'client_note' => $s['client_note'],
            'client_at' => $s['client_at'] === null ? null : (int)$s['client_at'], 'invoice_id' => $s['invoice_id'],
            'totals' => self::moneyText($x['totals'], array_keys($x['totals']))];
        if ($lines) {
            $out['lines'] = array_map(fn ($l) => self::moneyText($l, ['value', 'cumulative', 'previous', 'current']), $x['lines']);
            $out['extras'] = array_map(fn ($l) => self::moneyText($l, ['amount']), $x['extras']);
            $out['print_url'] = Http::$baseUrl . "/api/statements/{$s['id']}.html";
        }
        return Util::withTime($out);
    }

    public static function statement(Actor $a, array $in): array
    {
        $s = self::find($a, 'contract_statements', Util::id($in, 'statement_id'));
        return ['statement' => self::presentStatement(self::contract($a, $s['contract_id']), $s)];
    }

    public static function saveStatement(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            $id = Util::id($in, 'statement_id', false);
            $s = $id ? self::find($a, 'contract_statements', $id, true) : null;
            $c = self::contract($a, $s['contract_id'] ?? Util::id($in, 'contract_id'), true);
            if ($s) {
                self::version($in, $s);
                if ($s['status'] !== 'draft') {
                    throw new HttpError(409, 'only a draft statement can be edited');
                }
            } elseif ($c['status'] === 'draft') {
                throw new HttpError(409, 'activate the contract first');
            }
            $currency = self::currency($c['currency']);
            $f = [];
            if (!$s) {
                $last = self::select('SELECT * FROM contract_statements WHERE contract_id=? ORDER BY seq DESC LIMIT 1', [$c['id']])[0] ?? null;
                if ($last && !in_array($last['status'], ['approved', 'invoiced'], true)) {
                    throw new HttpError(409, 'finish the previous statement first');
                }
                $seq = ($last['seq'] ?? 0) + 1;
                $f = ['seq' => $seq, 'number' => $c['number'] . '-IPC-' . str_pad((string)$seq, 2, '0', STR_PAD_LEFT), 'date_at' => Contracts::today(), 'to_at' => Contracts::today(),
                    'from_at' => min(Contracts::today(), (int)($last ? Contracts::addDays((int)$last['to_at'], 1) : $c['start_at'] ?? Contracts::today())), 'retention_pct' => $c['retention_pct'], 'vat_pct' => $c['vat_pct']];
            }
            foreach (['date_at', 'to_at', 'from_at'] as $k) {
                if (array_key_exists($k, $in)) {
                    $f[$k] = Util::time($in[$k]) ?? ($k === 'from_at' ? null : Contracts::today());
                }
            }
            foreach (['retention_pct', 'vat_pct'] as $k) {
                if (array_key_exists($k, $in)) {
                    $f[$k] = self::percent($in[$k], $k);
                }
            }
            if (array_key_exists('advance', $in)) {
                $f['advance'] = $in['advance'] === null || $in['advance'] === '' ? null : Money::text(self::money($in['advance'], 'advance', $currency));
            }
            if (array_key_exists('other', $in)) {
                $f['other'] = Money::text(self::money($in['other'], 'other', $currency));
            }
            foreach (['other_label' => 255, 'note' => 2000] as $k => $max) {
                if (array_key_exists($k, $in)) {
                    $f[$k] = Util::str($in, $k, $max);
                }
            }
            if (array_key_exists('extras', $in)) {
                $f['extras'] = self::json(array_map(fn ($r) => ['title' => Util::str($r, 'title', 255, true), 'cbs_code' => Util::str($r, 'cbs_code', 32),
                    'amount' => self::money($r['amount'] ?? null, 'amount', $currency, true)], self::rows($in['extras'], 'extras', 50)));
            }
            $new = $f + ($s ?? []);
            if ($new['from_at'] !== null && (int)$new['from_at'] > (int)$new['to_at']) {
                throw new HttpError(422, 'the period ends before it starts');
            }
            if ($s) {
                self::update('contract_statements', $s, $f);
            } else {
                $id = Sync::uuid();
                $now = Auth::now();
                Contracts::write('contract_statements', $f + ['id' => $id, 'user_id' => $a->userId, 'project_id' => $c['project_id'], 'contract_id' => $c['id'],
                    'created_by' => mb_substr($a->name, 0, 64), 'created_at' => $now, 'updated_at' => $now]);
                History::log($a, $c['project_id'], null, 'statement_created', $f['number']);
            }
            return self::statement($a, ['statement_id' => $id]);
        });
    }

    public static function transitionStatement(Actor $a, array $in): array
    {
        $out = Atomic::run($a->userId, function () use ($a, $in) {
            self::human($a);
            $s = self::find($a, 'contract_statements', Util::id($in, 'statement_id'), true);
            self::version($in, $s);
            $to = (string)($in['status'] ?? '');
            self::moveStatement($a, $s, $to, Util::str($in, 'client_name', 255), Util::str($in, 'client_note', 2000));
            return self::statement($a, ['statement_id' => $s['id']]);
        });
        if ($out['statement']['status'] === 'submitted') {
            $out['mail'] = PortalContracts::notify($a->userId, $out['statement']['project_id'], ['finance', 'approve'], 'صورت‌وضعیت ' . $out['statement']['number'], 'صورت‌وضعیت تازه برای بررسی شما در درگاه است.');
        }
        return $out;
    }

    /** One step of a statement inside the workspace lock; the client portal answers through the same rules. */
    public static function moveStatement(Actor $a, array $s, string $to, ?string $client = null, ?string $note = null): void
    {
        if (!in_array($to, self::STATEMENT_NEXT[$s['status']], true)) {
            throw new HttpError(409, 'invalid statement status transition');
        }
        $c = self::contract($a, $s['contract_id']);
        $set = ['status' => $to];
        $hours = Db::pdo();
        if ($to === 'submitted') {
            $x = self::compute($c, $s);
            if (!$x['lines'] && !$x['extras']) {
                throw new HttpError(422, 'the statement has no lines');
            }
            if ($x['totals']['advance'] > $x['totals']['advance_remaining']) {
                throw new HttpError(422, 'the deducted advance is more than what remains of the received advance');
            }
            $set += ['content' => self::json($x), 'client_name' => null, 'client_note' => null, 'client_at' => null];
            $hours->prepare('UPDATE contract_hours SET statement_id=? WHERE contract_id=? AND statement_id IS NULL')->execute([$s['id'], $c['id']]);
        } elseif ($to === 'draft') {
            if (self::select('SELECT 1 FROM contract_statements WHERE contract_id=? AND seq>?', [$c['id'], $s['seq']])) {
                throw new HttpError(409, 'a later statement depends on this one');
            }
            if (self::select("SELECT 1 FROM invoices WHERE statement_id=? AND status<>'cancelled'", [$s['id']])) {
                throw new HttpError(409, 'delete the invoice draft of this statement first');
            }
            $hours->prepare('UPDATE contract_hours SET statement_id=NULL WHERE statement_id=?')->execute([$s['id']]);
        } else {
            if ($to === 'rejected' && $note === null) {
                throw new HttpError(422, 'write why the client rejected the statement (client_note)');
            }
            $set += ['client_name' => $client ?? $c['client_name'], 'client_note' => $note, 'client_at' => Auth::now()];
        }
        self::update('contract_statements', $s, $set);
        History::log($a, $s['project_id'], null, 'statement_' . $to, $s['number'] . ($note !== null ? ' — ' . $note : ''));
    }

    public static function deleteStatement(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            $s = self::find($a, 'contract_statements', Util::id($in, 'statement_id'), true);
            self::contract($a, $s['contract_id'], true);
            self::version($in, $s);
            if ($s['status'] !== 'draft') {
                throw new HttpError(409, 'only a draft statement can be deleted');
            }
            Db::pdo()->prepare('DELETE FROM contract_statements WHERE id=?')->execute([$s['id']]);
            History::log($a, $s['project_id'], null, 'statement_deleted', $s['number']);
            return ['deleted' => true];
        });
    }

    // ------------------------------------------------------------------ invoices

    /** Amounts of an invoice in hundredths. */
    private static function totals(array $i): array
    {
        $sub = 0;
        foreach (json_decode($i['items'], true) as $l) {
            $sub += self::lineTotal($l, $i['currency']);
        }
        $net = $sub - Money::of($i['discount']);
        $vat = Money::pct($net, $i['vat_pct'], $i['currency']);
        $ded = json_decode((string)$i['deductions'], true) ?: [];
        $by = fn (string $k) => array_sum(array_column(array_filter($ded, fn ($d) => $d['kind'] === $k), 'amount'));
        $all = array_sum(array_column($ded, 'amount'));
        return ['subtotal' => $sub, 'discount' => $sub - $net, 'net' => $net, 'vat' => $vat, 'total' => $net + $vat, 'deductions' => $all,
            'advance' => $by('advance'), 'retention' => $by('retention'), 'payable' => $net + $vat - $all];
    }

    private static function lineTotal(array $l, string $currency): int
    {
        return Money::share($l['price'], Money::parse($l['qty'], 3, 'qty'), 1000, $currency);
    }

    private static function effective(array $r): bool
    {
        return !(int)$r['voided'] && ($r['method'] !== 'cheque' || $r['cheque_status'] === 'cleared');
    }

    private static function dead(array $r): bool
    {
        return (int)$r['voided'] || ($r['method'] === 'cheque' && in_array($r['cheque_status'], self::DEAD, true));
    }

    /** Payments of every invoice of the workspace: [invoice id => [cleared, pending]]. */
    private static function paid(int $uid, ?string $exceptReceipt = null): array
    {
        $out = [];
        foreach (self::select("SELECT * FROM receipts WHERE user_id=? AND voided=0 AND allocations IS NOT NULL AND id<>?", [$uid, $exceptReceipt ?? '']) as $r) {
            if (!self::dead($r)) {
                foreach (json_decode($r['allocations'], true) as $x) {
                    $out[$x['invoice_id']] ??= [0, 0];
                    $out[$x['invoice_id']][self::effective($r) ? 0 : 1] += $x['amount'];
                }
            }
        }
        return $out;
    }

    private static function presentInvoice(array $i, array $paid, bool $full = true): array
    {
        $t = self::totals($i);
        [$cleared, $pending] = $paid[$i['id']] ?? [0, 0];
        $balance = $t['payable'] - $cleared;
        $live = $i['status'] === 'issued' && $i['kind'] === 'invoice';
        $out = ['id' => $i['id'], 'project_id' => $i['project_id'], 'contract_id' => $i['contract_id'], 'contract_number' => $i['contract_number'] ?? null, 'statement_id' => $i['statement_id'],
            'company_id' => $i['company_id'], 'client_name' => $i['client_name'], 'number' => $i['number'], 'kind' => $i['kind'], 'status' => $i['status'], 'version' => (int)$i['version'],
            'date_at' => (int)$i['date_at'], 'due_at' => $i['due_at'] === null ? null : (int)$i['due_at'], 'currency' => $i['currency'], 'vat_pct' => (float)$i['vat_pct'], 'note' => $i['note'],
            'payment' => !$live ? null : ($balance <= 0 ? 'paid' : ($cleared > 0 ? 'partial' : 'unpaid')), 'overdue' => $live && $balance > 0 && $i['due_at'] !== null && $i['due_at'] < Contracts::today(),
            'totals' => self::moneyText($t, array_keys($t)), 'cleared' => Money::text($cleared), 'pending' => Money::text($pending), 'balance' => Money::text($live ? $balance : 0),
            'available' => Money::text($live ? $balance - $pending : 0)];
        if ($full) {
            $out['items'] = array_map(fn ($l) => ['total' => Money::text(self::lineTotal($l, $i['currency'])), 'price' => Money::text($l['price'])] + $l, json_decode($i['items'], true));
            $out['deductions'] = array_map(fn ($d) => self::moneyText($d, ['amount']), json_decode((string)$i['deductions'], true) ?: []);
            $out['print_url'] = Http::$baseUrl . "/api/invoices/{$i['id']}.html";
        }
        return Util::withTime($out);
    }

    public static function invoice(Actor $a, array $in): array
    {
        $i = self::find($a, 'invoices', Util::id($in, 'invoice_id'));
        $i['contract_number'] = $i['contract_id'] ? self::contract($a, $i['contract_id'])['number'] : null;
        return ['invoice' => self::presentInvoice($i, self::paid($a->userId))];
    }

    /** Amounts of the invoice of an approved statement; they come from the statement and are not typed again. */
    private static function fromStatement(array $s, string $contract): array
    {
        $t = json_decode($s['content'], true)['totals'];
        if ($t['current'] <= 0 || $t['net'] < 0) {
            throw new HttpError(422, 'this statement has no positive amount to invoice');
        }
        $ded = [];
        foreach (['advance' => 'استهلاک پیش‌پرداخت', 'retention' => 'حسن انجام کار', 'other' => $s['other_label'] ?? 'سایر کسورات'] as $k => $label) {
            if ($t[$k]) {
                $ded[] = ['kind' => $k, 'label' => $label, 'amount' => $t[$k]];
            }
        }
        return ['items' => self::json([['title' => "کارکرد صورت‌وضعیت {$s['number']} – قرارداد $contract", 'unit' => 'مقطوع', 'qty' => '1', 'price' => $t['current']]]),
            'discount' => '0', 'vat_pct' => $s['vat_pct'], 'deductions' => self::json($ded)];
    }

    public static function saveInvoice(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            $id = Util::id($in, 'invoice_id', false);
            $i = $id ? self::find($a, 'invoices', $id, true) : null;
            $f = [];
            if ($i) {
                self::version($in, $i);
                if ($i['status'] !== 'draft') {
                    throw new HttpError(409, 'an issued invoice cannot be edited; cancel it and issue another one');
                }
                if ($i['contract_id']) {
                    self::contract($a, $i['contract_id'], true);
                }
            } else {
                $sid = Util::id($in, 'statement_id', false);
                if ($sid) {
                    $s = self::find($a, 'contract_statements', $sid, true);
                    if ($s['status'] !== 'approved') {
                        throw new HttpError(409, 'the client must approve the statement before it is invoiced');
                    }
                    if (self::select("SELECT 1 FROM invoices WHERE statement_id=? AND status<>'cancelled'", [$sid])) {
                        throw new HttpError(409, 'this statement already has an invoice');
                    }
                    $in['contract_id'] = $s['contract_id'];
                }
                $f = self::parties($a, $in) + ['date_at' => Contracts::today(), 'kind' => 'invoice'];
                if ($sid) {
                    $f += ['statement_id' => $sid] + self::fromStatement($s, self::contract($a, $s['contract_id'])['number']);
                } elseif (($in['kind'] ?? '') === 'proforma') {
                    $f['kind'] = 'proforma';
                }
                if ($f['contract_id'] && !array_key_exists('vat_pct', $in)) {
                    $f['vat_pct'] ??= self::contract($a, $f['contract_id'])['vat_pct'];
                }
            }
            $currency = $i['currency'] ?? $f['currency'];
            foreach (['date_at', 'due_at'] as $k) {
                if (array_key_exists($k, $in)) {
                    $f[$k] = Util::time($in[$k]) ?? ($k === 'due_at' ? null : Contracts::today());
                }
            }
            if (array_key_exists('note', $in)) {
                $f['note'] = Util::str($in, 'note', 2000);
            }
            $amounts = array_intersect_key($in, array_flip(['items', 'discount', 'vat_pct', 'deductions']));
            if ($amounts && ($i['statement_id'] ?? $f['statement_id'] ?? null)) {
                throw new HttpError(409, 'the amounts of this invoice come from its statement');
            }
            if (isset($amounts['items'])) {
                $f['items'] = self::json(array_map(function ($r) use ($currency) {
                    $qty = Money::parse($r['qty'] ?? '1', 3, 'qty');
                    if ($qty <= 0) {
                        throw new HttpError(422, 'qty must be more than zero');
                    }
                    return ['title' => Util::str($r, 'title', 500, true), 'unit' => Util::str($r, 'unit', 32), 'qty' => (string)($r['qty'] ?? '1'), 'price' => self::money($r['price'] ?? null, 'price', $currency)];
                }, self::rows($amounts['items'], 'items', 200)));
            }
            if (isset($amounts['discount'])) {
                $f['discount'] = Money::text(self::money($amounts['discount'], 'discount', $currency));
            }
            if (isset($amounts['vat_pct'])) {
                $f['vat_pct'] = self::percent($amounts['vat_pct'], 'vat_pct');
            }
            if (isset($amounts['deductions'])) {
                $f['deductions'] = self::json(array_map(function ($r) use ($currency) {
                    if (!in_array($r['kind'] ?? 'other', self::DEDUCTIONS, true)) {
                        throw new HttpError(422, 'unknown kind of deduction');
                    }
                    return ['kind' => $r['kind'] ?? 'other', 'label' => Util::str($r, 'label', 255, true), 'amount' => self::money($r['amount'] ?? null, 'amount', $currency)];
                }, self::rows($amounts['deductions'], 'deductions', 20)));
            }
            $f += $i ? [] : ['items' => '[]'];
            $new = $f + ($i ?? ['discount' => '0', 'vat_pct' => '0', 'deductions' => null]);
            $t = self::totals($new);
            if (json_decode($new['items'], true) === [] || $t['net'] < 0 || $t['payable'] < 0) {
                throw new HttpError(422, 'an invoice needs items, and its discount and deductions cannot exceed its amount');
            }
            if ($t['total'] > Money::MAX) {
                throw new HttpError(422, 'the amount is too large');
            }
            if ($i) {
                self::update('invoices', $i, $f);
            } else {
                $id = Sync::uuid();
                $now = Auth::now();
                Contracts::write('invoices', $f + ['id' => $id, 'user_id' => $a->userId, 'created_by' => mb_substr($a->name, 0, 64), 'created_at' => $now, 'updated_at' => $now]);
            }
            return self::invoice($a, ['invoice_id' => $id]);
        });
    }

    /** issued: takes the next number and becomes a receivable · cancelled: keeps its number, frees its statement · deleted: drafts only. */
    public static function transitionInvoice(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            $i = self::find($a, 'invoices', Util::id($in, 'invoice_id'), true);
            self::version($in, $i);
            $c = $i['contract_id'] ? self::contract($a, $i['contract_id'], true) : null;
            $s = $i['statement_id'] ? self::find($a, 'contract_statements', $i['statement_id']) : null;
            $to = (string)($in['status'] ?? '');
            if ($to === 'deleted' && $i['status'] === 'draft') {
                Db::pdo()->prepare('DELETE FROM invoices WHERE id=?')->execute([$i['id']]);
                return ['deleted' => true];
            }
            self::human($a);
            if ($to === 'issued' && $i['status'] === 'draft') {
                $t = self::totals($i);
                if ($t['advance'] && (!$c || $t['advance'] > self::advance($c, $i['statement_id'])['remaining'])) {
                    throw new HttpError(422, 'the deducted advance is more than what remains of the received advance');
                }
                $set = ['status' => 'issued', 'number' => self::allocate($a, 'invoices', $i['kind'] === 'proforma' ? 'PI' : 'INV', (int)$i['date_at'])];
                if ($i['due_at'] === null && $c) {
                    $set['due_at'] = Contracts::addDays((int)$i['date_at'], (int)$c['pay_days'], true);
                }
                if ($s) {
                    self::update('contract_statements', $s, ['status' => 'invoiced', 'invoice_id' => $i['id']]);
                }
            } elseif ($to === 'cancelled' && $i['status'] === 'issued') {
                if (isset(self::paid($a->userId)[$i['id']])) {
                    throw new HttpError(409, 'remove the payments of this invoice before cancelling it');
                }
                $set = ['status' => 'cancelled'];
                if ($s) {
                    self::update('contract_statements', $s, ['status' => 'approved', 'invoice_id' => null]);
                }
            } else {
                throw new HttpError(409, 'invalid invoice status transition');
            }
            self::update('invoices', $i, $set);
            History::log($a, $i['project_id'], null, 'invoice_' . $to, (string)($set['number'] ?? $i['number']));
            return self::invoice($a, ['invoice_id' => $i['id']]);
        });
    }

    // ------------------------------------------------------------------ receipts

    private static function presentReceipt(array $r): array
    {
        $alloc = json_decode((string)$r['allocations'], true) ?: [];
        $used = array_sum(array_column($alloc, 'amount'));
        return Util::withTime(['id' => $r['id'], 'project_id' => $r['project_id'], 'contract_id' => $r['contract_id'], 'company_id' => $r['company_id'], 'client_name' => $r['client_name'],
            'number' => $r['number'], 'date_at' => (int)$r['date_at'], 'amount' => Money::text(Money::of($r['amount'])), 'currency' => $r['currency'], 'method' => $r['method'], 'ref' => $r['ref'],
            'is_advance' => (bool)$r['is_advance'], 'cheque_bank' => $r['cheque_bank'], 'cheque_due_at' => $r['cheque_due_at'] === null ? null : (int)$r['cheque_due_at'], 'cheque_status' => $r['cheque_status'],
            'allocations' => array_map(fn ($x) => self::moneyText($x, ['amount']), $alloc), 'unallocated' => Money::text(Money::of($r['amount']) - $used), 'effective' => self::effective($r),
            'note' => $r['note'], 'voided' => (bool)$r['voided'], 'version' => (int)$r['version']]);
    }

    /** Every allocation goes to an issued invoice of the same customer and currency, and never beyond what is still open. */
    private static function checkAllocations(Actor $a, array $r, array $alloc): void
    {
        $paid = self::paid($a->userId, $r['id'] ?? null);
        $sum = 0;
        $seen = [];
        foreach ($alloc as $x) {
            $i = self::find($a, 'invoices', $x['invoice_id']);
            if ($i['status'] !== 'issued' || $i['kind'] !== 'invoice' || isset($seen[$i['id']])) {
                throw new HttpError(422, 'payments are allocated once to each issued invoice');
            }
            $seen[$i['id']] = 1;
            if ($i['currency'] !== $r['currency'] || self::customer($i) !== self::customer($r)) {
                throw new HttpError(422, 'the invoice belongs to another customer or currency');
            }
            if ($x['amount'] <= 0 || $x['amount'] > self::totals($i)['payable'] - array_sum($paid[$i['id']] ?? [0])) {
                throw new HttpError(422, 'the allocation is more than the open amount of invoice ' . $i['number']);
            }
            $sum += $x['amount'];
        }
        if ($sum > Money::of($r['amount'])) {
            throw new HttpError(422, 'allocations are more than the received amount');
        }
    }

    public static function saveReceipt(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            self::human($a);
            $id = Util::id($in, 'receipt_id', false);
            $r = $id ? self::find($a, 'receipts', $id, true) : null;
            if ($r) {
                self::version($in, $r);
                if ((int)$r['voided']) {
                    throw new HttpError(409, 'a voided receipt cannot be edited');
                }
                if ($r['contract_id']) {
                    self::contract($a, $r['contract_id'], true);
                }
                $f = [];
            } else {
                $f = self::parties($a, $in) + ['date_at' => Contracts::today(), 'method' => 'transfer', 'is_advance' => 0];
            }
            $currency = $r['currency'] ?? $f['currency'];
            if (!$r || array_key_exists('amount', $in)) {
                $n = self::money($in['amount'] ?? null, 'amount', $currency);
                if ($n === 0) {
                    throw new HttpError(422, 'amount is required');
                }
                $f['amount'] = Money::text($n);
            }
            foreach (['date_at', 'cheque_due_at'] as $k) {
                if (array_key_exists($k, $in)) {
                    $f[$k] = Util::time($in[$k]) ?? ($k === 'date_at' ? Contracts::today() : null);
                }
            }
            foreach (['ref' => 128, 'cheque_bank' => 128, 'note' => 2000] as $k => $max) {
                if (array_key_exists($k, $in)) {
                    $f[$k] = Util::str($in, $k, $max);
                }
            }
            if (array_key_exists('method', $in)) {
                if (!in_array($in['method'], self::METHODS, true)) {
                    throw new HttpError(422, 'unknown payment method');
                }
                $f['method'] = $in['method'];
            }
            if (array_key_exists('is_advance', $in)) {
                $f['is_advance'] = $in['is_advance'] ? 1 : 0;
            }
            if (array_key_exists('allocations', $in)) {
                $list = array_map(fn ($x) => ['invoice_id' => Util::id($x, 'invoice_id'), 'amount' => self::money($x['amount'] ?? null, 'amount', $currency)], self::rows($in['allocations'], 'allocations', 100));
                $f['allocations'] = $list ? self::json($list) : null;
            }
            $new = $f + ($r ?? ['cheque_status' => null, 'cheque_due_at' => null, 'allocations' => null, 'voided' => 0]);
            if ($new['method'] === 'cheque') {
                $f['cheque_status'] = $new['cheque_status'] ??= 'pending';
                if ($new['cheque_due_at'] === null) {
                    throw new HttpError(422, 'a cheque needs its due date');
                }
            } else {
                $f['cheque_status'] = $new['cheque_status'] = null;
            }
            $alloc = json_decode((string)$new['allocations'], true) ?: [];
            if ((int)$new['is_advance'] && (!$new['contract_id'] || $alloc)) {
                throw new HttpError(422, 'an advance belongs to a contract and is deducted in invoices, not allocated to them');
            }
            self::checkAllocations($a, $new, $alloc);
            if ($r) {
                self::update('receipts', $r, $f);
                self::advanceCovered($r['contract_id']);
            } else {
                $id = Sync::uuid();
                $now = Auth::now();
                $f['number'] = self::allocate($a, 'receipts', 'RC', (int)$f['date_at']);
                Contracts::write('receipts', $f + ['id' => $id, 'user_id' => $a->userId, 'created_by' => mb_substr($a->name, 0, 64), 'created_at' => $now, 'updated_at' => $now]);
            }
            History::log($a, $new['project_id'], null, $r ? 'receipt_updated' : 'receipt_created', ($f['number'] ?? $new['number']) . ' — ' . Money::text(Money::of($new['amount'])) . ' ' . $currency);
            return ['receipt' => self::presentReceipt(self::find($a, 'receipts', $id))];
        });
    }

    /** An advance that was already deducted in an invoice or statement cannot disappear behind it. */
    private static function advanceCovered(?string $contractId): void
    {
        if ($contractId) {
            $x = self::advance(['id' => $contractId]);
            if ($x['recovered'] > $x['received']) {
                throw new HttpError(409, 'this advance was already deducted in a statement or invoice');
            }
        }
    }

    /** Cheque states and voiding. A cheque that comes back to life must still fit its invoices. */
    public static function setReceiptStatus(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            self::human($a);
            $r = self::find($a, 'receipts', Util::id($in, 'receipt_id'), true);
            self::version($in, $r);
            $to = (string)($in['status'] ?? '');
            if ((int)$r['voided'] || $to === $r['cheque_status']) {
                throw new HttpError(409, 'the receipt is already in this state');
            }
            if ($to === 'void') {
                $set = ['voided' => 1];
            } elseif ($r['method'] === 'cheque' && in_array($to, self::CHEQUE, true)) {
                $set = ['cheque_status' => $to];
                if (self::dead($r) && !in_array($to, self::DEAD, true)) {
                    self::checkAllocations($a, $r, json_decode((string)$r['allocations'], true) ?: []);
                }
            } else {
                throw new HttpError(422, 'unknown receipt status');
            }
            self::update('receipts', $r, $set);
            if ((int)$r['is_advance']) {
                self::advanceCovered($r['contract_id']);
            }
            History::log($a, $r['project_id'], null, 'receipt_' . $to, $r['number']);
            return ['receipt' => self::presentReceipt(self::find($a, 'receipts', $r['id']))];
        });
    }

    // ------------------------------------------------------------------ accounts and lists

    /** The whole financial picture of one contract. */
    public static function account(Actor $a, array $in): array
    {
        $c = self::contract($a, Util::id($in, 'contract_id'));
        $paid = self::paid($a->userId);
        $amount = self::recognised($c);
        $net = $retention = $open = $received = $pending = 0;
        $invoices = [];
        foreach (self::select('SELECT * FROM invoices WHERE contract_id=? ORDER BY date_at DESC,created_at DESC', [$c['id']]) as $i) {
            $invoices[] = self::presentInvoice($i, $paid, false);
            if ($i['status'] === 'issued' && $i['kind'] === 'invoice') {
                $t = self::totals($i);
                $net += $t['net'];
                $retention += $t['retention'];
                $open += max(0, $t['payable'] - ($paid[$i['id']][0] ?? 0));
            }
        }
        $receipts = self::select('SELECT * FROM receipts WHERE contract_id=? ORDER BY date_at DESC,created_at DESC', [$c['id']]);
        foreach ($receipts as $r) {
            if (self::effective($r)) {
                $received += Money::of($r['amount']);
            } elseif (!self::dead($r)) {
                $pending += Money::of($r['amount']);
            }
        }
        $adv = self::advance($c) + ['target' => Money::pct(Money::of($c['amount']), $c['advance_pct'], $c['currency'])];
        return ['contract_id' => $c['id'], 'number' => $c['number'], 'title' => $c['title'], 'currency' => $c['currency'], 'customer' => self::customer($c),
            'totals' => self::moneyText(['amount' => $amount, 'invoiced' => $net, 'not_invoiced' => max(0, $amount - $net), 'received' => $received, 'pending' => $pending,
                'open_invoices' => $open, 'retention_held' => $retention], ['amount', 'invoiced', 'not_invoiced', 'received', 'pending', 'open_invoices', 'retention_held']),
            'advance' => self::moneyText($adv, array_keys($adv)),
            'statements' => array_map(fn ($s) => self::presentStatement($c, $s, false), self::select('SELECT * FROM contract_statements WHERE contract_id=? ORDER BY seq DESC', [$c['id']])),
            'invoices' => $invoices, 'receipts' => array_map([self::class, 'presentReceipt'], $receipts)];
    }

    /** Page of invoices or receipts of the projects this actor may open. */
    private static function page(Actor $a, array $in, string $table, string $key, callable $present): array
    {
        Policy::module($a, 'finance');
        $scope = Contracts::scope($a, Util::id($in, 'project_id', false));
        if ($scope === null) {
            return [$key => [], 'has_more' => false, 'next_offset' => null];
        }
        [$where, $args] = $scope;
        $limit = max(1, min(100, (int)($in['limit'] ?? 50)));
        $offset = max(0, (int)($in['offset'] ?? 0));
        if (!empty($in['status']) && $table === 'invoices') {
            $where .= ' AND c.status=?';
            $args[] = (string)$in['status'];
        }
        $rows = self::select("SELECT c.*,p.name AS project_name,k.number AS contract_number FROM `$table` c JOIN projects p ON p.id=c.project_id AND p.deleted=0
            LEFT JOIN contracts k ON k.id=c.contract_id WHERE c.user_id=?$where ORDER BY c.date_at DESC,c.created_at DESC,c.id LIMIT " . ($limit + 1) . " OFFSET $offset", [$a->userId, ...$args]);
        $more = count($rows) > $limit;
        return [$key => array_map(fn ($r) => $present($r) + ['project_name' => $r['project_name'], 'contract_number' => $r['contract_number']], array_slice($rows, 0, $limit)),
            'has_more' => $more, 'next_offset' => $more ? $offset + $limit : null];
    }

    public static function invoices(Actor $a, array $in): array
    {
        $paid = self::paid($a->userId);
        return self::page($a, $in, 'invoices', 'invoices', fn ($r) => self::presentInvoice($r, $paid, false));
    }

    public static function receipts(Actor $a, array $in): array
    {
        return self::page($a, $in, 'receipts', 'receipts', [self::class, 'presentReceipt']);
    }

    /** The company of the bank, or the typed name; papers of a contract always follow the contract. */
    private static function customer(array $row): string
    {
        if (!empty($row['contract_id'])) {
            $c = self::select('SELECT company_id,client_name FROM contracts WHERE id=?', [$row['contract_id']])[0] ?? $row;
            $row = $c;
        }
        return $row['company_id'] ?? 'name:' . mb_strtolower(trim((string)$row['client_name']));
    }

    /** A signed contract is a receivable from its start; a terminated one only for what was invoiced. */
    private static function recognised(array $c): int
    {
        return in_array($c['status'], ['active', 'suspended', 'completed'], true) ? Money::of($c['amount']) : 0;
    }

    /** Ledger lines of every accessible customer: [customer|currency => [name, currency, pending, lines]]. */
    private static function books(Actor $a): array
    {
        $a->require('read');
        Policy::module($a, 'finance');
        $scope = Contracts::scope($a, null);
        if ($scope === null) {
            return [];
        }
        $load = fn (string $table, string $x) => self::select("SELECT c.* FROM `$table` c JOIN projects p ON p.id=c.project_id AND p.deleted=0 WHERE c.user_id=?{$scope[0]} $x", [$a->userId, ...$scope[1]]);
        $contracts = array_column($load('contracts', ''), null, 'id');
        $books = [];
        $add = function (array $row, int $debit, int $credit, array $line) use (&$books, $contracts) {
            $c = $contracts[$row['contract_id'] ?? $row['id']] ?? $row;
            $key = ($c['company_id'] ?? 'name:' . mb_strtolower(trim((string)$c['client_name']))) . '|' . $row['currency'];
            $books[$key] ??= ['customer' => explode('|', $key)[0], 'name' => $c['client_name'], 'currency' => $row['currency'], 'pending' => 0, 'lines' => []];
            if ($line) {
                $books[$key]['lines'][] = $line + ['debit' => $debit, 'credit' => $credit, 'project_id' => $row['project_id'], 'contract_id' => isset($contracts[$c['id']]) ? $c['id'] : null];
            } else {
                $books[$key]['pending'] += $credit;
            }
        };
        foreach ($contracts as $c) {
            if ($n = self::recognised($c)) {
                $add($c, $n, 0, ['date_at' => (int)($c['start_at'] ?? $c['sign_at'] ?? $c['created_at']), 'type' => 'contract', 'id' => $c['id'], 'ref' => $c['number'], 'title' => $c['title']]);
            }
        }
        $billed = [];
        foreach ($load('invoices', "AND c.status='issued' AND c.kind='invoice' ORDER BY c.date_at,c.created_at") as $i) {
            $t = self::totals($i);
            $debit = $t['total'];
            if ($c = $contracts[$i['contract_id']] ?? null) { // the contract amount is already owed: only VAT and the excess are new
                $before = $billed[$c['id']] ?? 0;
                $billed[$c['id']] = $before + $t['net'];
                $top = self::recognised($c);
                $debit = $t['vat'] + max(0, $billed[$c['id']] - $top) - max(0, $before - $top);
            }
            $add($i, $debit, 0, ['date_at' => (int)$i['date_at'], 'type' => 'invoice', 'id' => $i['id'], 'ref' => $i['number'], 'title' => $i['note'], 'total' => Money::text($t['total'])]);
        }
        foreach ($load('receipts', 'AND c.voided=0') as $r) {
            $n = Money::of($r['amount']);
            if (self::effective($r)) {
                $add($r, 0, $n, ['date_at' => (int)$r['date_at'], 'type' => 'receipt', 'id' => $r['id'], 'ref' => $r['number'], 'title' => $r['ref']]);
            } elseif (!self::dead($r)) {
                $add($r, 0, $n, []);
            }
        }
        return $books;
    }

    public static function balances(Actor $a, array $in): array
    {
        $out = [];
        foreach (self::books($a) as $b) {
            $debit = array_sum(array_column($b['lines'], 'debit'));
            $credit = array_sum(array_column($b['lines'], 'credit'));
            $out[] = ['customer' => $b['customer'], 'name' => $b['name'], 'currency' => $b['currency'], 'debit' => Money::text($debit), 'credit' => Money::text($credit),
                'balance' => Money::text($debit - $credit), 'pending' => Money::text($b['pending'])];
        }
        usort($out, fn ($x, $y) => (float)$y['balance'] <=> (float)$x['balance']);
        return ['customers' => $out];
    }

    public static function ledger(Actor $a, array $in): array
    {
        $b = self::books($a)[($in['customer'] ?? '') . '|' . ($in['currency'] ?? 'IRR')] ?? throw new HttpError(404, 'customer has no financial records');
        usort($b['lines'], fn ($x, $y) => $x['date_at'] <=> $y['date_at']);
        $n = 0;
        foreach ($b['lines'] as &$l) {
            $n += $l['debit'] - $l['credit'];
            $l = Util::withTime(self::moneyText($l, ['debit', 'credit']) + ['balance' => Money::text($n)]);
        }
        unset($l);
        return ['balance' => Money::text($n), 'pending' => Money::text($b['pending'])] + $b;
    }

    /** Unpaid invoices and uncashed cheques due up to $days ahead, overdue first. */
    public static function dues(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'finance');
        $scope = Contracts::scope($a, Util::id($in, 'project_id', false));
        if ($scope === null) {
            return ['dues' => []];
        }
        $today = Contracts::today();
        $until = Contracts::addDays($today, max(0, min(3650, (int)($in['days'] ?? 30))));
        $load = fn (string $table, string $x) => self::select("SELECT c.*,p.name AS project_name FROM `$table` c JOIN projects p ON p.id=c.project_id AND p.deleted=0 WHERE c.user_id=?{$scope[0]} $x", [$a->userId, ...$scope[1], $until]);
        $paid = self::paid($a->userId);
        $out = [];
        $row = fn (array $r, string $type, int $due, int $amount) => ['type' => $type, 'id' => $r['id'], 'number' => $r['number'], 'client_name' => $r['client_name'], 'project_id' => $r['project_id'],
            'project_name' => $r['project_name'], 'contract_id' => $r['contract_id'], 'due_at' => $due, 'overdue' => $due < $today, 'amount' => Money::text($amount), 'currency' => $r['currency']];
        foreach ($load('invoices', "AND c.status='issued' AND c.kind='invoice' AND c.due_at<=?") as $i) {
            $left = self::totals($i)['payable'] - ($paid[$i['id']][0] ?? 0);
            if ($left > 0) {
                $out[] = $row($i, 'invoice', (int)$i['due_at'], $left);
            }
        }
        foreach ($load('receipts', "AND c.voided=0 AND c.cheque_status IN ('pending','deposited') AND c.cheque_due_at<=?") as $r) {
            $out[] = $row($r, 'cheque', (int)$r['cheque_due_at'], Money::of($r['amount']));
        }
        usort($out, fn ($x, $y) => $x['due_at'] <=> $y['due_at']);
        return ['dues' => array_map([Util::class, 'withTime'], $out)];
    }

    // ------------------------------------------------------------------ tools

    public static function tools(): array
    {
        $s = fn (string|array $type, string $d, array $x = []) => ['type' => $type, 'description' => $d] + $x;
        $date = fn (string $d) => $s(['string', 'integer', 'null'], $d . ' Gregorian YYYY-MM-DD or milliseconds.');
        $num = fn (string $d) => $s(['string', 'number', 'null'], $d);
        $list = fn (string $d, array $p) => $s('array', $d, ['items' => ['type' => 'object', 'properties' => (object)$p]]);
        $def = fn (string $d, array $p, array $req, bool $read, callable $run) => ['description' => $d, 'read' => $read, 'run' => $run,
            'input' => ['type' => 'object', 'properties' => (object)$p, 'required' => $req, 'additionalProperties' => false]];
        $base = ['base_version' => $s('integer', 'Version read before the change')];
        $cid = ['contract_id' => $s('string', 'Contract UUID')];
        $pid = ['project_id' => $s('string', 'Project UUID')];
        $page = ['limit' => $s('integer', 'Page size, max 100'), 'offset' => $s('integer', 'Page offset')];
        $payer = $cid + $pid + ['company_id' => $s('string', 'Company of the bank (without contract)'), 'client_name' => $s('string', 'Customer (without contract or company)'),
            'currency' => $s('string', 'Currency without contract, default IRR')];
        return [
            'get_contract_account' => $def('Financial account of a contract: amount, invoiced, received, advance, retention, and its statements, invoices and receipts.', $cid, ['contract_id'], true,
                fn (Actor $a, array $i) => self::account($a, $i)),
            'get_statement' => $def('One progress statement with lines (cumulative − previous = current), VAT, deductions and net.', ['statement_id' => $s('string', 'Statement UUID')], ['statement_id'], true,
                fn (Actor $a, array $i) => self::statement($a, $i)),
            'save_statement' => $def('Create the next progress statement of a contract, or edit a draft (statement_id, base_version). Lines come from the priced items and the progress of their documents.', $cid + $base + [
                'statement_id' => $s('string', 'Draft to edit'), 'date_at' => $date('Date.'), 'from_at' => $date('Period start.'), 'to_at' => $date('Period end.'),
                'advance' => $num('Advance to deduct (null = automatic)'), 'retention_pct' => $num('Retention %'), 'vat_pct' => $num('VAT %'), 'other' => $num('Other deduction'),
                'other_label' => $s(['string', 'null'], 'What the other deduction is'), 'note' => $s(['string', 'null'], 'Note'),
                'extras' => $list('Extra work or adjustments of this statement only (replaces the list)', ['title' => $s('string', 'Title'), 'cbs_code' => $s('string', 'CBS code'), 'amount' => $num('Amount, may be negative')])],
                [], false, fn (Actor $a, array $i) => self::saveStatement($a, $i)),
            'transition_statement' => $def('Human only: submit a statement, record the client answer (approved, or rejected with client_note), or take it back to draft.', $base + [
                'statement_id' => $s('string', 'Statement UUID'), 'status' => $s('string', 'New status', ['enum' => ['submitted', 'approved', 'rejected', 'draft']]),
                'client_name' => $s('string', 'Who answered'), 'client_note' => $s('string', 'Answer or letter number')], ['statement_id', 'base_version', 'status'], false, fn (Actor $a, array $i) => self::transitionStatement($a, $i)),
            'delete_statement' => $def('Delete a draft statement.', $base + ['statement_id' => $s('string', 'Statement UUID')], ['statement_id', 'base_version'], false, fn (Actor $a, array $i) => self::deleteStatement($a, $i)),
            'list_invoices' => $def('Invoices with payment state, newest first.', $pid + $page + ['status' => $s('string', 'Only this status', ['enum' => ['draft', 'issued', 'cancelled']])], [], true, fn (Actor $a, array $i) => self::invoices($a, $i)),
            'get_invoice' => $def('One invoice with items, deductions, totals and payments.', ['invoice_id' => $s('string', 'Invoice UUID')], ['invoice_id'], true, fn (Actor $a, array $i) => self::invoice($a, $i)),
            'save_invoice' => $def('Create or edit an invoice draft: from an approved statement (statement_id only), for a contract (contract_id) or for a customer of a project.', $payer + $base + [
                'invoice_id' => $s('string', 'Draft to edit'), 'statement_id' => $s('string', 'Approved statement'), 'kind' => $s('string', 'Kind', ['enum' => ['invoice', 'proforma']]),
                'date_at' => $date('Date.'), 'due_at' => $date('Payment due (default from the contract).'), 'vat_pct' => $num('VAT %'), 'discount' => $num('Discount'), 'note' => $s(['string', 'null'], 'Note'),
                'items' => $list('Items (replaces the list)', ['title' => $s('string', 'Title'), 'unit' => $s('string', 'Unit'), 'qty' => $num('Quantity'), 'price' => $num('Unit price')]),
                'deductions' => $list('Deductions (replaces the list)', ['kind' => $s('string', 'Kind', ['enum' => self::DEDUCTIONS]), 'label' => $s('string', 'Label'), 'amount' => $num('Amount')])],
                [], false, fn (Actor $a, array $i) => self::saveInvoice($a, $i)),
            'transition_invoice' => $def('Issue an invoice draft (human only; takes the next number), cancel an issued unpaid one (human only), or delete a draft.', $base + [
                'invoice_id' => $s('string', 'Invoice UUID'), 'status' => $s('string', 'New status', ['enum' => ['issued', 'cancelled', 'deleted']])], ['invoice_id', 'base_version', 'status'], false,
                fn (Actor $a, array $i) => self::transitionInvoice($a, $i)),
            'list_receipts' => $def('Received payments and cheques, newest first.', $pid + $page, [], true, fn (Actor $a, array $i) => self::receipts($a, $i)),
            'save_receipt' => $def('Human only: register or edit a received payment and allocate it to invoices of the same customer. A cheque counts after it clears.', $payer + $base + [
                'receipt_id' => $s('string', 'Receipt to edit'), 'amount' => $num('Amount'), 'date_at' => $date('Date.'), 'method' => $s('string', 'Method', ['enum' => self::METHODS]), 'ref' => $s(['string', 'null'], 'Reference or cheque number'),
                'is_advance' => $s('boolean', 'Advance payment of the contract'), 'cheque_bank' => $s(['string', 'null'], 'Bank of the cheque'), 'cheque_due_at' => $date('Due date of the cheque.'), 'note' => $s(['string', 'null'], 'Note'),
                'allocations' => $list('Invoices this payment settles (replaces the list)', ['invoice_id' => $s('string', 'Invoice UUID'), 'amount' => $num('Amount')])], [], false, fn (Actor $a, array $i) => self::saveReceipt($a, $i)),
            'set_receipt_status' => $def('Human only: move a cheque (deposited, cleared, bounced, returned, pending) or void a receipt.', $base + [
                'receipt_id' => $s('string', 'Receipt UUID'), 'status' => $s('string', 'New status', ['enum' => [...self::CHEQUE, 'void']])], ['receipt_id', 'base_version', 'status'], false, fn (Actor $a, array $i) => self::setReceiptStatus($a, $i)),
            'list_customer_balances' => $def('Balance of every customer and currency: contracts and invoices minus cleared payments; uncleared cheques are shown as pending.', [], [], true, fn (Actor $a, array $i) => self::balances($a, $i)),
            'get_customer_ledger' => $def('Ledger of one customer with running balance.', ['customer' => $s('string', 'customer from list_customer_balances'), 'currency' => $s('string', 'Currency, default IRR')], ['customer'], true,
                fn (Actor $a, array $i) => self::ledger($a, $i)),
            'list_finance_dues' => $def('Unpaid invoices and uncashed cheques due in the next days, overdue first.', $pid + ['days' => $s('integer', 'Days ahead, default 30')], [], true, fn (Actor $a, array $i) => self::dues($a, $i)),
        ];
    }
}
