<?php
/**
 * modules/ti_room_srs/view/personal.php — „Twoje dane do wniosków”: PESEL (users.rpts_pesel) i adres zamieszkania
 * (users.adres_zamieszkania), wymagane we wnioskach operatorów sal. Zmienne: $me, $pd (pesel, address), $back, $error.
 */
$title = 'Twoje dane do wniosków o salę';
include __DIR__ . '/_head.php';
?>
<nav aria-label="Ścieżka" class="mb-2"><ol class="breadcrumb small mb-0">
  <li class="breadcrumb-item"><a href="<?= h(route('trs.index')) ?>">Formularze rezerwacji sal</a></li>
  <li class="breadcrumb-item active" aria-current="page">Twoje dane</li>
</ol></nav>
<h1 class="h4 fw-bold mb-1"><i class="bi bi-person-vcard text-primary me-2" aria-hidden="true"></i><?= h($title) ?></h1>
<p class="text-body-secondary small mb-3">
  Operator sali (Centrum Obywatelskie) wymaga we wniosku PESEL-u i adresu zamieszkania osoby odpowiedzialnej za spotkanie.
  Podaj je raz — zapiszemy je zaszyfrowane w Twoim koncie i będziemy wpisywać do każdego wniosku.
</p>
<?php if ($error !== ''): ?><div class="alert alert-danger py-2" role="alert"><?= h($error) ?></div><?php endif; ?>
<form method="post" action="<?= h(route('trs.personal.save')) ?>" class="card card-body" style="max-width:640px">
  <?= Router::csrfField() ?>
  <?php if (defined('TI_ROOM_SRS_PANEL')): ?><input type="hidden" name="_route" value="/dane"><?php endif; ?>
  <input type="hidden" name="back" value="<?= h($back) ?>">
  <div class="mb-3">
    <label class="form-label small fw-semibold" for="trs_p_pesel">PESEL <span class="text-danger" aria-hidden="true">*</span></label>
    <div class="input-group input-group-sm">
      <input class="form-control font-monospace" type="password" id="trs_p_pesel" name="pesel" inputmode="numeric" maxlength="11" pattern="\d{11}"
             autocomplete="off" required value="<?= h($pd['pesel']) ?>" aria-describedby="trs_p_pesel_h">
      <button type="button" class="btn btn-outline-secondary" data-trs-reveal="trs_p_pesel" aria-controls="trs_p_pesel" aria-pressed="false">
        <i class="bi bi-eye me-1" aria-hidden="true"></i><span>Odkryj PESEL</span></button>
    </div>
    <div class="form-text" id="trs_p_pesel_h">11 cyfr; sprawdzamy sumę kontrolną.</div>
  </div>
  <div class="mb-3">
    <label class="form-label small fw-semibold" for="trs_p_address">Adres zamieszkania <span class="text-danger" aria-hidden="true">*</span></label>
    <input class="form-control form-control-sm" id="trs_p_address" name="address" maxlength="300" required autocomplete="street-address"
           value="<?= h($pd['address']) ?>" aria-describedby="trs_p_address_h">
    <div class="form-text" id="trs_p_address_h">Ulica i numer, kod pocztowy, miejscowość.</div>
  </div>
  <div><button class="btn btn-primary"><i class="bi bi-save me-1" aria-hidden="true"></i>Zapisz i przejdź dalej</button></div>
</form>
<?php include __DIR__ . '/_reveal.php'; ?>
<?php include __DIR__ . '/_foot.php'; ?>
