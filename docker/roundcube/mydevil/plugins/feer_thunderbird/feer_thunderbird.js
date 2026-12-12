if (window.rcmail) {
  rcmail.addEventListener('init', function () {
    var popup = null, timer = null, tries = 0;
    var msg = function (t) { $('#feer-tb-cloudmsg').text(t || ''); };

    $('#feer-tb-copy').on('click', function () {
      var t = document.getElementById('feer-tb-code');
      t.select();
      var done = function () { $('#feer-tb-copied').text(rcmail.get_label('copied', 'feer_thunderbird')); };
      if (navigator.clipboard) navigator.clipboard.writeText(t.value).then(done, function () { document.execCommand('copy'); done(); });
      else { document.execCommand('copy'); done(); }
    });

    $('#feer-tb-connect').on('click', function () {
      popup = window.open('', 'feer_tb_login', 'popup,width=600,height=780');
      rcmail.http_post('plugin.feer_thunderbird-connect', {}, rcmail.set_busy(true, 'loading'));
    });

    rcmail.addEventListener('plugin.feer_tb_flow', function (p) {
      if (p.status !== 'ok') { if (popup) popup.close(); msg(p.message); return; }
      if (popup) { popup.opener = null; popup.location.href = p.url; } else { window.open(p.url, '_blank', 'noopener'); }
      msg(rcmail.get_label('cloudwait', 'feer_thunderbird'));
      tries = 0;
      timer = setInterval(function () {
        if (++tries > 240) { clearInterval(timer); return; }
        rcmail.http_post('plugin.feer_thunderbird-poll', {}, false);
      }, 3000);
    });

    rcmail.addEventListener('plugin.feer_tb_done', function (p) {
      if (p.status === 'wait') return;
      clearInterval(timer);
      if (p.status === 'ok') { location.reload(); return; }
      msg(p.message);
    });
  });
}
