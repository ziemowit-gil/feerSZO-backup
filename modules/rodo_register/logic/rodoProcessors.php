<?php
/** Podmioty przetwarzające: ważność umowy powierzenia (alert 30 dni przed końcem) i transfer poza EOG (rozdz. V RODO). */

const RODO_DPA_ALERT_DAYS = 30;
const RODO_TRANSFER_MECH = [
    ''      => '— nie dotyczy —',
    'dpf'   => 'decyzja o adekwatności (np. EU-US Data Privacy Framework)',
    'scc'   => 'standardowe klauzule umowne (SCC)',
    'bcr'   => 'wiążące reguły korporacyjne (BCR)',
    'art49' => 'wyjątek z art. 49 (np. wyraźna zgoda)',
    'inne'  => 'inne — opisz w podstawie',
];

function rodoProcessorsMigrate(PDO $db): void {
    $have = array_column($db->query("PRAGMA table_info(rodo_processors)")->fetchAll(), 'name');
    foreach (['umowa_do' => 'TEXT', 'poza_eog' => 'INTEGER NOT NULL DEFAULT 0', 'transfer_mech' => "TEXT NOT NULL DEFAULT ''"] as $c => $t) {
        if (!in_array($c, $have, true)) $db->exec("ALTER TABLE rodo_processors ADD COLUMN $c $t");
    }
}

/** Jednorazowo (po seedzie): oznacz transfer poza EOG tam, gdzie kraj wskazuje wyłącznie państwo trzecie. */
function rodoProcessorsInitEog(): void {
    if (db_one("SELECT 1 FROM settings WHERE key_ = 'rodo_poza_eog_init'")) return;
    db_exec("UPDATE rodo_processors SET poza_eog = 1 WHERE kraj <> '' AND kraj NOT LIKE '%EOG%' AND kraj NOT LIKE '%PL%' AND kraj NOT LIKE '%UE%' AND kraj NOT LIKE '%EU%'");
    db_exec("INSERT OR REPLACE INTO settings (key_, value) VALUES ('rodo_poza_eog_init', '1')");
}

/** Stan umowy: [klucz, etykieta, klasa]. */
function rodoDpaState(array $p): array {
    if (($p['umowa_status'] ?? '') === 'nie_dotyczy') return ['nd', 'nie dotyczy', 'text-bg-light border'];
    if (($p['umowa_status'] ?? '') !== 'podpisana') return ['brak', 'brak umowy', 'text-bg-warning'];
    $do = (string)($p['umowa_do'] ?? '');
    if ($do === '') return ['bezterminowa', 'bezterminowa', 'text-bg-success'];
    $dni = (int)floor((strtotime($do) - strtotime(date('Y-m-d'))) / 86400);
    if ($dni < 0) return ['wygasla', 'wygasła ' . $do, 'text-bg-danger'];
    if ($dni <= RODO_DPA_ALERT_DAYS) return ['wygasa', 'wygasa za ' . $dni . ' dni', 'text-bg-warning'];
    return ['wazna', 'ważna do ' . $do, 'text-bg-success'];
}

/** Podmioty wymagające uwagi: umowa wygasa w 30 dni / wygasła, transfer poza EOG bez mechanizmu. */
function rodoProcessorAlerts(): array {
    $out = [];
    foreach (db_all("SELECT * FROM rodo_processors ORDER BY nazwa") as $p) {
        $st = rodoDpaState($p);
        if (in_array($st[0], ['wygasa', 'wygasla'], true)) $out[] = ['p' => $p, 'msg' => 'Umowa powierzenia: ' . $st[1]];
        if (!empty($p['poza_eog']) && ($p['transfer_mech'] ?? '') === '' && trim((string)$p['transfer_podstawa']) === '') $out[] = ['p' => $p, 'msg' => 'Transfer poza EOG bez wskazanej podstawy'];
    }
    return $out;
}
