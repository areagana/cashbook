<?php
if (!isset($bkid, $itemSaleFields) || !$itemSaleFields) return;
$itemSaleEscape = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<fieldset class="border rounded p-3 mx-2 mb-2">
    <legend class="h6 w-auto px-2">Sale settings</legend>
    <div class="form-group">
        <label for="item-entry-price">Fixed sale price (UGX)</label>
        <input class="form-control" id="item-entry-price" name="sale_price" type="number"
               min="0.01" max="99999999.99" step="0.01" <?=!empty($productionItems) && ($itemSaleValues['item_kind'] ?? '') !== 'product' ? 'disabled' : '';?> value="<?=$itemSaleEscape($itemSaleValues['sale_price'] ?? '');?>">
        <small class="form-text text-muted">Leave blank to enter a rate at sale time.</small>
    </div>
    <div class="form-group">
        <label for="item-entry-code">Item code</label>
        <input class="form-control" id="item-entry-code" name="item_code" maxlength="80"
               value="<?=$itemSaleEscape($itemSaleValues['item_code'] ?? '');?>">
    </div>
    <div class="form-group mb-0">
        <label for="item-entry-barcode">Barcode</label>
        <input class="form-control" id="item-entry-barcode" name="barcode" maxlength="80"
               value="<?=$itemSaleEscape($itemSaleValues['barcode'] ?? '');?>">
    </div>
</fieldset>
