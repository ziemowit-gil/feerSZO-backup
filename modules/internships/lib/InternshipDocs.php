<?php
/**
 * modules/internships/lib/InternshipDocs.php — dokumenty praktyki przez Generator dokumentów (EODoK/EZD).
 *
 * Przepływ: wzór wbudowany (modules/doc_generator/templates/praktyka*.php) → wartości z rekordu praktyki → gen_documents
 * (status „gotowy”) → numer i kod DocRegistry 'gen_doc' (QR + kod kreskowy w stopce) → DOCX w uploads/internships/{id}/
 * z SHA-256 → wiersz internship_documents. Opcjonalnie dołączenie pliku do koszulki EZD (ezd_attach_path).
 * Zaświadczenie bierze godziny z przeliczenia zatwierdzonych wpisów dziennika (InternshipService::recalcHours).
 */
declare(strict_types=1);

require_once __DIR__ . '/InternshipService.php';
require_once dirname(__DIR__, 2) . '/doc_generator/logic/docGenStore.php';
require_once dirname(__DIR__, 2) . '/doc_registry/lib/DocRegistry.php';

final class InternshipDocs
{
    /** Wartości pól wzoru z rekordu praktyki (opiekun może je potem zmienić w Generatorze). */
    public static function values(array $i, string $kind): array
    {
        $fmt = static fn(?string $d): string => $d ? date('d.m.Y', strtotime($d)) : '';
        $hours = $kind === 'zaswiadczenie' || $kind === 'opinia' ? InternshipService::recalcHours((int)$i['id']) : (float)$i['required_hours'];
        $tasks = array_filter(array_column(InternshipService::tasks((int)$i['id']), 'title'));
        return [
            'imie_nazwisko' => (string)$i['person_name'],
            'organizacja' => (string)($i['organization_name'] ?? ''),
            'rodzaj' => mb_strtolower(INTERNSHIP_TYPES[$i['type']] ?? $i['type']),
            'kierunek' => (string)($i['field_of_study'] ?? ''),
            'data_od' => $fmt($i['start_date']), 'data_do' => $fmt($i['end_date']),
            'godziny' => rtrim(rtrim(number_format($hours, 2, ',', ''), '0'), ','),
            'godziny_wymagane' => $i['required_hours'] > 0 ? rtrim(rtrim(number_format((float)$i['required_hours'], 2, ',', ''), '0'), ',') : '',
            'tryb' => INTERNSHIP_WORK_MODES[$i['work_mode']] ?? '',
            'opiekun' => (string)($i['supervisor_name'] ?? ''),
            'prowadzacy' => (string)($i['supervisor_name'] ?? ''),
            'projekt' => (string)($i['project_name'] ?? ''),
            'numer' => (string)($i['agreement_number'] ?? ''),
            'zakres' => $tasks ? '– ' . implode("\n– ", array_slice($tasks, 0, 15)) : '',
            'zadania' => $tasks ? implode('; ', array_slice($tasks, 0, 15)) : '',
        ];
    }

    /** @return int id internship_documents */
    public static function generate(int $internshipId, string $kind, int $uid, string $uname, bool $share = false, int $ezdSprawaId = 0): int
    {
        $i = InternshipService::find($internshipId);
        if (!$i) throw new RuntimeException('Nie ma takiej praktyki.');
        if (!isset(INTERNSHIP_DOC_KINDS[$kind])) throw new InternshipValidationException(['kind' => 'Nieznany rodzaj dokumentu.']);
        if ($kind === 'zaswiadczenie' && !in_array($i['status'], ['w_trakcie', 'zakonczone'], true)) {
            throw new InternshipValidationException(['kind' => 'Zaświadczenie można wystawić dla praktyki w trakcie albo zakończonej.']);
        }
        DocGenStore::migrate();
        $tplRow = db_one("SELECT id FROM gen_templates WHERE slug = ? AND is_active = 1", [INTERNSHIP_DOC_KINDS[$kind][1]]);
        $tpl = $tplRow ? DocGenStore::template((int)$tplRow['id']) : null;
        if (!$tpl) throw new RuntimeException('Brak aktywnego wzoru „' . INTERNSHIP_DOC_KINDS[$kind][1] . '” w Generatorze dokumentów.');

        $values = self::values($i, $kind);
        foreach ($tpl['fields_def'] as $f) {
            $k = (string)$f['key'];
            if (!isset($values[$k]) || $values[$k] === '') $values[$k] = DocGenStore::defaultValue($f);
        }
        $title = INTERNSHIP_DOC_KINDS[$kind][0] . ' — ' . $i['person_name'];
        $genId = DocGenStore::saveDocument(0, (int)$tpl['id'], $title, $values, 'gotowy', $uid, $uname);
        $reg = DocRegistry::assign('gen_doc', $genId);
        $built = DocGenStore::build($tpl, $values);
        $bytes = DocGenEngine::docx($built['blocks'], $title, DocRegistry::footerCodes('gen_doc', $genId));

        $name = sprintf('%s_%d_%s.docx', $kind, $internshipId, date('Ymd_His'));
        $path = internshipsUploadDir($internshipId) . $name;
        if (file_put_contents($path, $bytes, LOCK_EX) === false) throw new RuntimeException('Nie udało się zapisać pliku dokumentu.');
        $docId = db_insert('internship_documents', [
            'internship_id' => $internshipId, 'kind' => $kind, 'gen_document_id' => $genId, 'title' => $title,
            'file_path' => $internshipId . '/' . $name, 'sha256' => hash_file('sha256', $path), 'registry_code' => $reg['code'] ?? null,
            'signature_status' => 'do_podpisu', 'shared' => $share ? 1 : 0, 'created_by' => $uid,
            'ezd_sprawa_id' => $ezdSprawaId ?: null,
        ]);
        if ($ezdSprawaId > 0) {
            try {
                require_once dirname(__DIR__, 3) . '/includes/ezd.php';
                ezd_attach_path($path, $name, $ezdSprawaId, null, $uid);
            } catch (\Throwable $e) {
                error_log('internships → EZD: ' . $e->getMessage());
            }
        }
        InternshipService::event($internshipId, 'dokument', $title . ($reg ? ' (' . $reg['code'] . ')' : ''), $uid);
        audit_log('internships.document', ['internship_id' => $internshipId, 'document_id' => $docId, 'kind' => $kind]);
        return $docId;
    }

    public static function absolutePath(array $doc): ?string
    {
        $p = internshipsUploadDir() . ltrim((string)$doc['file_path'], '/');
        $real = realpath($p);
        $base = realpath(internshipsUploadDir());
        return $real && $base && str_starts_with($real, $base . DIRECTORY_SEPARATOR) && is_file($real) ? $real : null;
    }

    /** Wysyła plik (po sprawdzeniu SHA-256 — plik zmieniony poza systemem nie zostanie wydany). */
    public static function stream(array $doc): never
    {
        $path = self::absolutePath($doc);
        if (!$path) { http_response_code(404); exit; }
        if ($doc['sha256'] && !hash_equals((string)$doc['sha256'], (string)hash_file('sha256', $path))) {
            error_log('internships: niezgodna suma SHA-256 dokumentu #' . $doc['id']);
            http_response_code(409); exit;
        }
        while (ob_get_level() > 0) ob_end_clean();
        $fn = trim(preg_replace('/[^A-Za-z0-9]+/', '_', (string)(iconv('UTF-8', 'ASCII//TRANSLIT', (string)$doc['title']) ?: 'dokument')), '_') ?: 'dokument';
        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header('Content-Disposition: attachment; filename="' . $fn . '.docx"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        header('Digest: sha-256=' . base64_encode((string)hash_file('sha256', $path, true)));
        readfile($path);
        exit;
    }
}
