<?php

declare(strict_types=1);
namespace TaskMan;

/** Versioned project instructions. Issue codes have no global semantic meaning. */
final class ProjectStandards
{
    public static function get(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $id = Util::id($in, 'project_id');
        Projects::get($a, $id);
        $current = Settings::get($a->userId, 'standards:'.$id) ?: ['version' => 0, 'data' => []];
        if (isset($in['version'])) {
            $current = Settings::get($a->userId, 'standard:'.$id.':'.(int)$in['version']);
            if (!$current) throw new HttpError(404, 'standard version not found');
        }
        return $current;
    }

    public static function save(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $id = Util::id($in, 'project_id');
        Projects::get($a, $id);
        $a->requireLevel($id, 'manager');
        $data = $in['data'] ?? null;
        if (!is_array($data) || array_is_list($data)) throw new HttpError(422, 'data must be an object');
        if (strlen(json_encode($data)) > 60000) throw new HttpError(422, 'standard is too large');
        if (!in_array($data['language'] ?? '', ['fa','en','bilingual'], true)) throw new HttpError(422, 'language required');
        foreach (['font','fonts','page','qa','identity','templates'] as $section) {
            if (isset($data[$section]) && (!is_array($data[$section]) || ($data[$section] && array_is_list($data[$section])))) throw new HttpError(422, $section.' must be an object');
        }
        // Preserve the existing singular `font` schema; validate configurable output identity.
        if (isset($data['fonts']) && !isset($data['font'])) $data['font'] = $data['fonts'];
        foreach (['fa','en','formula','fallback'] as $key) {
            if (isset($data['font'][$key]) && (!is_string($data['font'][$key]) || !preg_match('/^[\p{L}\p{N} .,_-]{1,100}$/uD', $data['font'][$key]))) {
                throw new HttpError(422, 'invalid font family');
            }
        }
        foreach (['size','heading_size','table_size'] as $key) {
            if (isset($data['font'][$key]) && (!is_numeric($data['font'][$key]) || $data['font'][$key] < 6 || $data['font'][$key] > 72)) throw new HttpError(422, 'font size must be 6–72 pt');
        }
        if (isset($data['page']['margin_mm']) && (!is_numeric($data['page']['margin_mm']) || $data['page']['margin_mm'] < 5 || $data['page']['margin_mm'] > 60)) throw new HttpError(422, 'margin must be 5–60 mm');
        foreach (['required','require_installed_fonts'] as $flag) if (isset($data['qa'][$flag]) && !is_bool($data['qa'][$flag])) throw new HttpError(422, 'qa flags must be boolean');
        if (isset($data['applicable_codes'])) {
            if (!is_array($data['applicable_codes']) || !array_is_list($data['applicable_codes']) || count($data['applicable_codes']) > 100) throw new HttpError(422, 'applicable_codes must be a list');
            foreach ($data['applicable_codes'] as $code) {
                if (!is_array($code) || empty($code['code']) || empty($code['edition'])) throw new HttpError(422, 'technical standards require code and edition');
            }
        }
        $seen = [];
        foreach (($data['issue_stages'] ?? []) as $stage) {
            $key = $stage['id'] ?? '';
            if (!is_string($key) || !preg_match('/^[a-zA-Z0-9_-]{1,40}$/D', $key) || isset($seen[$key])) throw new HttpError(422, 'unique stage id required');
            $seen[$key] = true;
            foreach (['contractor','consultant','client'] as $party) {
                $code = $stage['codes'][$party] ?? null;
                if (!is_string($code) || !preg_match('/^[a-zA-Z0-9_-]{1,16}$/D', $code)) throw new HttpError(422, 'abbreviated code required for each party');
            }
        }
        return Atomic::run($a->userId, function () use ($a, $in, $id, $data) {
            $old = self::get($a, ['project_id' => $id]);
            if (!isset($in['base_version']) || (int)$in['base_version'] !== (int)$old['version']) throw new HttpError(409, 'standard changed; reload before saving');
            $out = ['version' => $old['version'] + 1, 'data' => $data, 'author' => $a->name, 'created_at' => Auth::now()];
            Settings::set($a->userId, 'standard:'.$id.':'.$out['version'], $out);
            Settings::set($a->userId, 'standards:'.$id, $out);
            History::log($a, $id, null, 'standards_updated', 'Project standards v'.$out['version']);
            return $out;
        });
    }

    public static function columns(array $stage): array
    {
        $out = [];
        foreach ($stage['codes'] as $party => $code) $out[$code][] = $party;
        $columns = [];
        foreach ($out as $code => $parties) $columns[] = ['parties' => $parties, 'code' => (string)$code];
        return $columns;
    }
}
