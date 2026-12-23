<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 3.0 stage 4: a client asks for a document that is not in the MDL (DRQ). We offer an amount and a delivery time, the
 * client accepts, bargains or withdraws, and an agreed request becomes a planned document (and a priced contract item).
 */
final class DocRequests
{
    public const STATUSES = ['open', 'offered', 'countered', 'agreed', 'declined', 'cancelled'];
    /** side → action → [states it is allowed in, new state] */
    private const STEPS = [
        'us' => ['offer' => [['open', 'offered', 'countered'], 'offered'], 'accept' => [['countered'], 'agreed'], 'decline' => [['open', 'offered', 'countered'], 'declined']],
        'client' => ['accept' => [['offered'], 'agreed'], 'counter' => [['offered'], 'countered'], 'cancel' => [['open', 'offered', 'countered'], 'cancelled']],
    ];

    public static function migrate(): void
    {
        Db::pdo()->exec("CREATE TABLE IF NOT EXISTS doc_requests (
            id CHAR(36) PRIMARY KEY, user_id INT NOT NULL, project_id CHAR(36) NOT NULL, contract_id CHAR(36) NULL, seq INT NOT NULL,
            title VARCHAR(255) NOT NULL, description TEXT NULL, needed_at BIGINT NULL, requested_by VARCHAR(255) NULL, currency VARCHAR(12) NOT NULL DEFAULT 'IRR',
            status VARCHAR(10) NOT NULL DEFAULT 'open', terms TEXT NULL, file_id CHAR(36) NULL,
            version INT NOT NULL DEFAULT 1, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
            UNIQUE KEY request_seq(project_id,seq)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $have = array_column(Db::pdo()->query('SHOW COLUMNS FROM portal_access')->fetchAll(), 'Field');
        if (!in_array('sections', $have, true)) {
            Db::pdo()->exec('ALTER TABLE portal_access ADD COLUMN sections VARCHAR(120) NULL');
        }
    }

    public static function present(array $r): array
    {
        $terms = json_decode((string)$r['terms'], true) ?: [];
        return ['id' => $r['id'], 'project_id' => $r['project_id'], 'contract_id' => $r['contract_id'], 'number' => 'DRQ-' . str_pad((string)$r['seq'], 3, '0', STR_PAD_LEFT),
            'title' => $r['title'], 'description' => $r['description'], 'needed_at' => $r['needed_at'] === null ? null : (int)$r['needed_at'], 'requested_by' => $r['requested_by'],
            'currency' => $r['currency'], 'status' => $r['status'], 'terms' => $terms, 'file_id' => $r['file_id'], 'version' => (int)$r['version'], 'created_at' => (int)$r['created_at']];
    }

    public static function rows(int $uid, string $pid): array
    {
        $q = Db::pdo()->prepare('SELECT * FROM doc_requests WHERE user_id=? AND project_id=? ORDER BY seq DESC LIMIT 500');
        $q->execute([$uid, $pid]);
        return array_map([self::class, 'present'], $q->fetchAll());
    }

    public static function find(int $uid, string $id): array
    {
        $q = Db::pdo()->prepare('SELECT * FROM doc_requests WHERE id=? AND user_id=?');
        $q->execute([$id, $uid]);
        return $q->fetch() ?: throw new HttpError(404, 'request not found');
    }

    /** New request of a client; call inside the workspace lock. */
    public static function create(int $uid, string $pid, array $in, string $by): string
    {
        $pdo = Db::pdo();
        $q = $pdo->prepare("SELECT COUNT(*) FROM doc_requests WHERE project_id=? AND status IN ('open','offered','countered')");
        $q->execute([$pid]);
        if ((int)$q->fetchColumn() >= 100) {
            throw new HttpError(429, 'too many open requests');
        }
        $contract = Util::id($in, 'contract_id', false);
        $q = $pdo->prepare("SELECT id,currency FROM contracts WHERE user_id=? AND project_id=? AND status IN ('active','suspended') ORDER BY id=? DESC, start_at DESC");
        $q->execute([$uid, $pid, $contract ?? '']);
        $c = $q->fetch() ?: null;
        if ($contract !== null && ($c['id'] ?? null) !== $contract) {
            throw new HttpError(422, 'the contract is not active in this project');
        }
        $q = $pdo->prepare('SELECT COALESCE(MAX(seq),0)+1 FROM doc_requests WHERE project_id=?');
        $q->execute([$pid]);
        $id = Sync::uuid();
        $now = Auth::now();
        Contracts::write('doc_requests', ['id' => $id, 'user_id' => $uid, 'project_id' => $pid, 'contract_id' => $c['id'] ?? null, 'seq' => (int)$q->fetchColumn(),
            'title' => Util::str($in, 'title', 255, true), 'description' => Util::str($in, 'description', 4000), 'needed_at' => Util::time($in['needed_at'] ?? null),
            'requested_by' => mb_substr($by, 0, 255), 'currency' => ($c['currency'] ?? null) ?: 'IRR', 'created_at' => $now, 'updated_at' => $now]);
        return $id;
    }

    /** One step of the negotiation; call inside the workspace lock. The version stops anyone accepting terms that just changed. */
    public static function step(array $r, string $side, array $in, string $by): void
    {
        $step = self::STEPS[$side][(string)($in['action'] ?? '')] ?? throw new HttpError(422, 'unknown action');
        if ((int)($in['base_version'] ?? 0) !== (int)$r['version']) {
            throw new HttpError(409, 'this request changed; reload it first');
        }
        if (!in_array($r['status'], $step[0], true)) {
            throw new HttpError(409, 'this step is not possible in the current state');
        }
        $action = $in['action'];
        $terms = json_decode((string)$r['terms'], true) ?: [];
        $t = ['side' => $side, 'by' => $by, 'action' => $action, 'at' => Auth::now(), 'note' => Util::str($in, 'note', 1000)];
        if (in_array($action, ['offer', 'counter'], true)) {
            $n = Money::parse($in['amount'] ?? '', 2, 'amount');
            $days = $in['days'] ?? null;
            if ($n < 0 || ($n % 100 && in_array($r['currency'], ['IRR', 'IRT'], true))) {
                throw new HttpError(422, 'amount must be a whole nonnegative number');
            }
            if ($days !== null && $days !== '' && filter_var($days, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3650]]) === false) {
                throw new HttpError(422, 'days must be between 0 and 3650');
            }
            $t += ['amount' => Money::text($n), 'days' => $days === null || $days === '' ? (self::agreed($terms)['days'] ?? null) : (int)$days];
        } elseif ($action === 'decline' && $t['note'] === null) {
            throw new HttpError(422, 'write the reason (note)');
        }
        if (count($terms) >= 60) {
            throw new HttpError(409, 'this negotiation is too long; open a new request');
        }
        Contracts::write('doc_requests', ['status' => $step[1], 'terms' => json_encode([...$terms, $t], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'version' => (int)$r['version'] + 1, 'updated_at' => Auth::now()], $r['id']);
    }

    /** The last amount and delivery on the table. */
    public static function agreed(array $terms): ?array
    {
        foreach (array_reverse($terms) as $t) {
            if (isset($t['amount'])) {
                return $t;
            }
        }
        return null;
    }

    // ------------------------------------------------------------------ team

    private static function access(Actor $a, string $pid, bool $write): void
    {
        $a->require($write ? 'write' : 'read');
        Policy::module($a, 'documents');
        Policy::module($a, 'contracts');
        Projects::get($a, $pid);
        if ($write) {
            if ($a->isAgent()) {
                throw new HttpError(403, 'answering a client requires a human');
            }
            $a->requireLevel($pid, 'editor');
        }
    }

    public static function listing(Actor $a, array $in): array
    {
        $pid = Util::id($in, 'project_id');
        self::access($a, $pid, false);
        return ['requests' => array_map([Util::class, 'withTime'], self::rows($a->userId, $pid))];
    }

    public static function answer(Actor $a, array $in): array
    {
        $r = Atomic::run($a->userId, function () use ($a, $in) {
            $r = self::find($a->userId, Util::id($in, 'request_id'));
            self::access($a, $r['project_id'], true);
            self::step($r, 'us', $in, $a->name);
            $r = self::present(self::find($a->userId, $r['id']));
            History::log($a, $r['project_id'], null, 'document_request', $r['number'] . ' ' . $r['title'] . ': ' . $r['status']);
            return $r;
        });
        $mail = PortalContracts::notify($a->userId, $r['project_id'], ['requests'], 'پاسخ به درخواست سند ' . $r['number'], $r['title']);
        return ['request' => $r, 'mail' => $mail];
    }

    /** Agreed request → planned document with the next number, and an item of a contract priced per document. */
    public static function add(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            $r = self::find($a->userId, Util::id($in, 'request_id'));
            self::access($a, $r['project_id'], true);
            if ($r['status'] !== 'agreed' || $r['file_id'] !== null) {
                throw new HttpError(409, 'only an agreed request that is not in the MDL yet can be added');
            }
            $t = self::agreed(json_decode((string)$r['terms'], true) ?: []);
            $code = Util::str($in, 'doc_code', 128) ?? DocNumbers::nextCode($a, ['project_id' => $r['project_id'], 'discipline' => $in['discipline'] ?? null, 'type' => $in['type'] ?? null])['doc_code'];
            $due = ($t['days'] ?? null) === null ? $r['needed_at'] : Contracts::addDays(Contracts::today(), $t['days']);
            $type = (string)($in['type'] ?? '');
            $fid = Documents::plan($a, ['project_id' => $r['project_id'], 'doc_code' => $code, 'doc_title' => $r['title'], 'discipline' => $in['discipline'] ?? null,
                'category' => in_array($type, ['drawing', 'calculation', 'datasheet', 'report'], true) ? $type : 'document', 'planned_at' => $due, 'note' => 'DRQ-' . $r['seq']])['file_id'];
            $priced = false;
            $c = $r['contract_id'] ? Contracts::find($a, $r['contract_id']) : null;
            if ($c && $t && in_array($c['pricing'], ['unit', 'float'], true) && in_array($c['status'], ['active', 'suspended'], true)) {
                ContractPricing::saveItems($a, ['contract_id' => $c['id'], 'base_version' => $c['version'], 'items' => [['title' => $r['title'], 'file_id' => $fid, 'qty' => '1', 'unit_rate' => $t['amount'], 'due_at' => $due]]]);
                $priced = true;
            }
            Contracts::write('doc_requests', ['file_id' => $fid, 'version' => (int)$r['version'] + 1, 'updated_at' => Auth::now()], $r['id']);
            return ['request' => self::present(self::find($a->userId, $r['id'])), 'doc_code' => $code, 'contract_item' => $priced];
        });
    }

    public static function tools(): array
    {
        $s = fn (string|array $type, string $d, array $x = []) => ['type' => $type, 'description' => $d] + $x;
        $def = fn (string $d, array $p, array $req, bool $read, callable $run) => ['description' => $d, 'read' => $read, 'run' => $run,
            'input' => ['type' => 'object', 'properties' => (object)$p, 'required' => $req, 'additionalProperties' => false]];
        $id = ['request_id' => $s('string', 'Request UUID')];
        return [
            'list_document_requests' => $def('Documents the client asked for in the portal, with the negotiation of each (offers and counter-offers).', ['project_id' => $s('string', 'Project UUID')], ['project_id'], true,
                fn (Actor $a, array $i) => self::listing($a, $i)),
            'answer_document_request' => $def('Human only: offer an amount and delivery time, accept the counter-offer of the client, or decline with a reason. The client is told by e-mail.', $id + [
                'base_version' => $s('integer', 'Version read before the answer'), 'action' => $s('string', 'Answer', ['enum' => array_keys(self::STEPS['us'])]),
                'amount' => $s(['string', 'number'], 'Amount without VAT'), 'days' => $s(['integer', 'null'], 'Delivery in days after agreement'), 'note' => $s('string', 'Note')], ['request_id', 'base_version', 'action'], false,
                fn (Actor $a, array $i) => self::answer($a, $i)),
            'add_requested_document' => $def('Human only: put an agreed request in the MDL with the next internal number; in a contract priced per document it also becomes an item at the agreed amount.', $id + [
                'discipline' => $s('string', 'Discipline'), 'type' => $s('string', 'Document type, e.g. drawing'), 'doc_code' => $s('string', 'Own code instead of the next number')], ['request_id'], false,
                fn (Actor $a, array $i) => self::add($a, $i)),
        ];
    }
}
