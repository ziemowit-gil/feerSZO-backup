<?php
/**
 * feer_thunderbird — konfigurator Thunderbirda i Betterbirda w poczcie FEER (Ustawienia → „Thunderbird”).
 *
 * Strona daje dodatek „FEER: Poczta i chmura” (feer-poczta-chmura.xpi w katalogu wtyczki) i kod konfiguracji
 * "FEERTB1." + base64url(JSON) {v, email, name, mail{imap,smtp}, signature, cloud?{server,login,password}}.
 * Imię i nazwisko oraz stopka pochodzą z tożsamości zalogowanej skrzynki (stopkę z SZO wstawia feer_signature).
 * Chmura: osobne hasło aplikacji dla Thunderbirda z Login Flow v2 (feer_cloud_server), tylko w sesji
 * przez TTL sekund; Roundcube go nie zapisuje w preferencjach.
 *
 * Konfiguracja: feer_thunderbird_hosts (serwery IMAP, dla których strona działa; domyślnie imap.dpoczta.pl).
 */
class feer_thunderbird extends rcube_plugin
{
    public $task = 'settings';

    private const TTL = 1800;
    private const FLOW_TTL = 1200;
    private const PREFIX = 'FEERTB1.';

    public function init(): void
    {
        $this->add_texts('localization/', false);
        $this->add_hook('settings_actions', [$this, 'settings_actions']);
        $this->register_action('plugin.feer_thunderbird', [$this, 'action_page']);
        $this->register_action('plugin.feer_thunderbird-addon', [$this, 'action_addon']);
        $this->register_action('plugin.feer_thunderbird-signature', [$this, 'action_signature']);
        $this->register_action('plugin.feer_thunderbird-connect', [$this, 'action_connect']);
        $this->register_action('plugin.feer_thunderbird-poll', [$this, 'action_poll']);
        $this->register_action('plugin.feer_thunderbird-forget', [$this, 'action_forget']);
    }

    private function allowed(): bool
    {
        $hosts = (array) rcmail::get_instance()->config->get('feer_thunderbird_hosts', ['imap.dpoczta.pl']);
        return in_array((string) ($_SESSION['storage_host'] ?? ''), $hosts, true);
    }

    public function settings_actions(array $args): array
    {
        if ($this->allowed()) {
            $args['actions'][] = [
                'action' => 'plugin.feer_thunderbird',
                'class'  => 'feer-thunderbird',
                'label'  => 'title',
                'domain' => 'feer_thunderbird',
                'title'  => 'title',
            ];
        }
        return $args;
    }

    // ── Dane ─────────────────────────────────────────────────────────────────

    /** @return array{email:string, name:string, signature:string} */
    private function identity(): array
    {
        $rc    = rcmail::get_instance();
        $email = strtolower((string) $rc->get_user_email());
        $name  = '';
        $sig   = '';
        foreach ($rc->user->list_identities() as $i) {
            if (strtolower((string) $i['email']) !== $email) {
                continue;
            }
            $name = trim((string) $i['name']);
            $raw  = trim((string) $i['signature']);
            $sig  = $raw === '' ? '' : (!empty($i['html_signature']) ? $raw : nl2br(rcube::Q($raw)));
            break;
        }
        return ['email' => $email, 'name' => $name, 'signature' => $sig];
    }

    private function cloud(): ?array
    {
        $c = $_SESSION['feer_tb_cloud'] ?? null;
        if (!is_array($c) || (int) $c['at'] < time() - self::TTL) {
            unset($_SESSION['feer_tb_cloud']);
            return null;
        }
        return $c;
    }

    private function code(array $id, ?array $cloud): string
    {
        $cfg = [
            'v'         => 1,
            'email'     => $id['email'],
            'name'      => $id['name'],
            'mail'      => ['imap' => 'imap.dpoczta.pl', 'smtp' => 'smtp.dpoczta.pl'],
            'signature' => $id['signature'],
        ];
        if ($cloud) {
            $cfg['cloud'] = ['server' => $cloud['server'], 'login' => $cloud['login'], 'password' => $cloud['password']];
        }
        $json = (string) json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return self::PREFIX . rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    // ── Strona ───────────────────────────────────────────────────────────────

    public function action_page(): void
    {
        $rc = rcmail::get_instance();
        $this->include_script('feer_thunderbird.js');
        $rc->output->add_label('feer_thunderbird.copied', 'feer_thunderbird.cloudwait');
        $rc->output->set_pagetitle($this->gettext('title'));
        $rc->output->add_handlers(['plugin.body' => [$this, 'page_body']]);
        $rc->output->send('plugin');
    }

    public function page_body(): string
    {
        $rc = rcmail::get_instance();
        $q  = fn($s) => rcube::Q($s);
        $t  = fn($k) => $q($this->gettext($k));
        if (!$this->allowed()) {
            return html::div(['class' => 'box formcontainer'], html::p([], $t('notallowed')));
        }
        $id    = $this->identity();
        $cloud = $this->cloud();
        $base  = './?_task=settings&_action=plugin.feer_thunderbird';
        $h2    = fn($k) => html::tag('h2', ['class' => 'feer-tb-h'], $t($k));
        $btn   = fn(array $a, string $label) => html::tag('button', $a + ['type' => 'button', 'class' => 'button btn btn-secondary'], $label);

        $s1 = $h2('step1')
            . html::p([], html::a(['href' => $base . '-addon', 'class' => 'button btn btn-primary mainaction', 'download' => 'feer-poczta-chmura.xpi'], $t('addondl')))
            . html::tag('ol', [], html::tag('li', [], $t('addon1')) . html::tag('li', [], $t('addon2')) . html::tag('li', [], $t('addon3')));

        if ($cloud) {
            $left = max(1, (int) ceil(((int) $cloud['at'] + self::TTL - time()) / 60));
            $s2 = html::p(['class' => 'feer-tb-ok'], sprintf($t('cloudok'), $q($cloud['login'])))
                . html::p(['class' => 'form-text text-muted'], sprintf($t('cloudleft'), $left))
                . html::tag('form', ['method' => 'post', 'action' => $base . '-forget'],
                    html::tag('input', ['type' => 'hidden', 'name' => '_token', 'value' => $rc->get_request_token()])
                    . html::tag('button', ['type' => 'submit', 'class' => 'button btn btn-secondary'], $t('forget')));
        } else {
            $s2 = html::p([], $t('cloudlead'))
                . html::p([], $btn(['id' => 'feer-tb-connect', 'class' => 'button btn btn-primary mainaction'], $t('connect')))
                . html::p(['id' => 'feer-tb-cloudmsg', 'role' => 'status', 'aria-live' => 'polite'], '');
        }

        $s3 = $h2('step3')
            . html::label(['for' => 'feer-tb-code'], $t($cloud ? 'codefull' : 'codemail'))
            . html::tag('textarea', ['id' => 'feer-tb-code', 'class' => 'form-control feer-tb-code', 'readonly' => 'readonly',
                'spellcheck' => 'false', 'rows' => 5, 'aria-describedby' => 'feer-tb-codehelp'], $q($this->code($id, $cloud)))
            . html::p([], $btn(['id' => 'feer-tb-copy', 'class' => 'button btn btn-primary'], $t('copy'))
                . ' ' . html::span(['id' => 'feer-tb-copied', 'role' => 'status', 'aria-live' => 'polite'], ''))
            . html::p(['class' => 'form-text text-muted', 'id' => 'feer-tb-codehelp'], $t('codehelp'))
            . ($cloud ? html::div(['class' => 'feer-tb-note', 'role' => 'note'], html::p([], $t('codewarn'))) : '');

        $s4 = $h2('sigtitle')
            . ($id['signature'] !== ''
                ? html::div(['class' => 'feer-tb-sig'], $this->wash($id['signature']))
                  . html::p([], html::a(['href' => $base . '-signature', 'class' => 'button btn btn-secondary', 'download' => 'stopka.html'], $t('sigdl')))
                : html::p([], $t('nosig')));

        $s5 = $h2('manual')
            . html::tag('ol', [], html::tag('li', [], sprintf($t('manual1'), $q($id['email'])))
                . html::tag('li', [], sprintf($t('manual2'), $q($id['email'])))
                . html::tag('li', [], $t('manual3')));

        $css = '.feer-tb-h{font-size:1.15rem;margin:1.4em 0 .4em}.feer-tb-code{font-family:ui-monospace,Menlo,Consolas,monospace;font-size:12px;word-break:break-all}'
             . '.feer-tb-ok{color:#006e00;font-weight:600}.feer-tb-note{border-left:4px solid #a14400;background:#fff4e5;padding:.5em 1em;margin:.8em 0}'
             . '.feer-tb-sig{border:1px dashed #c8c8c8;padding:1em;margin:.5em 0;overflow-x:auto}';

        return html::tag('style', [], $css)
            . html::div(['class' => 'box formcontainer scroller'],
                html::div(['class' => 'boxcontent formcontent feer-tb'],
                    html::tag('h1', [], $t('title'))
                    . html::p([], sprintf($t('lead'), html::tag('strong', [], $q($id['email']))))
                    . $s1 . $h2('step2') . $s2 . $s3 . $s4 . $s5));
    }

    private function wash(string $html): string
    {
        $w = new rcube_washtml(['allow_remote' => true, 'charset' => RCUBE_CHARSET, 'html_elements' => ['body']]);
        return (string) $w->wash('<html><body>' . $html . '</body></html>');
    }

    // ── Pliki ────────────────────────────────────────────────────────────────

    public function action_addon(): void
    {
        $file = __DIR__ . '/feer-poczta-chmura.xpi';
        if (!$this->allowed() || !is_file($file)) {
            http_response_code(404);
            exit;
        }
        header('Content-Type: application/x-xpinstall');
        header('Content-Disposition: attachment; filename="feer-poczta-chmura.xpi"');
        header('Content-Length: ' . filesize($file));
        readfile($file);
        exit;
    }

    public function action_signature(): void
    {
        $id = $this->identity();
        if (!$this->allowed() || $id['signature'] === '') {
            http_response_code(404);
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Content-Disposition: attachment; filename="stopka.html"');
        echo "<!DOCTYPE html>\n<html lang=\"pl\"><head><meta charset=\"utf-8\"></head><body>" . $id['signature'] . "</body></html>\n";
        exit;
    }

    // ── Chmura: Login Flow v2 ────────────────────────────────────────────────

    public function action_connect(): void
    {
        $rc  = rcmail::get_instance();
        $srv = rtrim((string) $rc->config->get('feer_cloud_server', ''), '/');
        $res = $srv !== '' && $this->allowed() ? $this->http($srv . '/index.php/login/v2', '') : ['code' => 0, 'body' => ''];
        $j   = json_decode($res['body'], true);
        if ($res['code'] !== 200 || empty($j['login']) || empty($j['poll']['token'])) {
            rcube::raise_error(['code' => 500, 'message' => "feer_thunderbird: login/v2 HTTP {$res['code']}"], true, false);
            $rc->output->command('plugin.feer_tb_flow', ['status' => 'error', 'message' => $this->gettext('clouderr')]);
            $rc->output->send();
            return;
        }
        $_SESSION['feer_tb_flow'] = ['endpoint' => (string) $j['poll']['endpoint'], 'token' => (string) $j['poll']['token'], 'until' => time() + self::FLOW_TTL];
        $rc->output->command('plugin.feer_tb_flow', ['status' => 'ok', 'url' => (string) $j['login']]);
        $rc->output->send();
    }

    public function action_poll(): void
    {
        $rc   = rcmail::get_instance();
        $flow = $_SESSION['feer_tb_flow'] ?? null;
        $srv  = rtrim((string) $rc->config->get('feer_cloud_server', ''), '/');
        if (!$flow || $flow['until'] < time() || strpos($flow['endpoint'], $srv . '/') !== 0) {
            unset($_SESSION['feer_tb_flow']);
            $rc->output->command('plugin.feer_tb_done', ['status' => 'expired', 'message' => $this->gettext('cloudexpired')]);
            $rc->output->send();
            return;
        }
        $res = $this->http($flow['endpoint'], 'token=' . rawurlencode($flow['token']));
        if ($res['code'] === 200) {
            $j = json_decode($res['body'], true);
            if (!empty($j['loginName']) && !empty($j['appPassword'])) {
                $_SESSION['feer_tb_cloud'] = ['server' => $srv, 'login' => (string) $j['loginName'], 'password' => (string) $j['appPassword'], 'at' => time()];
                unset($_SESSION['feer_tb_flow']);
                $rc->output->command('plugin.feer_tb_done', ['status' => 'ok']);
                $rc->output->send();
                return;
            }
        }
        $rc->output->command('plugin.feer_tb_done', ['status' => $res['code'] === 404 ? 'wait' : 'error', 'message' => $this->gettext('clouderr')]);
        $rc->output->send();
    }

    public function action_forget(): void
    {
        $rc = rcmail::get_instance();
        if ($rc->check_request()) {
            unset($_SESSION['feer_tb_cloud'], $_SESSION['feer_tb_flow']);
        }
        $rc->output->redirect('plugin.feer_thunderbird');
    }

    private function http(string $url, string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_USERAGENT      => 'Thunderbird, dodatek FEER (poczta.feer.org.pl)',
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        ]);
        $out  = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['code' => $code, 'body' => is_string($out) ? $out : ''];
    }
}
