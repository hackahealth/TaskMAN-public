<?php

declare(strict_types=1);
namespace TaskMan;

/** One workspace identity for a PF/PR offer and its single canonical document, including legacy file codes. */
final class NumberedDocuments
{
    public static function tables(): array
    {
        return ["CREATE TABLE IF NOT EXISTS numbered_documents (
            id CHAR(36) PRIMARY KEY, user_id INT NOT NULL, project_id CHAR(36) NOT NULL,
            number VARCHAR(128) NOT NULL, proposal_id CHAR(36) NULL, file_id CHAR(36) NULL,
            created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
            UNIQUE KEY numbered_identity(user_id,number), INDEX(project_id), INDEX(file_id), INDEX(proposal_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"];
    }

    public static function normalize(string $code): string
    {
        return strtoupper(preg_replace('/\s+/u','',Search::normalize($code)) ?? $code);
    }
    public static function managed(string $code): bool
    {
        return (bool)preg_match('/^TAPIK-(PF|PR)-.+$/D',self::normalize($code));
    }
    private static function row(Actor $a,string $code): array|false
    {
        $q=Db::pdo()->prepare('SELECT * FROM numbered_documents WHERE user_id=? AND number=? FOR UPDATE');
        $q->execute([$a->userId,$code]); return $q->fetch();
    }
    private static function files(Actor $a,string $code,array $except=[]): array
    {
        // Legacy codes are normalized exactly as Documents::code, independent of actor project grants.
        // A generic collision message below never reveals another project's path or identity.
        $q=Db::pdo()->prepare("SELECT id FROM files WHERE user_id=? AND deleted=0 AND UPPER(REPLACE(REPLACE(REPLACE(doc_code,' ',''),CHAR(9),''),CHAR(10),''))=?");
        $q->execute([$a->userId,$code]);
        return array_values(array_diff($q->fetchAll(\PDO::FETCH_COLUMN),$except));
    }
    public static function available(Actor $a,string $code): bool
    {
        $code=self::normalize($code);
        if (self::row($a,$code) || self::files($a,$code)) return false;
        $q=Db::pdo()->prepare('SELECT 1 FROM proposals WHERE user_id=? AND number=?'); $q->execute([$a->userId,$code]);
        return !$q->fetchColumn();
    }
    public static function proposal(Actor $a,string $pid,string $id,string $code): void
    {
        $code=self::normalize($code);
        if (!self::available($a,$code)) throw new HttpError(409,'proposal number is already reserved in this workspace');
        $now=Auth::now();
        Db::pdo()->prepare('INSERT INTO numbered_documents (id,user_id,project_id,number,proposal_id,created_at,updated_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([Sync::uuid(),$a->userId,$pid,$code,$id,$now,$now]);
    }
    public static function file(Actor $a,array $file,string $code,?string $proposalId=null,?string $mergedId=null): void
    {
        $code=self::normalize($code);
        if (!self::managed($code) && !ProposalHub::ownPrefix($a->userId,$code)) {
            if ($proposalId) throw new HttpError(422,'a proposal link must use its PF/PR number');
            return;
        }
        $a->require('write'); Policy::module($a,'documents'); $a->requireLevel($file['project_id'],'editor');
        $row=self::row($a,$code); $proposal=null;
        if (!$proposalId && $row && $row['proposal_id'] && in_array($row['file_id'],array_filter([$file['id'],$mergedId]),true)) $proposalId=$row['proposal_id'];
        if ($proposalId) {
            $q=Db::pdo()->prepare('SELECT * FROM proposals WHERE user_id=? AND id=?'); $q->execute([$a->userId,$proposalId]); $proposal=$q->fetch();
            if (!$proposal) throw new HttpError(404,'proposal not found');
            Projects::get($a,$proposal['project_id']);
            if (self::normalize($proposal['number'])!==$code || !in_array($file['project_id'],[$proposal['project_id'],$proposal['converted_project_id']],true)) throw new HttpError(422,'file must use its linked proposal number and project');
        }
        $except=[$file['id']]; if ($mergedId) $except[]=$mergedId;
        if (self::files($a,$code,$except)) throw new HttpError(409,'PF/PR number is already assigned to another document in this workspace');
        $q=Db::pdo()->prepare('SELECT id FROM proposals WHERE user_id=? AND number=?'); $q->execute([$a->userId,$code]); $numberOwner=$q->fetchColumn();
        if ($numberOwner && $numberOwner!==$proposalId && (!$row || !in_array($row['file_id'],$except,true))) throw new HttpError(409,'number belongs to a proposal; link its proposal_id explicitly');
        if ($row) {
            if ($row['file_id'] && !in_array($row['file_id'],$except,true)) throw new HttpError(409,'PF/PR number is already assigned to another document in this workspace');
            if ($row['proposal_id'] && $proposalId && $row['proposal_id']!==$proposalId) throw new HttpError(409,'number belongs to a different proposal');
            if ($row['proposal_id'] && !$proposalId && !$row['file_id']) throw new HttpError(409,'number belongs to a proposal; link its proposal_id explicitly');
            Db::pdo()->prepare('UPDATE numbered_documents SET file_id=?,proposal_id=COALESCE(?,proposal_id),updated_at=? WHERE id=?')
                ->execute([$file['id'],$proposalId,Auth::now(),$row['id']]);
        } else {
            $now=Auth::now();
            Db::pdo()->prepare('INSERT INTO numbered_documents (id,user_id,project_id,number,proposal_id,file_id,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([Sync::uuid(),$a->userId,$proposal['project_id'] ?? $file['project_id'],$code,$proposalId,$file['id'],$now,$now]);
        }
    }
}
