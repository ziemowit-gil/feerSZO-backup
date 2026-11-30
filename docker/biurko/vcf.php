<?php
/**
 * docker/biurko/vcf.php?id=N — wizytówka osoby ze struktury jako plik vCard 3.0 (jak „.vcf” w SkOs AGH).
 * Tylko dla zalogowanych w biurku; dane z szo_structure() (telefon tylko przy zgodzie osoby, jak w katalogu SZO).
 */
require __DIR__ . '/lib.php';
$me = me();
if (!$me) { http_response_code(403); exit; }
[$org] = szo_structure($me);
$id = (int)($_GET['id'] ?? 0);
$p = $org['people'][(string)$id] ?? null;
if (!$p) { http_response_code(404); exit; }
$esc = fn(string $s) => str_replace(["\\", "\n", ',', ';'], ['\\\\', '\\n', '\\,', '\;'], $s);
$ln = trim((string)$p['last_name']); $fn = trim((string)$p['first_name']);
if ($ln === '') { $w = preg_split('/\s+/u', trim(preg_replace('/\s*[|(].*$/u', '', (string)$p['name']))) ?: []; $ln = (string)array_pop($w); $fn = implode(' ', $w); }
$lines = ['BEGIN:VCARD', 'VERSION:3.0', 'N:' . $esc($ln) . ';' . $esc($fn) . ';;;', 'FN:' . $esc(trim($fn . ' ' . $ln)),
          'ORG:Fundacja FEER' . ($p['unit'] !== '' ? ';' . $esc($p['unit']) : '')];
if ($p['position'] !== '') $lines[] = 'TITLE:' . $esc($p['position']);
if ($p['email'] !== '') $lines[] = 'EMAIL;TYPE=INTERNET,WORK:' . $esc($p['email']);
if ($p['phone'] !== '') $lines[] = 'TEL;TYPE=WORK,VOICE:' . $esc($p['phone']);
$lines[] = 'URL:' . $esc((string)$p['profile_url']);
$lines[] = 'END:VCARD';
$slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $fn . ' ' . $ln) ?: 'wizytowka')), '-') ?: 'wizytowka';
header('Content-Type: text/vcard; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $slug . '.vcf"');
header('Cache-Control: private, no-store');
echo implode("\r\n", $lines), "\r\n";
