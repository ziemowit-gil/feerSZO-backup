<?php
/**
 * modules/ti_room_srs/lib/RoomFormDocx.php — wypełnia wzór „FORMULARZ REZERWACJI SALI” (Centrum Obywatelskie, Reymonta 20).
 *
 * Wzór (lib/templates/formularzRezerwacjiSali.docx) jest oryginałem operatora — układ dokumentu zostaje nietknięty:
 * dopisujemy tylko tekst w puste komórki wartości (z formatowaniem akapitu komórki) i zamieniamy pola ⬜ na ☒
 * przy wybranych opcjach. Nagłówek, stopka, czcionki i klauzula RODO idą bez zmian.
 *
 * Wiersze tabeli rozpoznajemy po etykiecie w pierwszej komórce; „Telefon”/„E-mail” występują dwa razy —
 * przed wierszem „Dane osoby odpowiedzialnej…” dotyczą podmiotu, po nim osoby odpowiedzialnej.
 */
final class RoomFormDocx
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const BOX_EMPTY = "\u{2B1C}";
    private const BOX_CHECKED = "\u{2612}";

    public static function templatePath(): string
    {
        return __DIR__ . '/templates/formularzRezerwacjiSali.docx';
    }

    /**
     * $d: room (1W040|1W014|1W038), terms (string[] — linie), orgName, orgAddress, orgPhone, orgEmail,
     * purpose (coworking|wydarzenie), topic, participants, minors (tak|nie), statement (tak|nie|nie_dotyczy),
     * firstName, lastName, address, pesel, phone, email, equipment. Puste wartości zostawiają komórkę pustą.
     * Zwraca zawartość pliku DOCX.
     */
    public static function render(array $d): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'trs');
        copy(self::templatePath(), $tmp);
        $zip = new ZipArchive();
        if ($zip->open($tmp) !== true) throw new RuntimeException('Nie można otworzyć wzoru formularza.');
        $xml = $zip->getFromName('word/document.xml');
        $xml = self::fillXml($xml, $d);
        self::addOperatorCopy($zip, $xml);
        self::addFooterCodes($zip, $d['_codes'] ?? null);
        $zip->close();
        $out = (string)file_get_contents($tmp);
        @unlink($tmp);
        return $out;
    }

    /**
     * Dwa egzemplarze w jednym dokumencie, każdy we własnej sekcji (od nowej strony, numeracja od 1):
     *   1) dla Fundacji — nagłówek wzoru ze znakiem wodnym „Dla Fundacji” (header2.xml) i stopka z kodami EZD (footer1.xml),
     *   2) dla operatora — oryginalny nagłówek (header1.xml) i stopka bez kodów (footer2.xml = kopia footer1 sprzed kodów).
     * Druga kopia treści bez w14:paraId/textId i zakładek (unikalne identyfikatory w dokumencie).
     */
    private static function addOperatorCopy(ZipArchive $zip, string $xml): void
    {
        if (!preg_match('~<w:body>(.*)(<w:sectPr\b.*?</w:sectPr>)\s*</w:body>~s', $xml, $m)) {
            $zip->addFromString('word/document.xml', $xml);
            return;
        }
        [$all, $content, $sect] = $m;
        $hdrId = preg_match('~<w:headerReference w:type="default" r:id="([^"]+)"~', $sect, $h) ? $h[1] : '';
        $ftrId = preg_match('~<w:footerReference w:type="default" r:id="([^"]+)"~', $sect, $f) ? $f[1] : '';
        $rels = (string)$zip->getFromName('word/_rels/document.xml.rels');
        $target = fn(string $id) => preg_match('~Id="' . preg_quote($id, '~') . '"[^>]*Target="([^"]+)"~', $rels, $t) ? $t[1] : '';
        $hdrFile = $hdrId ? $target($hdrId) : '';
        $ftrFile = $ftrId ? $target($ftrId) : '';
        $types = (string)$zip->getFromName('[Content_Types].xml');
        $relAdd = $typeAdd = '';

        $feerHdrId = 'rIdTrsWmHdr';
        $hdrXml = $hdrFile ? (string)$zip->getFromName('word/' . $hdrFile) : '';
        $wm = '<w:p><w:pPr><w:pStyle w:val="Header"/></w:pPr><w:r><w:rPr><w:noProof/></w:rPr><w:pict>'
            . '<v:shapetype id="_x0000_t136" coordsize="21600,21600" o:spt="136" adj="10800" path="m@7,l@8,m@5,21600l@6,21600e"><v:formulas>'
            . '<v:f eqn="sum #0 0 10800"/><v:f eqn="prod #0 2 1"/><v:f eqn="sum 21600 0 @1"/><v:f eqn="sum 0 0 @2"/><v:f eqn="sum 21600 0 @3"/>'
            . '<v:f eqn="if @0 @3 0"/><v:f eqn="if @0 21600 @1"/><v:f eqn="if @0 0 @2"/><v:f eqn="if @0 @4 21600"/><v:f eqn="mid @5 @6"/>'
            . '<v:f eqn="mid @8 @5"/><v:f eqn="mid @7 @8"/><v:f eqn="mid @6 @7"/><v:f eqn="sum @6 0 @5"/></v:formulas>'
            . '<v:path textpathok="t" o:connecttype="custom" o:connectlocs="@9,0;@10,10800;@11,21600;@12,10800" o:connectangles="270,180,90,0"/>'
            . '<v:textpath on="t" fitshape="t"/><o:lock v:ext="edit" text="t" shapetype="t"/></v:shapetype>'
            . '<v:shape id="TrsWaterMark" o:spid="_x0000_s4097" type="#_x0000_t136" style="position:absolute;margin-left:0;margin-top:0;width:440pt;height:110pt;'
            . 'rotation:315;z-index:-251654144;mso-position-horizontal:center;mso-position-horizontal-relative:margin;mso-position-vertical:center;'
            . 'mso-position-vertical-relative:margin" o:allowincell="f" fillcolor="#bfbfbf" stroked="f"><v:fill opacity=".45"/>'
            . '<v:textpath style="font-family:&quot;Calibri&quot;;font-size:1pt" string="Dla Fundacji"/></v:shape></w:pict></w:r></w:p>';
        if ($hdrXml !== '') {
            $feerHdr = str_replace('</w:hdr>', $wm . '</w:hdr>', $hdrXml);
            $hRels = $zip->getFromName('word/_rels/' . $hdrFile . '.rels');
            if ($hRels !== false) $zip->addFromString('word/_rels/header2.xml.rels', $hRels);
        } else {
            $feerHdr = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
                     . ' xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office"'
                     . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' . $wm . '</w:hdr>';
        }
        $zip->addFromString('word/header2.xml', $feerHdr);
        $relAdd .= '<Relationship Id="' . $feerHdrId . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/header" Target="header2.xml"/>';
        $typeAdd .= '<Override PartName="/word/header2.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.header+xml"/>';

        $opFtrId = 'rIdTrsOpFtr';
        if ($ftrFile !== '') {
            $zip->addFromString('word/footer2.xml', (string)$zip->getFromName('word/' . $ftrFile));
            $fRels = $zip->getFromName('word/_rels/' . $ftrFile . '.rels');
            if ($fRels !== false) $zip->addFromString('word/_rels/footer2.xml.rels', $fRels);
            $relAdd .= '<Relationship Id="' . $opFtrId . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer" Target="footer2.xml"/>';
            $typeAdd .= '<Override PartName="/word/footer2.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/>';
        }
        $zip->addFromString('word/_rels/document.xml.rels', str_replace('</Relationships>', $relAdd . '</Relationships>', $rels));
        $zip->addFromString('[Content_Types].xml', str_replace('</Types>', $typeAdd . '</Types>', $types));

        $withRefs = function (string $sect, string $hdr, string $ftr): string {
            $sect = preg_replace('~<w:(header|footer)Reference w:type="(first|even)"[^>]*/>~', '', $sect);
            $sect = preg_replace('~<w:headerReference w:type="default"[^>]*/>~', '', $sect);
            $sect = preg_replace('~<w:footerReference w:type="default"[^>]*/>~', '', $sect);
            $sect = preg_replace('~<w:titlePg\b[^>]*/>~', '', $sect);
            $refs = '<w:headerReference w:type="default" r:id="' . $hdr . '"/>' . ($ftr !== '' ? '<w:footerReference w:type="default" r:id="' . $ftr . '"/>' : '');
            $sect = preg_replace('~^(<w:sectPr\b[^>]*>)~', '$1' . $refs, $sect);
            if (!str_contains($sect, '<w:pgNumType')) $sect = str_replace('</w:sectPr>', '<w:pgNumType w:start="1"/></w:sectPr>', $sect);
            return $sect;
        };
        $feerSect = $withRefs($sect, $feerHdrId, $ftrId);
        $opSect = $hdrId !== '' ? $withRefs($sect, $hdrId, $ftrFile !== '' ? $opFtrId : '') : preg_replace('~<w:headerReference w:type="default"[^>]*/>~', '', $sect);
        if ($ftrFile !== '' && $hdrId === '') $opSect = str_replace('r:id="' . $ftrId . '"', 'r:id="' . $opFtrId . '"', $opSect);

        $copy2 = preg_replace('~\sw14:(paraId|textId)="[^"]*"~', '', $content);
        $copy2 = preg_replace('~<w:bookmark(Start|End)\b[^>]*/>~', '', $copy2);
        $body = '<w:body>' . $content . '<w:p><w:pPr>' . $feerSect . '</w:pPr></w:p>' . $copy2 . $opSect . '</w:body>';
        $zip->addFromString('word/document.xml', str_replace($all, $body, $xml));
    }

    /**
     * Kody Code128 + QR w stopce wzoru operatora: do ISTNIEJĄCEJ części word/footer1.xml dopisywany jest jeden akapit z obrazami
     * (obrazy i powiązania w word/media i footer1.xml.rels) — reszta stopki i układ wzoru zostają bez zmian. Brak kodów = bez zmian.
     */
    private static function addFooterCodes(ZipArchive $zip, ?array $f): void
    {
        if (!$f) return;
        try {
            $ftr = $zip->getFromName('word/footer1.xml');
            $rels = $zip->getFromName('word/_rels/footer1.xml.rels');
            if ($ftr === false || $rels === false || !str_contains($ftr, '</w:ftr>')) return;
            $R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
            $runs = ''; $relAdd = ''; $n = 0;
            foreach (['bar' => ['Kod kreskowy', 0.17], 'qr' => ['Kod QR', 0.30]] as $k => [$alt, $hMm]) {
                if (empty($f[$k]) || !($sz = @getimagesizefromstring($f[$k]))) continue;
                $n++;
                $cy = (int)round($hMm * 1000 * 36); $cx = (int)round($cy * $sz[0] / max(1, $sz[1]));
                $zip->addFromString('word/media/kodrsrs' . $n . '.png', $f[$k]);
                $relAdd .= '<Relationship Id="rIdKodRs' . $n . '" Type="' . $R . '/image" Target="media/kodrsrs' . $n . '.png"/>';
                $runs .= '<w:r><w:drawing><wp:inline distT="0" distB="0" distL="0" distR="72000"><wp:extent cx="' . $cx . '" cy="' . $cy . '"/>'
                       . '<wp:docPr id="' . (950 + $n) . '" name="' . $alt . '" descr="' . $alt . ' ' . htmlspecialchars($f['code'], ENT_QUOTES) . '"/>'
                       . '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
                       . '<pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:nvPicPr><pic:cNvPr id="' . (950 + $n) . '" name="kodrsrs' . $n . '.png"/><pic:cNvPicPr/></pic:nvPicPr>'
                       . '<pic:blipFill><a:blip r:embed="rIdKodRs' . $n . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
                       . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr></pic:pic>'
                       . '</a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';
            }
            if (!$n) return;
            $txt = htmlspecialchars($f['code'] . ' · ' . $f['doc_number'], ENT_XML1, 'UTF-8');
            $para = '<w:p><w:pPr><w:spacing w:before="0" w:after="0"/><w:jc w:val="left"/></w:pPr>' . $runs
                  . '<w:r><w:rPr><w:rFonts w:ascii="Consolas" w:hAnsi="Consolas"/><w:color w:val="555555"/><w:sz w:val="13"/></w:rPr><w:t xml:space="preserve">' . $txt . '</w:t></w:r></w:p>';
            // namespace wp bywa niezadeklarowany w stopce wzoru — deklarujemy lokalnie na elemencie drawing
            $para = str_replace('<wp:inline ', '<wp:inline xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" ', $para);
            $zip->addFromString('word/footer1.xml', str_replace('</w:ftr>', $para . '</w:ftr>', $ftr));
            $zip->addFromString('word/_rels/footer1.xml.rels', str_replace('</Relationships>', $relAdd . '</Relationships>', $rels));
        } catch (\Throwable $e) { error_log('[ti_room_srs] stopka DOCX: ' . $e->getMessage()); }
    }

    public static function fillXml(string $xml, array $d): string
    {
        $doc = new DOMDocument();
        $doc->preserveWhiteSpace = true;
        $doc->loadXML($xml);
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('w', self::W);

        $person = false;
        foreach ($xp->query('//w:body/w:tbl//w:tr') as $tr) {
            $cells = $xp->query('./w:tc', $tr);
            $label = self::norm(self::text($xp, $cells->item(0)));
            if (str_starts_with($label, 'dane osoby odpowiedzialnej')) { $person = true; continue; }
            if ($cells->length < 2) continue;
            $cell = $cells->item($cells->length - 1);

            if ($label === 'sala') {
                self::check($xp, $cell, fn($t) => ($d['room'] ?? '') !== '' && str_contains($t, mb_strtolower((string)$d['room'])));
            } elseif (str_starts_with($label, 'termin rezerwacji')) {
                self::setText($doc, $xp, $cell, (array)($d['terms'] ?? []));
            } elseif (str_starts_with($label, 'nazwa podmiotu')) {
                self::setText($doc, $xp, $cell, [$d['orgName'] ?? '']);
            } elseif (str_starts_with($label, 'adres siedziby')) {
                self::setText($doc, $xp, $cell, [$d['orgAddress'] ?? '']);
            } elseif ($label === 'telefon') {
                self::setText($doc, $xp, $cell, [$person ? ($d['phone'] ?? '') : ($d['orgPhone'] ?? '')]);
            } elseif ($label === 'e-mail') {
                self::setText($doc, $xp, $cell, [$person ? ($d['email'] ?? '') : ($d['orgEmail'] ?? '')]);
            } elseif ($label === 'cel rezerwacji') {
                $want = ($d['purpose'] ?? '') === 'coworking' ? 'coworking' : (($d['purpose'] ?? '') === 'wydarzenie' ? 'organizacja wydarzenia' : '');
                self::check($xp, $cell, fn($t) => $want !== '' && $t === $want);
            } elseif (str_starts_with($label, 'temat spotkania')) {
                self::setText($doc, $xp, $cell, preg_split('/\R/u', (string)($d['topic'] ?? '')));
            } elseif (str_starts_with($label, 'liczba uczestników')) {
                self::setText($doc, $xp, $cell, [(string)($d['participants'] ?? '')]);
            } elseif (str_starts_with($label, 'planowane spotkanie')) {
                self::check($xp, $cell, fn($t) => $t === ($d['minors'] ?? ''));
            } elseif (str_starts_with($label, 'wynajmujący salę oświadcza')) {
                $want = str_replace('_', ' ', (string)($d['statement'] ?? ''));
                self::check($xp, $cell, fn($t) => $want !== '' && $t === $want);
            } elseif ($label === 'imię') {
                self::setText($doc, $xp, $cell, [$d['firstName'] ?? '']);
            } elseif ($label === 'nazwisko') {
                self::setText($doc, $xp, $cell, [$d['lastName'] ?? '']);
            } elseif ($label === 'adres zamieszkania') {
                self::setText($doc, $xp, $cell, [$d['address'] ?? '']);
            } elseif ($label === 'pesel') {
                self::setText($doc, $xp, $cell, [$d['pesel'] ?? '']);
            } elseif (str_starts_with($label, 'oczekiwana pomoc sprzętowa')) {
                self::setText($doc, $xp, $cell, preg_split('/\R/u', (string)($d['equipment'] ?? '')));
            }
        }
        return $doc->saveXML();
    }

    private static function text(DOMXPath $xp, ?DOMNode $n): string
    {
        if (!$n) return '';
        $s = '';
        foreach ($xp->query('.//w:t', $n) as $t) $s .= $t->textContent;
        return $s;
    }

    /** Tekst bez pól wyboru i selektorów wariantu, małymi literami, z pojedynczymi spacjami. */
    private static function norm(string $s): string
    {
        $s = str_replace([self::BOX_EMPTY, self::BOX_CHECKED, "\u{FE0E}", "\u{FE0F}", "\u{00A0}"], ['', '', '', '', ' '], $s);
        return trim(preg_replace('/\s+/u', ' ', mb_strtolower($s)));
    }

    /** Zaznacza ☒ w każdym akapicie komórki, którego tekst spełnia warunek. */
    private static function check(DOMXPath $xp, DOMNode $cell, callable $match): void
    {
        foreach ($xp->query('.//w:p', $cell) as $p) {
            if (!$match(self::norm(self::text($xp, $p)))) continue;
            foreach ($xp->query('.//w:t', $p) as $t) {
                if (str_contains($t->textContent, self::BOX_EMPTY)) {
                    $t->nodeValue = str_replace(self::BOX_EMPTY, self::BOX_CHECKED, $t->textContent);
                    break;
                }
            }
        }
    }

    /** Wpisuje linie w pierwszy akapit komórki (formatowanie z w:pPr/w:rPr akapitu), linie rozdziela w:br. */
    private static function setText(DOMDocument $doc, DOMXPath $xp, DOMNode $cell, array $lines): void
    {
        $lines = array_values(array_filter(array_map(fn($l) => trim((string)$l), $lines), fn($l) => $l !== ''));
        if (!$lines) return;
        $p = $xp->query('./w:p', $cell)->item(0);
        if (!$p) return;
        $r = $doc->createElementNS(self::W, 'w:r');
        $rPr = $xp->query('./w:pPr/w:rPr', $p)->item(0);
        if ($rPr) $r->appendChild($rPr->cloneNode(true));
        foreach ($lines as $i => $line) {
            if ($i > 0) $r->appendChild($doc->createElementNS(self::W, 'w:br'));
            $t = $doc->createElementNS(self::W, 'w:t');
            $t->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
            $t->appendChild($doc->createTextNode($line));
            $r->appendChild($t);
        }
        $p->appendChild($r);
    }
}
