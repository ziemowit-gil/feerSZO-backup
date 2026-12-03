<?php
/** crm/includes/cv/tab_360_item.php — jeden wpis osi czasu 360° (dołączany w pętli tab_360.php; $_t, $_fmt). */
[$_kl, $_ki] = CRM_360_KINDS[$_t['kind']] ?? [$_t['kind'], 'bi-dot'];
?>
            <li class="c360-item d-flex gap-2 py-1 border-bottom" data-kind="<?= h($_t['kind']) ?>" data-date="<?= h(substr($_t['date'], 0, 10)) ?>">
              <span class="text-body-secondary flex-shrink-0" style="width:7.5rem"><?= h($_fmt($_t['date'])) ?></span>
              <i class="bi <?= h($_ki) ?> mt-1" aria-hidden="true" title="<?= h($_kl) ?>"></i>
              <div class="flex-grow-1 overflow-hidden">
                <span class="visually-hidden"><?= h($_kl) ?>: </span>
                <?php if ($_t['url']): ?><a href="<?= h($_t['url']) ?>"><?= h($_t['title']) ?></a><?php else: ?><?= h($_t['title']) ?><?php endif; ?>
                <?php if ($_t['detail'] !== ''): ?><span class="cv-meta"> · <?= h($_t['detail']) ?></span><?php endif; ?>
              </div>
            </li>
