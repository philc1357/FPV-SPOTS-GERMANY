<?php
/* ============================================================
   Merkmal-Auswahl (Mehrfachauswahl) fuer Spot anlegen/bearbeiten

   Erwartet:
     $featIdPrefix  string    eindeutiges Praefix fuer IDs ('create'/'edit')
     $featSelected  string[]  vorausgewaehlte Merkmale (leer beim Anlegen)
   Braucht private/php/core/spot_types.php.

   Den Button-Text aktualisiert das Seitenskript (index.js bzw.
   edit_spot.js) ueber data-multi-select / data-placeholder.
   ============================================================ */
$featSelected = $featSelected ?? [];
$featBtnId    = $featIdPrefix . 'FeatBtn';
$featPh       = 'Keine Merkmale';
$featGroupsUi = [
    'flight' => '🚁 Fliegerisch',
    'warn'   => '⚠️ Hinweise',
];
?>
<label class="form-label small fw-semibold">Merkmale <span class="text-secondary fw-normal">(optional, Mehrfachauswahl)</span></label>
<div class="dropdown" data-multi-select>
    <button class="btn btn-outline-secondary dropdown-toggle w-100 text-start text-truncate"
            type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside"
            aria-expanded="false" id="<?= $featBtnId ?>"
            data-placeholder="<?= $featPh ?>">
        <?= $featSelected ? htmlspecialchars(implode(', ', $featSelected), ENT_QUOTES, 'UTF-8') : $featPh ?>
    </button>
    <ul class="dropdown-menu bg-secondary w-100 p-2" aria-labelledby="<?= $featBtnId ?>">
        <?php foreach ($featGroupsUi as $group => $groupTitle): ?>
        <li><h6 class="dropdown-header text-light px-2"><?= $groupTitle ?></h6></li>
        <?php foreach (spot_features_of($group) as $feat):
            $featH  = htmlspecialchars($feat, ENT_QUOTES, 'UTF-8');
            $featId = 'feat_' . $featIdPrefix . '_' . preg_replace('/[^a-z0-9]/i', '_', $feat);
        ?>
        <li class="form-check px-4 py-1">
            <input class="form-check-input" type="checkbox" name="features[]"
                   value="<?= $featH ?>" id="<?= $featId ?>"
                   <?= in_array($feat, $featSelected, true) ? 'checked' : '' ?>>
            <label class="form-check-label text-light" for="<?= $featId ?>"><?= $featH ?></label>
        </li>
        <?php endforeach; ?>
        <?php endforeach; ?>
    </ul>
</div>
