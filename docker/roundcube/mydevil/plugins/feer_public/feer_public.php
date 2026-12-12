<?php
/**
 * feer_public — „Komputer publiczny” na ekranie logowania. Gdy zaznaczone:
 *  - bez „Zapamiętaj mnie” (persistent_login) i bez „Nie pytaj przez 30 dni” w feer_2fa (ten też ignoruje
 *    wcześniej zapamiętane urządzenie),
 *  - wylogowanie po feer_public_idle minutach bez działania (odświeżanie listy w tle się nie liczy),
 *  - przypomnienie po zalogowaniu, żeby się wylogować.
 * Stan: $_SESSION['feer_public'] + ciasteczko sesyjne feer_pub (przetrwa przełączenie skrzynki w feer_accounts).
 * Musi stać PRZED persistent_login i feer_2fa.
 */
class feer_public extends rcube_plugin
{
    public $task = '.*';
    private const COOKIE = 'feer_pub';

    public function init(): void
    {
        $this->add_texts('localization/', false);
        $this->add_hook('template_object_loginform', [$this, 'loginform']);
        $this->add_hook('authenticate', [$this, 'authenticate']);
        $this->add_hook('login_after', [$this, 'login_after']);
        $this->add_hook('startup', [$this, 'startup']);
        $this->add_hook('render_page', [$this, 'render_page']);
        $this->add_hook('logout_after', [$this, 'logout_after']);
    }

    public static function active(): bool
    {
        return !empty($_SESSION['feer_public']) || !empty($_POST['_feer_public']);
    }

    public function loginform(array $args): array
    {
        $q = fn($s) => rcube::Q($s);
        $box = html::div(['class' => 'feer-public', 'id' => 'feer-public-box'],
            html::div(['class' => 'custom-control custom-switch'],
                html::tag('input', ['type' => 'checkbox', 'name' => '_feer_public', 'id' => 'feer-public', 'value' => 1,
                    'class' => 'custom-control-input', 'aria-describedby' => 'feer-public-hint'])
                . html::label(['for' => 'feer-public', 'class' => 'custom-control-label'], $q($this->gettext('label'))))
            . html::div(['class' => 'feer-public-hint ifpl-hint', 'id' => 'feer-public-hint'],
                $q(sprintf($this->gettext('hint'), $this->idle()))));
        // wiersz w tabeli formularza, jak „Nie wylogowuj mnie” (persistent_login): ten sam układ i wcięcie
        $script = html::tag('script', [], "(function(){var c=document.getElementById('feer-public');if(!c)return;"
            . "function s(){var f=document.getElementById('_ifpl');if(!f)return;if(c.checked)f.checked=false;f.disabled=c.checked;"
            . "var r=f.closest('tr')||f.parentNode;if(r)r.style.display=c.checked?'none':'';var h=document.getElementById('ifpl-hint');if(h&&c.checked)h.style.display='none';}"
            . "function m(){var box=document.getElementById('feer-public-box'),tb=document.querySelector('#login-form table tbody');if(!box||!tb)return;"
            . "var sw=box.querySelector('.custom-switch'),hint=box.querySelector('.feer-public-hint');"
            . "var r1=document.createElement('tr');r1.className='form-group row feer-public-row';var d1=document.createElement('td');d1.className='input input-group input-group-lg';d1.appendChild(sw);r1.appendChild(d1);"
            . "var r2=document.createElement('tr');r2.className='form-group row feer-public-hintrow';var d2=document.createElement('td');d2.colSpan=2;d2.appendChild(hint);r2.appendChild(d2);"
            . "tb.appendChild(r1);tb.appendChild(r2);box.remove();}"
            . "c.addEventListener('change',s);if(window.rcmail)rcmail.addEventListener('init',function(){setTimeout(function(){m();s();},0);});})();");
        $pos = strpos($args['content'], '<p class="formbuttons">');
        $args['content'] = $pos === false ? $args['content'] . $box . $script
            : substr($args['content'], 0, $pos) . $box . substr($args['content'], $pos) . $script;
        $this->include_stylesheet('feer_public.css');
        return $args;
    }

    public function authenticate(array $args): array
    {
        if (!empty($_POST['_feer_public'])) {
            unset($_POST['_ifpl'], $_REQUEST['_ifpl']);
        }
        return $args;
    }

    public function login_after(array $args): array
    {
        $rc = rcmail::get_instance();
        $fromForm = $rc->task === 'login';
        $on = $fromForm ? !empty($_POST['_feer_public']) : (($_COOKIE[self::COOKIE] ?? '') === '1');
        if ($on) {
            $_SESSION['feer_public'] = time();
            $_SESSION['feer_public_last'] = time();
            rcube_utils::setcookie(self::COOKIE, '1', 0);
        } elseif ($fromForm && isset($_COOKIE[self::COOKIE])) {
            rcube_utils::setcookie(self::COOKIE, '', time() - 3600);
        }
        return $args;
    }

    private function idle(): int
    {
        return max(5, (int) rcmail::get_instance()->config->get('feer_public_idle', 15));
    }

    public function startup(array $args): array
    {
        if (empty($_SESSION['feer_public']) || empty($_SESSION['user_id'])) {
            return $args;
        }
        $rc = rcmail::get_instance();
        $now = time();
        if ($now - (int) ($_SESSION['feer_public_last'] ?? $now) > $this->idle() * 60) {
            $rc->kill_session();
            rcube_utils::setcookie(self::COOKIE, '', $now - 3600);
            $url = './?_task=login&_err=session';
            if ($rc->output->ajax_call || !empty($_REQUEST['_remote'])) {
                $rc->output->command('session_error', $url);
                $rc->output->send();
            } else {
                header('Location: ' . $url);
            }
            exit;
        }
        // tło (odświeżanie, sprawdzanie nowej poczty) nie przedłuża sesji
        $bg = in_array($args['action'], ['refresh', 'keep-alive', 'getunread', 'check-recent'], true)
            || ($args['action'] === 'list' && !empty($_REQUEST['_refresh']));
        if (!$bg) {
            $_SESSION['feer_public_last'] = $now;
        }
        return $args;
    }

    public function render_page(array $args): array
    {
        if (empty($_SESSION['feer_public']) || !empty($_REQUEST['_framed']) || !empty($_SESSION['feer_public_told'])
            || $args['template'] === 'login') {
            return $args;
        }
        $_SESSION['feer_public_told'] = 1;
        $rc = rcmail::get_instance();
        $rc->output->show_message(sprintf($this->gettext('told'), $this->idle()), 'notice', null, true, 15);
        return $args;
    }

    public function logout_after(array $args): array
    {
        rcube_utils::setcookie(self::COOKIE, '', time() - 3600);
        return $args;
    }
}
