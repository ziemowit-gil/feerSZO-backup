<?php
/**
 * includes/crm_dupes.php — ostrzeżenie o duplikatach w chwili wpisywania kontaktu.
 *
 * Scalanie (crm/contact/merge.php) i janitor sprzątają duplikaty PO fakcie.
 * Tu sprawdzamy dane, zanim kartoteka powstanie: formularz pyta API przy każdym
 * istotnym polu, a osoba wpisująca widzi „taki kontakt już jest” z linkiem
 * do kartoteki. Zapis nie jest blokowany — czasem dwie kartoteki są celowe
 * (np. ten sam e-mail biura dla dwóch podmiotów).
 *
 * Reguły (od najpewniejszej):
 *   pesel   — ten sam PESEL (przez field_crypto, bo kolumna jest szyfrowana),
 *   nip/krs — te same cyfry,
 *   email   — ten sam adres bez względu na wielkość liter,
 *   telefon — te same ostatnie 9 cyfr,
 *   nazwa   — ta sama nazwa / imię i nazwisko (także w odwrotnej kolejności).
 */

require_once __DIR__ . '/db.php';

/** Etykiety reguł do komunikatu. */
function crm_dupe_rule_labels(): array
{
    return [
        'pesel'   => 'ten sam PESEL',
        'nip'     => 'ten sam NIP',
        'krs'     => 'ten sam KRS',
        'email'   => 'ten sam e-mail',
        'telefon' => 'ten sam telefon',
        'nazwa'   => 'ta sama nazwa',
    ];
}

/** Nazwa do porównania: małe litery, pojedyncze spacje, bez znaków interpunkcyjnych. */
function crm_dupe_norm_name(string $s): string
{
    $s = mb_strtolower(trim($s), 'UTF-8');
    $s = preg_replace('/[^\p{L}\p{N} ]+/u', ' ', $s) ?? $s;
    return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
}

/**
 * Znajdź kartoteki podobne do wpisywanych danych.
 *
 * @param array $in  klucze: imie_nazwisko | imie+nazwisko, email, telefon, nip, krs, pesel
 * @param int   $exclude_id  kartoteka edytowana (pomijana)
 * @return array<int, array{id:int,name:string,type:string,email:?string,telefon:?string,organizacja:?string,reasons:string[]}>
 */
function crm_find_duplicates(array $in, int $exclude_id = 0, int $limit = 5): array
{
    $found = [];   // id => [row, reasons[]]
    $add = static function (array $rows, string $rule) use (&$found, $exclude_id) {
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            if ($id === $exclude_id) continue;
            if (!isset($found[$id])) $found[$id] = ['row' => $r, 'reasons' => []];
            if (!in_array($rule, $found[$id]['reasons'], true)) $found[$id]['reasons'][] = $rule;
        }
    };
    $cols = "id, type, imie_nazwisko, email, telefon, organizacja";
    $base = "FROM crm_contacts WHERE crm_active=1 AND ";

    $pesel = preg_replace('/\D/', '', (string)($in['pesel'] ?? '')) ?? '';
    if (strlen($pesel) === 11 && function_exists('fcMatchPesel')) {
        try {
            [$sql, $p] = fcMatchPesel('crm_contacts', 'pesel', $pesel);
            $add(db_all("SELECT {$cols} {$base} {$sql} LIMIT 5", $p), 'pesel');
        } catch (\Throwable $e) { error_log('[crm_dupes] pesel: ' . $e->getMessage()); }
    }

    $nip = preg_replace('/\D/', '', (string)($in['nip'] ?? '')) ?? '';
    if (strlen($nip) === 10) {
        $add(db_all("SELECT {$cols} {$base} REPLACE(REPLACE(nip,'-',''),' ','') = ? LIMIT 5", [$nip]), 'nip');
    }

    // KRS bywa zapisany z zerami wiodącymi i bez — porównujemy cyfry bez zer na początku
    $krs = ltrim(preg_replace('/\D/', '', (string)($in['krs'] ?? '')) ?? '', '0');
    if (strlen($krs) >= 3) {
        $rows = db_all("SELECT {$cols}, krs {$base} krs IS NOT NULL AND krs LIKE ? LIMIT 50", ['%' . $krs]);
        $add(array_filter($rows, static fn($r) => ltrim(preg_replace('/\D/', '', (string)$r['krs']) ?? '', '0') === $krs), 'krs');
    }

    $email = mb_strtolower(trim((string)($in['email'] ?? '')), 'UTF-8');
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $add(db_all("SELECT {$cols} {$base} LOWER(TRIM(email)) = ? LIMIT 5", [$email]), 'email');
    }

    $tel = preg_replace('/\D/', '', (string)($in['telefon'] ?? '')) ?? '';
    if (strlen($tel) >= 9) {
        $tail = substr($tel, -9);
        $expr = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(telefon,' ',''),'-',''),'+',''),'(',''),')','')";
        $add(db_all("SELECT {$cols} {$base} telefon IS NOT NULL AND {$expr} LIKE ? LIMIT 5", ['%' . $tail]), 'telefon');
    }

    $name = trim((string)($in['imie_nazwisko'] ?? ''));
    if ($name === '') $name = trim(($in['imie'] ?? '') . ' ' . ($in['nazwisko'] ?? ''));
    $norm = crm_dupe_norm_name($name);
    if (mb_strlen($norm, 'UTF-8') >= 4) {
        $parts    = explode(' ', $norm);
        $variants = [$norm];
        if (count($parts) === 2) $variants[] = $parts[1] . ' ' . $parts[0];
        // Wstępny filtr w SQL po najdłuższym słowie, dokładne porównanie w PHP
        // (LOWER w SQLite nie zna polskich wielkich liter).
        // Bez pierwszej litery: to ona bywa wielka, a „Ł” ≠ „ł” dla LIKE.
        usort($parts, static fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $needle = mb_strlen($parts[0]) > 3 ? mb_substr($parts[0], 1) : $parts[0];
        $rows = db_all("SELECT {$cols} {$base} imie_nazwisko LIKE ? LIMIT 200", ['%' . $needle . '%']);
        $add(array_filter($rows, static fn($r) => in_array(crm_dupe_norm_name((string)$r['imie_nazwisko']), $variants, true)), 'nazwa');
    }

    // Kolejność: więcej powodów i pewniejsze reguły wyżej
    $weight = array_flip(array_keys(crm_dupe_rule_labels()));
    uasort($found, static function ($a, $b) use ($weight) {
        $c = count($b['reasons']) <=> count($a['reasons']);
        if ($c) return $c;
        return min(array_map(fn($r) => $weight[$r], $a['reasons'])) <=> min(array_map(fn($r) => $weight[$r], $b['reasons']));
    });

    $out = [];
    foreach ($found as $id => $f) {
        $r = $f['row'];
        // Kartoteka poza grupami użytkownika: mówimy, że istnieje, ale bez danych
        if (function_exists('crm_can_access_contact') && !crm_can_access_contact($id)) {
            $out[] = ['id' => 0, 'name' => '', 'type' => '', 'email' => null, 'telefon' => null,
                      'organizacja' => null, 'reasons' => $f['reasons'], 'restricted' => true];
            if (count($out) >= $limit) break;
            continue;
        }
        $out[] = [
            'id'          => $id,
            'name'        => (string)$r['imie_nazwisko'],
            'type'        => (string)$r['type'],
            'email'       => $r['email'] ?: null,
            'telefon'     => $r['telefon'] ?: null,
            'organizacja' => $r['organizacja'] ?: null,
            'reasons'     => $f['reasons'],
        ];
        if (count($out) >= $limit) break;
    }
    return $out;
}
