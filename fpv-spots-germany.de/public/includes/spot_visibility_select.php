<?php
/* ============================================================
   Sichtbarkeit (Buttongruppe) fuer Spot anlegen/bearbeiten

   Erwartet:
     $visIdPrefix  string  eindeutiges Praefix fuer IDs ('create'/'edit')
     $visSelected  string  vorausgewaehlter Wert (public/members/private)
   Braucht private/php/core/spot_visibility.php.

   Den Hilfetext unter der Gruppe tauscht ui_actions.js beim
   Umschalten aus (data-hint-group / data-hint).
   ============================================================ */
$visSelected = spot_visibility_from_input($visSelected ?? null);
$visHintId   = $visIdPrefix . 'VisHint';
?>
<label class="form-label small fw-semibold d-block" id="<?= $visIdPrefix ?>VisLabel">Sichtbarkeit</label>
<div class="btn-group w-100 spot-vis-group" role="group" aria-labelledby="<?= $visIdPrefix ?>VisLabel"
     data-hint-group="<?= $visHintId ?>">
    <?php foreach (SPOT_VISIBILITY as $visKey => $visDef):
        $visId = $visIdPrefix . 'Vis_' . $visKey;
    ?>
    <input type="radio" class="btn-check" name="visibility" id="<?= $visId ?>"
           value="<?= $visKey ?>" autocomplete="off"
           data-hint="<?= htmlspecialchars($visDef['hint'], ENT_QUOTES, 'UTF-8') ?>"
           <?= $visKey === $visSelected ? 'checked' : '' ?>>
    <label class="btn btn-sm btn-outline-light" for="<?= $visId ?>">
        <i class="bi <?= $visDef['icon'] ?>" aria-hidden="true"></i>
        <?= htmlspecialchars($visDef['label'], ENT_QUOTES, 'UTF-8') ?>
    </label>
    <?php endforeach; ?>
</div>
<div class="form-text small" id="<?= $visHintId ?>" aria-live="polite"><?= htmlspecialchars(SPOT_VISIBILITY[$visSelected]['hint'], ENT_QUOTES, 'UTF-8') ?></div>
