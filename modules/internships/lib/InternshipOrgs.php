<?php
declare(strict_types=1);

/**
 * Uczelnie / szkoły / urzędy pracy dla praktyk = słownik `szkoly_uczelnie` w Słowniku Centralnym (seed
 * modules/dictionary/lib/seeds/szkolyUczelnie.json, zakładany przy pierwszym użyciu). Grupy: uczelnie, szkoly, urzedy_pracy.
 * Wpis ↔ kontakt CRM typu 'organizacja' przez atrybut crm_contact_id (uzupełniany przy pierwszym użyciu).
 * Brak słownika / błąd → działa jak dawniej (wolny tekst, kontakt CRM szukany po nazwie).
 */
final class InternshipOrgs
{
    public const DICT = 'szkoly_uczelnie';
    public const GROUP_BY_TYPE = ['praktyka_studencka' => 'uczelnie', 'praktyka_szkolna' => 'szkoly', 'staz_pup' => 'urzedy_pracy'];
    public const GROUP_LABELS = ['uczelnie' => 'Uczelnie', 'szkoly' => 'Szkoły', 'urzedy_pracy' => 'Urzędy pracy'];

    public static function ensure(): bool
    {
        static $ok = null;
        if ($ok !== null) return $ok;
        try {
            require_once dirname(__DIR__, 3) . '/modules/dictionary/lib/dictionaryApi.php';
            if (!dictService()->exists(self::DICT)) {
                $res = dictTransfer()->import((string)file_get_contents(dirname(__DIR__, 3) . '/modules/dictionary/lib/seeds/szkolyUczelnie.json'), 'json');
                foreach ($res as $r) if ($r['errors']) throw new RuntimeException(implode('; ', $r['errors']));
            }
            return $ok = true;
        } catch (\Throwable $e) {
            error_log('internships orgs: ' . $e->getMessage());
            return $ok = false;
        }
    }

    /** @return list<array{code:string,name:string,group:string,group_label:string,city:string}> aktywne wpisy (bez grup), opcjonalnie dla rodzaju praktyki. */
    public static function options(?string $type = null): array
    {
        if (!self::ensure()) return [];
        $group = $type !== null ? (self::GROUP_BY_TYPE[$type] ?? null) : null;
        $out = [];
        foreach (dictItems(self::DICT) as $it) {
            if ($it['has_children'] || !empty($it['attributes']['grupa'])) continue;
            $g = (string)($it['parent'] ?? '');
            if ($group !== null && $g !== $group) continue;
            $out[] = ['code' => $it['code'], 'name' => $it['label'], 'group' => $g, 'group_label' => self::GROUP_LABELS[$g] ?? 'Inne', 'city' => (string)($it['attributes']['miasto'] ?? '')];
        }
        usort($out, fn($a, $b) => [$a['group'], $a['name']] <=> [$b['group'], $b['name']]);
        return $out;
    }

    /**
     * Id kontaktu CRM dla nazwy. Wpis słownika z crm_contact_id → ten kontakt; w przeciwnym razie kontakt szukany po nazwie
     * albo zakładany, a jego id zapisywane we wpisie. $addToDict: nieznaną nazwę dopisz do słownika (panel SZO, nie formularz WWW).
     */
    public static function resolve(string $name, ?string $type = null, bool $addToDict = false): int
    {
        $name = trim($name);
        $entry = self::ensure() ? self::findEntry($name) : null;
        $cid = (int)($entry?->attributes['crm_contact_id'] ?? 0);
        if ($cid && db_one("SELECT id FROM crm_contacts WHERE id = ? AND crm_active = 1", [$cid])) return $cid;

        $label = $entry?->label ?? $name;
        $row = db_one("SELECT id FROM crm_contacts WHERE crm_active = 1 AND type = 'organizacja' AND lower(imie_nazwisko) = lower(?) ORDER BY id LIMIT 1", [$label]);
        $cid = $row ? (int)$row['id'] : CrmManager::createContact(['type' => 'organizacja', 'status' => 'prospect', 'imie_nazwisko' => $label, 'source' => 'webform:praktyki']);

        try {
            if ($entry) {
                self::saveEntry($entry, $entry->parentCode(), ['crm_contact_id' => $cid] + $entry->attributes);
            } elseif ($addToDict && self::ensure()) {
                $group = self::GROUP_BY_TYPE[$type ?? ''] ?? null;
                $code = self::code($label);
                dictService()->createEntry(self::DICT, EntryInput::fromArray([
                    'code' => $code, 'label' => $label, 'parent_code' => $group, 'sort_order' => 100, 'is_active' => true,
                    'attributes' => array_filter(['typ' => ['uczelnie' => 'uczelnia', 'szkoly' => 'szkoła', 'urzedy_pracy' => 'urząd pracy'][$group] ?? null, 'crm_contact_id' => $cid]),
                ]));
            }
        } catch (\Throwable $e) {
            error_log('internships orgs dict: ' . $e->getMessage());
        }
        return $cid;
    }

    private static function findEntry(string $name): ?object
    {
        if ($name === '') return null;
        $key = mb_strtolower($name);
        $d = dictService()->dictionary(self::DICT);
        $all = dictService()->entries($d);
        $byId = [];
        foreach ($all as $e) $byId[$e->id] = $e;
        foreach ($all as $e) {
            if (!$e->isActive || mb_strtolower($e->label) !== $key || !empty($e->attributes['grupa'])) continue;
            $parent = $e->parentId ? ($byId[$e->parentId]->code ?? null) : null;
            return new class($e, $parent) {
                public function __construct(private object $e, private ?string $p) {}
                public function __get($k) { return $this->e->$k; }
                public function parentCode(): ?string { return $this->p; }
            };
        }
        return null;
    }

    private static function saveEntry(object $e, ?string $parent, array $attrs): void
    {
        if (($e->attributes['crm_contact_id'] ?? null) === $attrs['crm_contact_id']) return;
        dictService()->updateEntry(self::DICT, $e->id, EntryInput::fromArray([
            'code' => $e->code, 'label' => $e->label, 'description' => $e->description, 'attributes' => $attrs, 'sort_order' => $e->sortOrder,
            'is_active' => $e->isActive, 'valid_from' => $e->validFrom, 'valid_to' => $e->validTo, 'parent_code' => $parent,
            'labels' => $e->labels, 'version' => $e->version,
        ]));
    }

    private static function code(string $label): string
    {
        $t = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtolower($label)) ?: 'org';
        $t = trim(preg_replace('/[^a-z0-9]+/', '_', $t), '_');
        $base = substr($t !== '' ? $t : 'org', 0, 50);
        $code = $base;
        for ($n = 2; dictLabel(self::DICT, $code) !== null; $n++) $code = $base . '_' . $n;
        return $code;
    }
}
