<?php
/* ============================================================
   Merkmale + Zugang fuer Spot anlegen/bearbeiten

   Erwartet:
     $featIdPrefix    string    eindeutiges Praefix fuer IDs ('create'/'edit')
     $featSelected    string[]  vorausgewaehlte Merkmale (leer beim Anlegen)
     $accessSelected  array     Spalte => Wert der Zugang-Felder (optional)
   Braucht private/php/core/spot_types.php.

   Merkmale: je Gruppe ein <fieldset> mit Chips (input.btn-check +
   label.fsg-chip) – kommt ohne JS aus, name="features[]".
   Zugang: drei <select>, leere Option = keine Angabe (NULL).
   ============================================================ */
$featSelected   = $featSelected ?? [];
$accessSelected = $accessSelected ?? [];
$traitH = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
?>
<div class="spot-traits-form">
    <p class="form-label small fw-semibold mb-1">Merkmale <span class="text-secondary fw-normal">(optional, mehrere möglich)</span></p>

    <?php /* ---------- Merkmal-Gruppen als Chips ---------- */ ?>
    <?php foreach (SPOT_FEATURE_GROUPS as $group => $groupDef): ?>
    <fieldset class="spot-traits-group">
        <legend class="spot-traits-legend"><span aria-hidden="true"><?= $groupDef['emoji'] ?></span> <?= $traitH($groupDef['title']) ?></legend>
        <div class="fsg-chips">
            <?php foreach (spot_features_of($group) as $feat):
                $featId = 'feat_' . $featIdPrefix . '_' . preg_replace('/[^a-z0-9]/i', '_', $feat);
            ?>
            <input type="checkbox" class="btn-check" name="features[]" autocomplete="off"
                   value="<?= $traitH($feat) ?>" id="<?= $featId ?>"
                   <?= in_array($feat, $featSelected, true) ? 'checked' : '' ?>>
            <label class="fsg-chip<?= $group === 'warn' ? ' fsg-chip--warn' : '' ?>" for="<?= $featId ?>"><?= $traitH($feat) ?></label>
            <?php endforeach; ?>
        </div>
    </fieldset>
    <?php endforeach; ?>

    <?php /* ---------- Zugang: Einzelauswahl je Feld ---------- */ ?>
    <fieldset class="spot-traits-group">
        <legend class="spot-traits-legend"><span aria-hidden="true"><?= SPOT_ACCESS_EMOJI ?></span> <?= $traitH(SPOT_ACCESS_TITLE) ?></legend>
        <div class="row g-2">
            <?php foreach (SPOT_ACCESS as $field => $def):
                $selId = 'access_' . $featIdPrefix . '_' . $field;
                $cur   = $accessSelected[$field] ?? null;
            ?>
            <div class="col-12 col-sm-4">
                <label class="form-label small text-secondary mb-1" for="<?= $selId ?>">
                    <i class="bi <?= $def['icon'] ?>" aria-hidden="true"></i> <?= $traitH($def['label']) ?>
                </label>
                <select class="form-select form-select-sm" name="<?= $field ?>" id="<?= $selId ?>">
                    <option value="">keine Angabe</option>
                    <?php foreach ($def['values'] as $val): ?>
                    <option value="<?= $traitH($val) ?>"<?= $cur === $val ? ' selected' : '' ?>><?= $traitH($val) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endforeach; ?>
        </div>
    </fieldset>
</div>
